<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Games;

/**
 * Jeux divers : pierre-feuille-ciseaux, coin pusher, jackpot, battle et tournament.
 *
 * Consommé par `GameService`, qui fournit le règlement atomique
 * (`settle()`/`refus()`) et les dépendances de base.
 */
trait SocialGames
{
    /**
     * Pierre-Feuille-Ciseaux : battez l'ordinateur. Gain ×1,8. Égalité = remboursement.
     */
    private function rps(int $userId, string $game, int $cost, string $choice): array
    {
        $choice = strtolower(trim($choice));

        if (!in_array($choice, ['pierre', 'feuille', 'ciseaux'], true)) {
            return $this->refus('Choisissez pierre, feuille ou ciseaux.', $game);
        }

        $moves = ['pierre', 'feuille', 'ciseaux'];
        $bot = $moves[random_int(0, 2)];

        $beats = ['pierre' => 'ciseaux', 'feuille' => 'pierre', 'ciseaux' => 'feuille'];

        if ($choice === $bot) {
            // Égalité : remboursement (reward = cost, net = 0)
            return $this->settle(
                $userId, $game, $cost, $cost, true,
                "PFC : égalité ({$choice} vs {$bot}) — remboursement.",
                ['player' => $choice, 'bot' => $bot, 'result' => 'tie'],
            );
        }

        $gagne = $beats[$choice] === $bot;
        $reward = $gagne ? (int) round($cost * 1.8) : 0;

        return $this->settle(
            $userId, $game, $cost, $reward, $gagne,
            $gagne ? "PFC : {$choice} bat {$bot} — gagné !" : "PFC : {$bot} bat {$choice} — perdu.",
            ['player' => $choice, 'bot' => $bot, 'result' => $gagne ? 'win' : 'lose'],
        );
    }
    /**
     * Coin Pusher : des pièces tombent sur un plateau. Le serveur détermine
     * combien de pièces sont poussées par-dessus le bord.
     * 10 pièces lancées, chacune a une probabilité de tomber.
     */
    private function coinPusher(int $userId, string $game, int $cost): array
    {
        $coinsDropped = 10;
        $coinsWon = 0;

        for ($i = 0; $i < $coinsDropped; $i++) {
            // Chaque pièce a ~30% de chance de tomber du bord
            if (mt_rand(1, 100) <= 30) {
                $coinsWon++;
            }
        }

        // Bonus aléatoire : parfois une grosse vague
        if (mt_rand(1, 100) <= 10) {
            $coinsWon += random_int(3, 8);
        }

        // 0,26× par pièce : à 0,3×, les 3,55 pièces moyennes rendaient 106 %.
        $multiplier = round($coinsWon * 0.26, 2);
        $reward = (int) floor($cost * $multiplier);
        $gagne = $reward > 0;

        return $this->settle(
            $userId, $game, $cost, $reward, $gagne,
            $gagne ? "Coin Pusher : {$coinsWon} pièces tombées — ×{$multiplier} !" : "Coin Pusher : aucune pièce tombée — perdu.",
            ['coins_dropped' => $coinsDropped, 'coins_won' => $coinsWon, 'multiplier' => $multiplier],
        );
    }
    /**
     * Jackpot progressif : chaque partie contribue 80% de la mise au pot.
     * 2% de chance de remporter le pot. Si gagné, le pot est réinitialisé.
     */
    private function jackpot(int $userId, string $game, int $cost): array
    {
        return $this->connection->transaction(function () use ($userId, $game, $cost): array {
            $potBefore = $this->games->lockJackpotPot();
            $contribution = $cost * 0.8;
            $pot = $potBefore + $contribution;
            $gagne = mt_rand(1, 100) <= 2;
            $reward = $gagne ? (int) round($pot) : 0;
            $potAfter = $gagne ? 0.0 : $pot;
            $result = $this->settle(
                $userId, $game, $cost, $reward, $gagne,
                $gagne ? "JACKPOT ! Vous remportez le pot de {$reward} points !" : "Jackpot : pas de chance. Pot actuel : " . round($potAfter) . ' pts.',
                ['pot_before' => $potBefore, 'pot_after' => $potAfter, 'contribution' => $contribution, 'won' => $gagne],
            );

            if ($result['ok']) {
                $this->games->saveJackpotPot($potAfter);
            }

            return $result;
        });
    }
    /**
     * Battle 1v1 : affronte l'ordinateur. Le gagnant prend la mise des deux côtés.
     * 48% de chance de gagner (l'ordinateur a un léger avantage). Gain ×1.9.
     */
    private function battle(int $userId, string $game, int $cost): array
    {
        // 48% de chance de gagner (house edge)
        $gagne = mt_rand(1, 100) <= 48;
        $reward = $gagne ? (int) round($cost * 1.9) : 0;

        $botRoll = random_int(1, 100);
        $playerRoll = random_int(1, 100);

        // Le joueur gagne si son roll est plus élevé
        $gagne = $playerRoll > $botRoll;
        $reward = $gagne ? (int) round($cost * 1.9) : 0;

        return $this->settle(
            $userId, $game, $cost, $reward, $gagne,
            $gagne ? "Battle : vous ({$playerRoll}) vs bot ({$botRoll}) — victoire !" : "Battle : vous ({$playerRoll}) vs bot ({$botRoll}) — défaite.",
            ['player_roll' => $playerRoll, 'bot_roll' => $botRoll, 'win' => $gagne],
        );
    }
    /**
     * Tournament : 5 épreuves (pile ou face, dés, crash, plinko, wheel).
     * Score cumulé. Récompense selon le score final (TOURNAMENT_PAYOUTS).
     *
     * L'ancien gain (score × 0,8) rendait deux fois la mise en moyenne.
     * Le barème actuel rend 93,75 %.
     */
    public const TOURNAMENT_PAYOUTS = [0 => 0, 1 => 0, 2 => 0.5, 3 => 1, 4 => 2, 5 => 5];

    private function tournament(int $userId, string $game, int $cost): array
    {
        $events = ['pile-face', 'des', 'crash', 'plinko', 'wheel'];
        $results = [];
        $score = 0;

        foreach ($events as $event) {
            $win = mt_rand(1, 100) <= 50;
            $results[] = ['event' => $event, 'win' => $win];
            if ($win) $score++;
        }

        $multiplier = self::TOURNAMENT_PAYOUTS[$score];
        $reward = (int) round($cost * $multiplier);
        $gagne = $reward > $cost;

        $eventNames = [
            'pile-face' => 'Pile ou Face',
            'des' => 'Dés',
            'crash' => 'Crash',
            'plinko' => 'Plinko',
            'wheel' => 'Wheel',
        ];

        $summary = implode(', ', array_map(
            fn ($r) => $eventNames[$r['event']] . ': ' . ($r['win'] ? '✓' : '✗'),
            $results,
        ));

        return $this->settle(
            $userId, $game, $cost, $reward, $gagne,
            "Tournament : {$score}/5 gagnés ({$summary}) — ×{$multiplier} !",
            ['results' => $results, 'score' => $score, 'multiplier' => $multiplier],
        );
    }
}
