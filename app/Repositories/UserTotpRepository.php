<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;
use SensitiveParameter;

/**
 * Secrets TOTP (chiffrés) des comptes.
 *
 * Un compte a au plus une ligne : en attente de confirmation tant que
 * `confirmed_at` est nul, active ensuite.
 */
final class UserTotpRepository extends Repository
{
    protected string $table = 'user_totp';
    protected string $primaryKey = 'user_id';

    /**
     * @return array{secret_enc: string, confirmed: bool, last_step: int}|null
     */
    public function state(int $userId): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT `secret_enc`, `confirmed_at`, `last_step` FROM `user_totp` WHERE `user_id` = :id LIMIT 1',
            ['id' => $userId],
        );

        if ($row === null) {
            return null;
        }

        return [
            'secret_enc' => (string) $row['secret_enc'],
            'confirmed' => $row['confirmed_at'] !== null,
            'last_step' => (int) $row['last_step'],
        ];
    }

    /**
     * Enregistre un secret en attente. Remplace un secret non confirmé ; un
     * secret déjà actif n'est jamais écrasé ici.
     */
    public function savePending(int $userId, #[SensitiveParameter] string $secretEnc): void
    {
        $this->connection->execute(
            'DELETE FROM `user_totp` WHERE `user_id` = :id AND `confirmed_at` IS NULL',
            ['id' => $userId],
        );
        $this->connection->execute(
            'INSERT INTO `user_totp` (`user_id`, `secret_enc`) VALUES (:id, :secret)',
            ['id' => $userId, 'secret' => $secretEnc],
        );
    }

    /**
     * Active le secret en attente. Une seule requête conditionnelle : deux
     * confirmations simultanées ne peuvent pas toutes deux réussir.
     */
    public function markConfirmed(int $userId, int $step): bool
    {
        return $this->connection->execute(
            'UPDATE `user_totp` SET `confirmed_at` = NOW(), `last_step` = :step
             WHERE `user_id` = :id AND `confirmed_at` IS NULL',
            ['id' => $userId, 'step' => $step],
        ) === 1;
    }

    /**
     * Avance le dernier pas accepté, si et seulement s'il est plus récent :
     * un code déjà utilisé, ou plus ancien, est refusé.
     */
    public function advanceStep(int $userId, int $step): bool
    {
        return $this->connection->execute(
            'UPDATE `user_totp` SET `last_step` = :step
             WHERE `user_id` = :id AND `confirmed_at` IS NOT NULL AND `last_step` < :limit',
            ['id' => $userId, 'step' => $step, 'limit' => $step],
        ) === 1;
    }

    public function remove(int $userId): void
    {
        $this->connection->execute('DELETE FROM `user_totp` WHERE `user_id` = :id', ['id' => $userId]);
    }
}
