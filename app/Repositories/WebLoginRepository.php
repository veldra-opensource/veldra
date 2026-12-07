<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;
use SensitiveParameter;

/**
 * Connexion au site confirmée depuis le téléphone (empreintes seulement).
 */
final class WebLoginRepository extends Repository
{
    protected string $table = 'web_login_requests';

    public function isEnabled(int $userId): bool
    {
        $found = $this->connection->scalar(
            'SELECT 1 FROM `user_phone_login` WHERE `user_id` = :u',
            ['u' => $userId],
        );

        return $found !== null && $found !== false;
    }

    public function enable(int $userId): void
    {
        $this->connection->execute(
            'INSERT IGNORE INTO `user_phone_login` (`user_id`) VALUES (:u)',
            ['u' => $userId],
        );
    }

    public function disable(int $userId): void
    {
        $this->connection->execute('DELETE FROM `user_phone_login` WHERE `user_id` = :u', ['u' => $userId]);
        $this->connection->execute(
            'DELETE FROM `web_login_requests` WHERE `user_id` = :u AND `used_at` IS NULL',
            ['u' => $userId],
        );
    }

    /** L'échéance est calculée par la base, comme les comparaisons qui la relisent. */
    public function create(#[SensitiveParameter] string $hash, int $ttlSeconds): void
    {
        $this->connection->execute(
            'INSERT INTO `web_login_requests` (`token_hash`, `expires_at`)
             VALUES (:h, NOW() + INTERVAL :ttl SECOND)',
            ['h' => $hash, 'ttl' => $ttlSeconds],
        );
    }

    /**
     * Le téléphone d'un membre qui a activé la fonction approuve la demande.
     * Une seule requête conditionnelle : une demande n'est approuvée qu'une fois.
     */
    public function approve(#[SensitiveParameter] string $hash, int $userId): bool
    {
        return $this->connection->execute(
            'UPDATE `web_login_requests` SET `user_id` = :u, `approved_at` = NOW()
             WHERE `token_hash` = :h AND `approved_at` IS NULL AND `used_at` IS NULL
               AND `expires_at` > NOW()
               AND EXISTS (SELECT 1 FROM `user_phone_login` p WHERE p.`user_id` = :u2)',
            ['u' => $userId, 'h' => $hash, 'u2' => $userId],
        ) === 1;
    }

    /** 'pending' | 'approved' | 'gone' (inconnue, expirée ou déjà utilisée). */
    public function status(#[SensitiveParameter] string $hash): string
    {
        $row = $this->connection->selectOne(
            'SELECT `approved_at` IS NOT NULL AS approved FROM `web_login_requests`
             WHERE `token_hash` = :h AND `used_at` IS NULL AND `expires_at` > NOW()',
            ['h' => $hash],
        );

        if ($row === null) {
            return 'gone';
        }

        return (int) $row['approved'] === 1 ? 'approved' : 'pending';
    }

    /**
     * Consomme une demande approuvée et retourne le compte (usage unique).
     * Le membre doit toujours avoir la fonction activée.
     */
    public function consume(#[SensitiveParameter] string $hash): ?int
    {
        $userId = $this->connection->scalar(
            'SELECT r.`user_id` FROM `web_login_requests` r
             INNER JOIN `users` u ON u.`id` = r.`user_id` AND u.`deleted_at` IS NULL
             INNER JOIN `user_phone_login` p ON p.`user_id` = r.`user_id`
             WHERE r.`token_hash` = :h AND r.`approved_at` IS NOT NULL
               AND r.`used_at` IS NULL AND r.`expires_at` > NOW()',
            ['h' => $hash],
        );

        if ($userId === null || $userId === false) {
            return null;
        }

        $pris = $this->connection->execute(
            'UPDATE `web_login_requests` SET `used_at` = NOW()
             WHERE `token_hash` = :h AND `used_at` IS NULL',
            ['h' => $hash],
        );

        return $pris === 1 ? (int) $userId : null;
    }

    public function purge(): int
    {
        return $this->connection->execute(
            'DELETE FROM `web_login_requests` WHERE `expires_at` < NOW() - INTERVAL 1 HOUR',
        );
    }
}
