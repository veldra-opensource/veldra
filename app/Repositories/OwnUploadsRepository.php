<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Support\TitleWords;

/**
 * « Mes envois » : les torrents d'un membre, tous états, avec recherche et
 * filtre « sans seedeur ».
 *
 * Réservé à l'auteur : la liste montre aussi ce qui est en attente ou refusé,
 * que les autres ne voient pas.
 */
final class OwnUploadsRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function count(int $userId, string $search = '', bool $withoutSeeders = false): int
    {
        [$where, $bindings] = $this->filter($userId, $search, $withoutSeeders);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` t WHERE ' . $where,
            $bindings,
        );
    }

    /**
     * Du plus récent au plus ancien.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(int $userId, int $limit, int $offset, string $search = '', bool $withoutSeeders = false): array
    {
        [$where, $bindings] = $this->filter($userId, $search, $withoutSeeders);

        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, t.`size_bytes`, t.`created_at`,
                    (t.`seeders` + t.`public_seeders`) AS `seeders`,
                    c.`name` AS `category_name`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE ' . $where . '
             ORDER BY t.`created_at` DESC, t.`id` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );
    }

    /**
     * Les mots de la recherche doivent tous figurer dans le titre (voir TitleWords).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function filter(int $userId, string $search, bool $withoutSeeders): array
    {
        $where = ['t.`uploader_id` = :user_id'];
        $bindings = ['user_id' => $userId];

        [$mots, $parametres] = TitleWords::conditions('t.`title`', $search);
        $where = [...$where, ...$mots];
        $bindings += $parametres;

        if ($withoutSeeders) {
            $where[] = "t.`status` = 'active' AND (t.`seeders` + t.`public_seeders`) = 0";
        }

        return [implode(' AND ', $where), $bindings];
    }
}
