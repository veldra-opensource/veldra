<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Games;

/**
 * Mines : jeu de grille interactif persistant (révélation et encaissement).
 *
 * Consommé par `GameService`, qui fournit le règlement atomique
 * (`settle()`/`refus()`) et les dépendances de base.
 */
trait MinesGame
{
    /**
     * Démarre une partie de Mines interactive.
     *
     * Le choix est le niveau de difficulté (1, 2 ou 3). Le serveur tire les
     * mines, débite le coût, et persiste l'état de la partie. Les positions
     * des mines ne sont JAMAIS envoyées au client tant que la partie est active.
     *
     * @return PlayResult
     */
    private function mines(int $userId, string $game, int $cost, string $choice): array
    {
        $level = (int) strtolower(trim($choice));

        if (!isset(self::MINES_LEVELS[$level])) {
            return $this->refus('Niveau invalide (1, 2 ou 3).', $game);
        }

        $config = self::MINES_LEVELS[$level];
        $gridSize = $config['grid_size'];
        $mineCount = $config['mine_count'];
        $totalCells = $gridSize * $gridSize;

        // Vérifier qu'il n'y a pas déjà une partie active
        $activeGame = $this->games->activeMinesGameId($userId);

        if ($activeGame !== null) {
            return $this->refus('Vous avez déjà une partie de Mines en cours.', $game);
        }

        // Tirer les positions des mines
        $positions = range(0, $totalCells - 1);
        shuffle($positions);
        $mines = array_slice($positions, 0, $mineCount);
        sort($mines);

        // Débiter le coût atomiquement
        $debit = $this->connection->transaction(function () use ($userId, $game, $cost): int {
            $solde = $this->ledger->lockBalance($userId);

            if ($solde < $cost) {
                return -1;
            }

            $this->ledger->record($userId, -$cost, self::REASON_GAME, $game, null);
            $this->bonus->refresh($userId);

            return 0;
        });

        if ($debit === -1) {
            return $this->refus('Solde insuffisant pour jouer.', $game);
        }

        // Persister l'état de la partie
        $gameId = $this->games->createMinesGame($userId, $level, $gridSize, $mineCount, $mines, $cost);

        return [
            'ok' => true,
            'message' => "Mines niveau {$level} : {$gridSize}×{$gridSize}, {$mineCount} mines. Bonne chance !",
            'game' => $game,
            'result' => 'win',
            'reward' => 0,
            'cost' => $cost,
            'data' => [
                'game_id' => $gameId,
                'level' => $level,
                'grid_size' => $gridSize,
                'mine_count' => $mineCount,
                'total_cells' => $totalCells,
                'revealed' => [],
                'multiplier' => 1.0,
                'safe_count' => 0,
                'hit' => false,
                'status' => 'active',
            ],
        ];
    }
    /**
     * Révèle une case dans une partie de Mines en cours.
     *
     * @return PlayResult
     */
    public function revealMines(int $userId, int $gameId, int $position): array
    {
        $blocked = $this->gamesBlocked($userId, GameCatalog::MINES);

        if ($blocked !== null) {
            return $this->refus($blocked, GameCatalog::MINES);
        }

        return $this->connection->transaction(function () use ($userId, $gameId, $position): array {
            $game = $this->games->findMinesGame($gameId, lock: true);

            if ($game === null || (int) $game['user_id'] !== $userId || $game['status'] !== 'active') {
                return $this->refus('Partie introuvable ou terminée.', GameCatalog::MINES);
            }

            $gridSize = (int) $game['grid_size'];
            $totalCells = $gridSize * $gridSize;
            $mines = json_decode((string) $game['mines'], true, 512, JSON_THROW_ON_ERROR);
            $revealed = json_decode((string) $game['revealed'], true, 512, JSON_THROW_ON_ERROR) ?? [];
            $mineCount = (int) $game['mine_count'];
            $level = (int) $game['level'];
            $multPerSafe = self::MINES_LEVELS[$level]['mult_per_safe'];

            if ($position < 0 || $position >= $totalCells) {
                return $this->refus('Position invalide.', GameCatalog::MINES);
            }

            if (in_array($position, $revealed, true)) {
                return $this->refus('Case déjà révélée.', GameCatalog::MINES);
            }

            $isMine = in_array($position, $mines, true);

            if ($isMine) {
                // Game over : révéler toutes les mines
                $this->games->explodeMinesGame($gameId, array_merge($revealed, [$position]));

                $safeCount = count($revealed);

                return [
                    'ok' => true,
                    'message' => "Mines : BOOM ! Une mine après {$safeCount} case(s) sûre(s) — perdu.",
                    'game' => GameCatalog::MINES,
                    'result' => 'lose',
                    'reward' => 0,
                    'cost' => (int) $game['cost'],
                    'data' => [
                        'game_id' => $gameId,
                        'level' => $level,
                        'grid_size' => $gridSize,
                        'mine_count' => $mineCount,
                        'position' => $position,
                        'is_mine' => true,
                        'mines' => $mines,
                        'revealed' => array_merge($revealed, [$position]),
                        'safe_count' => $safeCount,
                        'multiplier' => (float) $game['multiplier'],
                        'hit' => true,
                        'status' => 'exploded',
                    ],
                ];
            }

            // Case sûre : ajouter à revealed, mettre à jour le multiplicateur
            $revealed[] = $position;
            $safeCount = count($revealed);
            $multiplier = round($multPerSafe ** $safeCount, 2);

            $this->games->advanceMinesGame($gameId, $revealed, $multiplier);

            // Vérifier si toutes les cases sûres sont révélées (victoire automatique)
            $safeCells = $totalCells - $mineCount;
            $allSafeRevealed = $safeCount >= $safeCells;

            if ($allSafeRevealed) {
                // Encaissement automatique : toutes les cases sûres sont révélées
                return $this->cashoutMines($userId, $gameId);
            }

            return [
                'ok' => true,
                'message' => "Case sûre ! ×{$multiplier}",
                'game' => GameCatalog::MINES,
                'result' => 'win',
                'reward' => 0,
                'cost' => (int) $game['cost'],
                'data' => [
                    'game_id' => $gameId,
                    'level' => $level,
                    'grid_size' => $gridSize,
                    'mine_count' => $mineCount,
                    'position' => $position,
                    'is_mine' => false,
                    'revealed' => $revealed,
                    'safe_count' => $safeCount,
                    'multiplier' => $multiplier,
                    'hit' => false,
                    'status' => 'active',
                ],
            ];
        });
    }
    /**
     * Encaisse les gains d'une partie de Mines en cours.
     *
     * @return PlayResult
     */
    public function cashoutMines(int $userId, int $gameId): array
    {
        $blocked = $this->gamesBlocked($userId, GameCatalog::MINES);

        if ($blocked !== null) {
            return $this->refus($blocked, GameCatalog::MINES);
        }

        return $this->connection->transaction(function () use ($userId, $gameId): array {
            $game = $this->games->findMinesGame($gameId, lock: true);

            if ($game === null || (int) $game['user_id'] !== $userId || $game['status'] !== 'active') {
                return $this->refus('Partie introuvable ou terminée.', GameCatalog::MINES);
            }

            $multiplier = (float) $game['multiplier'];
            $cost = (int) $game['cost'];
            $reward = (int) round($cost * $multiplier);
            $level = (int) $game['level'];
            $gridSize = (int) $game['grid_size'];
            $mineCount = (int) $game['mine_count'];
            $mines = json_decode((string) $game['mines'], true, 512, JSON_THROW_ON_ERROR);
            $revealed = json_decode((string) $game['revealed'], true, 512, JSON_THROW_ON_ERROR) ?? [];
            $safeCount = count($revealed);

            $this->games->cashOutMinesGame($gameId);
            if ($reward > 0) {
                $this->ledger->record($userId, $reward, self::REASON_GAME, GameCatalog::MINES . '_win', null);
                $this->bonus->refresh($userId);
            }

            return [
                'ok' => true,
                'message' => "Mines : encaissement à ×{$multiplier} ({$safeCount} case(s) sûre(s)) — +" . ($reward - $cost) . ' pts !',
                'game' => GameCatalog::MINES,
                'result' => 'win',
                'reward' => $reward,
                'cost' => $cost,
                'data' => [
                    'game_id' => $gameId,
                    'level' => $level,
                    'grid_size' => $gridSize,
                    'mine_count' => $mineCount,
                    'mines' => $mines,
                    'revealed' => $revealed,
                    'safe_count' => $safeCount,
                    'multiplier' => $multiplier,
                    'hit' => false,
                    'status' => 'cashed_out',
                ],
            ];
        });
    }
}
