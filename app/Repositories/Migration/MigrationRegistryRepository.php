<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories\Migration;

use AtlasTorrent\Core\Database\Connection;

/**
 * Registre partagé de la migration Les Rescapés de YGG, côté Veldra.
 *
 * Le registre est tenu sur le serveur de migration (connexion
 * `migration_registry`) : c'est lui qui rattache un ancien compte à un compte
 * Veldra et qui y inscrit les fiches à compléter. Ici, on ne fait que lire les
 * fiches du membre connecté et les marquer reprises.
 *
 * Chaque requête est bornée au compte Veldra du membre ET à un rattachement
 * enregistré : un membre ne voit ni ne reprend jamais la fiche d'un autre.
 * Droits MySQL nécessaires : SELECT sur les deux tables, DELETE sur
 * `migration_pending_torrents`, UPDATE sur `account_migrations`.
 */
final class MigrationRegistryRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function pendingForUser(int $userId): array
    {
        return $this->connection->select(
            'SELECT p.`id`, p.`legacy_user_id`, p.`legacy_torrent_id`, p.`kind`, p.`reason`
             FROM `migration_pending_torrents` p
             JOIN `account_migrations` m ON m.`legacy_user_id` = p.`legacy_user_id` AND m.`user_id` = p.`user_id`
             WHERE p.`user_id` = :user ORDER BY p.`id`',
            ['user' => $userId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findPending(int $userId, int $pendingId): ?array
    {
        return $this->connection->selectOne(
            'SELECT p.`id`, p.`legacy_user_id`, p.`legacy_torrent_id`, p.`kind`, p.`reason`
             FROM `migration_pending_torrents` p
             JOIN `account_migrations` m ON m.`legacy_user_id` = p.`legacy_user_id` AND m.`user_id` = p.`user_id`
             WHERE p.`user_id` = :user AND p.`id` = :id',
            ['user' => $userId, 'id' => $pendingId],
        );
    }

    public function resolvePending(int $userId, int $pendingId): void
    {
        $this->connection->execute(
            'DELETE FROM `migration_pending_torrents` WHERE `user_id` = :user AND `id` = :id',
            ['user' => $userId, 'id' => $pendingId],
        );
    }

    /** Compte une fiche de plus reprise (bilan tenu par le serveur de migration). */
    public function addMigrated(int $userId, int $legacyUserId): void
    {
        $this->connection->execute(
            'UPDATE `account_migrations` SET `torrents_migrated` = `torrents_migrated` + 1
             WHERE `legacy_user_id` = :legacy AND `user_id` = :user',
            ['legacy' => $legacyUserId, 'user' => $userId],
        );
    }
}
