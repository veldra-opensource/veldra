<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Publications refusées par le staff ou par le refus automatique.
 *
 * Seule la décision la plus récente compte : un torrent retiré après coup
 * pour une autre raison (`torrent.removed`) n'est pas un refus à rouvrir.
 */
final class RefusedTorrentRepository extends Repository
{
    protected string $table = 'torrents';

    /** Condition : le torrent est retiré et sa dernière décision est un refus. */
    private const REFUSED = "t.`status` = 'removed'
        AND l.`id` = (
            SELECT MAX(l2.`id`) FROM `moderation_log` l2
            WHERE l2.`target_type` = 'torrent' AND l2.`target_id` = t.`id`
              AND l2.`action` IN ('torrent.rejected', 'torrent.auto_rejected', 'torrent.removed')
        )
        AND l.`action` IN ('torrent.rejected', 'torrent.auto_rejected')";

    private const FROM = "FROM `torrents` t
        JOIN `moderation_log` l ON l.`target_type` = 'torrent' AND l.`target_id` = t.`id`";

    public function total(): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) ' . self::FROM . ' WHERE ' . self::REFUSED,
        );
    }

    /**
     * @return list<array{id: int, title: string, action: string, detail: ?string, refused_at: string}>
     */
    public function page(int $limit, int $offset): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`title`, l.`action`, l.`detail`, l.`created_at` AS refused_at '
            . self::FROM . ' WHERE ' . self::REFUSED
            . ' ORDER BY l.`id` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'action' => (string) $row['action'],
            'detail' => $row['detail'] === null ? null : (string) $row['detail'],
            'refused_at' => (string) $row['refused_at'],
        ], $rows);
    }

    public function isRefused(int $torrentId): bool
    {
        return $this->connection->scalar(
            'SELECT 1 ' . self::FROM . ' WHERE t.`id` = :id AND ' . self::REFUSED . ' LIMIT 1',
            ['id' => $torrentId],
        ) !== null;
    }

    /**
     * Remet la publication en attente et relance son délai de seed.
     *
     * Les horloges repartent de maintenant : sans cela, le refus automatique
     * (48 h après le dépôt) la refuserait de nouveau à sa prochaine passe.
     */
    public function reopen(int $torrentId): bool
    {
        return $this->connection->execute(
            "UPDATE `torrents`
             SET `status` = 'pending', `created_at` = NOW(),
                 `migration_seed_started_at` = IF(`migration_seed_started_at` IS NULL, NULL, NOW())
             WHERE `id` = :id AND `status` = 'removed'",
            ['id' => $torrentId],
        ) > 0;
    }
}
