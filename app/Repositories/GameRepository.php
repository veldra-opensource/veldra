<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * État persistant des mini-jeux : parties de Mines et de Tower en cours,
 * pot progressif du Jackpot.
 *
 * Le règlement des points reste dans `GameService` (transaction + registre
 * bonus) ; ce repository ne fait que lire et écrire l'état des parties.
 */
final class GameRepository extends Repository
{
    /**
     * Identifiant de la partie de Mines active du membre, ou null.
     */
    public function activeMinesGameId(int $userId): mixed
    {
        return $this->connection->scalar(
            'SELECT `id` FROM `mines_games` WHERE `user_id` = :uid AND `status` = \'active\' LIMIT 1',
            ['uid' => $userId],
        );
    }

    /**
     * @param list<int> $mines
     */
    public function createMinesGame(int $userId, int $level, int $gridSize, int $mineCount, array $mines, int $cost): int
    {
        $this->connection->execute(
            'INSERT INTO `mines_games` (`user_id`, `level`, `grid_size`, `mine_count`, `mines`, `revealed`, `multiplier`, `cost`, `status`)
             VALUES (:uid, :level, :grid, :mines_count, :mines, :revealed, 1.00, :cost, \'active\')',
            [
                'uid' => $userId,
                'level' => $level,
                'grid' => $gridSize,
                'mines_count' => $mineCount,
                'mines' => json_encode($mines, JSON_THROW_ON_ERROR),
                'revealed' => json_encode([], JSON_THROW_ON_ERROR),
                'cost' => $cost,
            ],
        );

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMinesGame(int $gameId, bool $lock = false): ?array
    {
        return $this->connection->selectOne(
            $lock
                ? 'SELECT * FROM `mines_games` WHERE `id` = :id FOR UPDATE'
                : 'SELECT * FROM `mines_games` WHERE `id` = :id LIMIT 1',
            ['id' => $gameId],
        );
    }

    /**
     * @param list<int> $revealed
     */
    public function explodeMinesGame(int $gameId, array $revealed): void
    {
        $this->connection->execute(
            'UPDATE `mines_games` SET `hit` = 1, `status` = \'exploded\', `revealed` = :revealed WHERE `id` = :id',
            [
                'revealed' => json_encode($revealed, JSON_THROW_ON_ERROR),
                'id' => $gameId,
            ],
        );
    }

    /**
     * @param list<int> $revealed
     */
    public function advanceMinesGame(int $gameId, array $revealed, float $multiplier): void
    {
        $this->connection->execute(
            'UPDATE `mines_games` SET `revealed` = :revealed, `multiplier` = :mult WHERE `id` = :id',
            [
                'revealed' => json_encode($revealed, JSON_THROW_ON_ERROR),
                'mult' => $multiplier,
                'id' => $gameId,
            ],
        );
    }

    public function cashOutMinesGame(int $gameId): void
    {
        $this->connection->execute(
            'UPDATE `mines_games` SET `status` = \'cashed_out\' WHERE `id` = :id',
            ['id' => $gameId],
        );
    }

    /**
     * Identifiant de la partie de Tower active du membre, ou null.
     */
    public function activeTowerGameId(int $userId): mixed
    {
        return $this->connection->scalar(
            'SELECT `id` FROM `tower_games` WHERE `user_id` = :uid AND `status` = \'active\' LIMIT 1',
            ['uid' => $userId],
        );
    }

    /**
     * @param list<list<int>> $floorTraps
     */
    public function createTowerGame(int $userId, int $level, int $tiles, int $traps, array $floorTraps, int $cost): int
    {
        $this->connection->execute(
            'INSERT INTO `tower_games` (`user_id`, `level`, `tiles`, `traps`, `floor_traps`, `current_floor`, `multiplier`, `cost`, `status`)
             VALUES (:uid, :level, :tiles, :traps, :floor_traps, 0, 1.00, :cost, \'active\')',
            [
                'uid' => $userId,
                'level' => $level,
                'tiles' => $tiles,
                'traps' => $traps,
                'floor_traps' => json_encode($floorTraps, JSON_THROW_ON_ERROR),
                'cost' => $cost,
            ],
        );

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findTowerGame(int $gameId, bool $lock = false): ?array
    {
        return $this->connection->selectOne(
            $lock
                ? 'SELECT * FROM `tower_games` WHERE `id` = :id FOR UPDATE'
                : 'SELECT * FROM `tower_games` WHERE `id` = :id LIMIT 1',
            ['id' => $gameId],
        );
    }

    public function explodeTowerGame(int $gameId): void
    {
        $this->connection->execute(
            'UPDATE `tower_games` SET `status` = \'exploded\' WHERE `id` = :id',
            ['id' => $gameId],
        );
    }

    public function advanceTowerGame(int $gameId, int $floor, float $multiplier): void
    {
        $this->connection->execute(
            'UPDATE `tower_games` SET `current_floor` = :floor, `multiplier` = :mult WHERE `id` = :id',
            ['floor' => $floor, 'mult' => $multiplier, 'id' => $gameId],
        );
    }

    public function cashOutTowerGame(int $gameId): void
    {
        $this->connection->execute(
            'UPDATE `tower_games` SET `status` = \'cashed_out\' WHERE `id` = :id',
            ['id' => $gameId],
        );
    }

    /**
     * Pot progressif actuel du Jackpot (0 s'il n'existe pas encore).
     */
    public function lockJackpotPot(): float
    {
        $this->connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (\'games.jackpot_pot\', \'0\', \'string\', \'games\', 1, \'Pot progressif du Jackpot\')
             ON DUPLICATE KEY UPDATE `key` = `key`',
        );

        return (float) $this->connection->scalar(
            'SELECT `value` FROM `settings` WHERE `key` = \'games.jackpot_pot\' FOR UPDATE',
        );
    }

    public function saveJackpotPot(float $pot): void
    {
        $this->connection->execute(
            'UPDATE `settings` SET `value` = :pot WHERE `key` = \'games.jackpot_pot\'',
            ['pot' => (string) $pot],
        );
    }
}
