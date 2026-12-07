<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Games;

/**
 * Tower : variante verticale de Mines, étage par étage.
 *
 * Consommé par `GameService`, qui fournit le règlement atomique
 * (`settle()`/`refus()`) et les dépendances de base.
 */
trait TowerGame
{
    private function tower(int $userId, string $game, int $cost, string $choice): array
    {
        $level = (int) strtolower(trim($choice));

        if (!isset(self::TOWER_LEVELS[$level])) {
            return $this->refus('Niveau invalide (1, 2 ou 3).', $game);
        }

        $config = self::TOWER_LEVELS[$level];
        $tiles = $config['tiles'];
        $traps = $config['traps'];
        $floors = 8;

        // Vérifier qu'il n'y a pas déjà une partie active
        $activeGame = $this->games->activeTowerGameId($userId);

        if ($activeGame !== null) {
            return $this->refus('Vous avez déjà une partie de Tower en cours.', $game);
        }

        // Générer les pièges pour chaque étage
        $floorTraps = [];
        for ($f = 0; $f < $floors; $f++) {
            $positions = range(0, $tiles - 1);
            shuffle($positions);
            $floorTraps[] = array_slice($positions, 0, $traps);
        }

        // Débiter le coût
        $debit = $this->connection->transaction(function () use ($userId, $game, $cost): int {
            $solde = $this->ledger->lockBalance($userId);
            if ($solde < $cost) return -1;
            $this->ledger->record($userId, -$cost, self::REASON_GAME, $game, null);
            $this->bonus->refresh($userId);
            return 0;
        });

        if ($debit === -1) {
            return $this->refus('Solde insuffisant pour jouer.', $game);
        }

        $gameId = $this->games->createTowerGame($userId, $level, $tiles, $traps, $floorTraps, $cost);

        return [
            'ok' => true,
            'message' => "Tower niveau {$level} : {$tiles} tuiles, {$traps} pièges/étage, 8 étages. Bonne chance !",
            'game' => $game,
            'result' => 'win',
            'reward' => 0,
            'cost' => $cost,
            'data' => [
                'game_id' => $gameId,
                'level' => $level,
                'tiles' => $tiles,
                'traps' => $traps,
                'floors' => $floors,
                'current_floor' => 0,
                'multiplier' => 1.0,
                'status' => 'active',
            ],
        ];
    }
    public function revealTower(int $userId, int $gameId, int $tile): array
    {
        $blocked = $this->gamesBlocked($userId, GameCatalog::TOWER);

        if ($blocked !== null) {
            return $this->refus($blocked, GameCatalog::TOWER);
        }

        return $this->connection->transaction(function () use ($userId, $gameId, $tile): array {
            $game = $this->games->findTowerGame($gameId, lock: true);

            if ($game === null || (int) $game['user_id'] !== $userId || $game['status'] !== 'active') {
                return $this->refus('Partie introuvable ou terminée.', GameCatalog::TOWER);
            }

            $tiles = (int) $game['tiles'];
            $traps = (int) $game['traps'];
            $level = (int) $game['level'];
            $currentFloor = (int) $game['current_floor'];
            $floorTraps = json_decode((string) $game['floor_traps'], true, 512, JSON_THROW_ON_ERROR);
            $multPerFloor = self::TOWER_LEVELS[$level]['mult_per_floor'];
            $floors = 8;

            if ($tile < 0 || $tile >= $tiles) {
                return $this->refus('Tuile invalide.', GameCatalog::TOWER);
            }

            $currentTraps = $floorTraps[$currentFloor] ?? [];
            $isTrap = in_array($tile, $currentTraps, true);

            if ($isTrap) {
                // Game over
                $this->games->explodeTowerGame($gameId);

                return [
                    'ok' => true,
                    'message' => "Tower : piège à l'étage " . ($currentFloor + 1) . " — perdu !",
                    'game' => GameCatalog::TOWER,
                    'result' => 'lose',
                    'reward' => 0,
                    'cost' => (int) $game['cost'],
                    'data' => [
                        'game_id' => $gameId,
                        'level' => $level,
                        'tiles' => $tiles,
                        'traps' => $traps,
                        'current_floor' => $currentFloor,
                        'tile' => $tile,
                        'is_trap' => true,
                        'floor_traps' => $currentTraps,
                        'multiplier' => (float) $game['multiplier'],
                        'status' => 'exploded',
                    ],
                ];
            }

            // Tuile sûre : monter d'un étage
            $newFloor = $currentFloor + 1;
            $multiplier = round($multPerFloor ** $newFloor, 2);

            $this->games->advanceTowerGame($gameId, $newFloor, $multiplier);

            // Si tous les étages sont franchis
            if ($newFloor >= $floors) {
                return $this->cashoutTower($userId, $gameId);
            }

            return [
                'ok' => true,
                'message' => "Tower : étage " . ($newFloor) . " atteint — ×{$multiplier} !",
                'game' => GameCatalog::TOWER,
                'result' => 'win',
                'reward' => 0,
                'cost' => (int) $game['cost'],
                'data' => [
                    'game_id' => $gameId,
                    'level' => $level,
                    'tiles' => $tiles,
                    'traps' => $traps,
                    'current_floor' => $newFloor,
                    'tile' => $tile,
                    'is_trap' => false,
                    'multiplier' => $multiplier,
                    'status' => 'active',
                ],
            ];
        });
    }
    public function cashoutTower(int $userId, int $gameId): array
    {
        $blocked = $this->gamesBlocked($userId, GameCatalog::TOWER);

        if ($blocked !== null) {
            return $this->refus($blocked, GameCatalog::TOWER);
        }

        return $this->connection->transaction(function () use ($userId, $gameId): array {
            $game = $this->games->findTowerGame($gameId, lock: true);

            if ($game === null || (int) $game['user_id'] !== $userId || $game['status'] !== 'active') {
                return $this->refus('Partie introuvable ou terminée.', GameCatalog::TOWER);
            }

            $multiplier = (float) $game['multiplier'];
            $cost = (int) $game['cost'];
            $reward = (int) round($cost * $multiplier);
            $floorTraps = json_decode((string) $game['floor_traps'], true, 512, JSON_THROW_ON_ERROR);

            $this->games->cashOutTowerGame($gameId);
            if ($reward > 0) {
                $this->ledger->record($userId, $reward, self::REASON_GAME, GameCatalog::TOWER . '_win', null);
                $this->bonus->refresh($userId);
            }

            return [
                'ok' => true,
                'message' => "Tower : encaissement à ×{$multiplier} — +" . ($reward - $cost) . ' pts !',
                'game' => GameCatalog::TOWER,
                'result' => 'win',
                'reward' => $reward,
                'cost' => $cost,
                'data' => [
                    'game_id' => $gameId,
                    'level' => (int) $game['level'],
                    'tiles' => (int) $game['tiles'],
                    'traps' => (int) $game['traps'],
                    'current_floor' => (int) $game['current_floor'],
                    'multiplier' => $multiplier,
                    'floor_traps' => $floorTraps,
                    'status' => 'cashed_out',
                ],
            ];
        });
    }
}
