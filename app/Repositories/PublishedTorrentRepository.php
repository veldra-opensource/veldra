<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Lecture des torrents déjà en ligne (statut « active »), pour le contrôle
 * du titre contre la fiche. Lecture seule.
 */
final class PublishedTorrentRepository extends Repository
{
    protected string $table = 'torrents';

    /**
     * @return list<array{id: int, title: string, size_bytes: int, created_at: string, uploader_id: int, uploader_name: string}>
     */
    public function active(): array
    {
        return $this->normalize($this->connection->select(
            'SELECT t.`id`, t.`title`, t.`size_bytes`, t.`created_at`, t.`uploader_id`, u.`username` AS `uploader_name`
             FROM `torrents` t JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE t.`status` = \'active\'
             ORDER BY t.`id` DESC',
        ));
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, title: string, size_bytes: int, created_at: string, uploader_id: int, uploader_name: string}>
     */
    public function byIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $params = [];

        foreach (array_values($ids) as $i => $id) {
            $params['id' . $i] = $id;
        }

        return $this->normalize($this->connection->select(
            'SELECT t.`id`, t.`title`, t.`size_bytes`, t.`created_at`, t.`uploader_id`, u.`username` AS `uploader_name`
             FROM `torrents` t JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE t.`status` = \'active\' AND t.`id` IN (:' . implode(', :', array_keys($params)) . ')',
            $params,
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, title: string, size_bytes: int, created_at: string, uploader_id: int, uploader_name: string}>
     */
    private function normalize(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'size_bytes' => (int) $row['size_bytes'],
            'created_at' => (string) $row['created_at'],
            'uploader_id' => (int) $row['uploader_id'],
            'uploader_name' => (string) $row['uploader_name'],
        ], $rows);
    }
}
