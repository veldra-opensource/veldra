<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Paliers de relance des publications en attente sans seed.
 */
final class TorrentSeedReminderRepository extends Repository
{
    protected string $table = 'torrent_seed_reminders';

    /**
     * Publications en attente depuis au moins `$minHours` heures, avec leur
     * âge et le dernier palier de relance atteint.
     *
     * Comme pour le refus automatique, une publication déjà validée une fois
     * puis repassée en attente n'est pas concernée.
     *
     * @return list<array{id: int, uploader_id: int, title: string, age_minutes: int, level: int}>
     */
    public function pendingSince(int $minHours, int $limit, int $afterId): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`uploader_id`, t.`title`,
                    TIMESTAMPDIFF(MINUTE, t.`created_at`, NOW()) AS `age_minutes`,
                    COALESCE(r.`level`, 0) AS `level`
             FROM `torrents` t
             LEFT JOIN `torrent_seed_reminders` r ON r.`torrent_id` = t.`id`
             WHERE t.`status` = \'pending\'
               AND t.`id` > :after_id
               AND t.`created_at` < (NOW() - INTERVAL :hours HOUR)
               AND NOT EXISTS (
                   SELECT 1 FROM `validated_torrent_publications` v
                   WHERE v.`user_id` = t.`uploader_id` AND v.`info_hash` = t.`info_hash`
               )
             ORDER BY t.`id` ASC
             LIMIT ' . max(1, $limit),
            ['hours' => max(1, $minHours), 'after_id' => $afterId],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'uploader_id' => (int) $row['uploader_id'],
                'title' => (string) $row['title'],
                'age_minutes' => (int) $row['age_minutes'],
                'level' => (int) $row['level'],
            ],
            $rows,
        );
    }

    /**
     * Enregistre le palier atteint ; `$sent` date la relance si elle est partie.
     */
    public function record(int $torrentId, int $level, bool $sent): void
    {
        $this->connection->execute(
            'INSERT INTO `torrent_seed_reminders` (`torrent_id`, `level`, `reminded_at`)
             VALUES (:id, :level, IF(:sent = 1, NOW(), NULL))
             ON DUPLICATE KEY UPDATE
                `level` = VALUES(`level`),
                `reminded_at` = IF(:sent_again = 1, NOW(), `reminded_at`)',
            ['id' => $torrentId, 'level' => $level, 'sent' => $sent ? 1 : 0, 'sent_again' => $sent ? 1 : 0],
        );
    }

    /**
     * Date de la dernière relance envoyée, par publication.
     *
     * @param list<int> $torrentIds
     * @return array<int, string>
     */
    public function lastSent(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $params = [];

        foreach (array_values($torrentIds) as $i => $id) {
            $params['id' . $i] = $id;
        }

        $rows = $this->connection->select(
            'SELECT `torrent_id`, `reminded_at` FROM `torrent_seed_reminders`
             WHERE `reminded_at` IS NOT NULL
               AND `torrent_id` IN (:' . implode(', :', array_keys($params)) . ')',
            $params,
        );

        $dates = [];

        foreach ($rows as $row) {
            $dates[(int) $row['torrent_id']] = (string) $row['reminded_at'];
        }

        return $dates;
    }
}
