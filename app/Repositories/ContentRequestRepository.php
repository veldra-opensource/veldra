<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Demandes de contenu des membres.
 */
final class ContentRequestRepository extends Repository
{
    protected string $table = 'content_requests';

    private const COLUMNS = 'r.`id`, r.`user_id`, r.`title`, r.`year`, r.`reference_url`, r.`description`, r.`status`,
                    r.`tmdb_id`, r.`tmdb_type`, r.`resolution`, r.`anonymous`, r.`sheet`,
                    r.`created_at`, r.`filled_at`, r.`filled_by`,
                    u.`username` AS `requester_name`,
                    c.`name` AS `category_name`, c.`slug` AS `category_slug`,
                    t.`id` AS `torrent_id`, t.`title` AS `torrent_title`';

    private const JOINS = 'FROM `content_requests` r
             JOIN `users` u ON u.`id` = r.`user_id`
             LEFT JOIN `torrent_categories` c ON c.`id` = r.`category_id`
             LEFT JOIN `torrents` t ON t.`id` = r.`torrent_id`';

    /**
     * Crée une demande ouverte.
     *
     * @param array<string, mixed> $fields Colonnes de `content_requests`.
     */
    public function create(array $fields): int
    {
        return $this->insert($fields);
    }

    /**
     * Liste paginée, ouvertes d'abord, avec demandeur, catégorie et torrent lié.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT ' . self::COLUMNS . ' ' . self::JOINS . "
             ORDER BY (r.`status` = 'open') DESC, r.`created_at` DESC, r.`id` DESC
             LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
    }

    /**
     * Une demande avec son demandeur, sa catégorie et son torrent.
     *
     * @return array<string, mixed>|null
     */
    public function detail(int $id): ?array
    {
        $lignes = $this->connection->select(
            'SELECT ' . self::COLUMNS . ' ' . self::JOINS . ' WHERE r.`id` = :id LIMIT 1',
            ['id' => $id],
        );

        return $lignes[0] ?? null;
    }

    /** Le torrent existe-t-il et est-il publié ? */
    public function torrentIsActive(int $torrentId): bool
    {
        return (int) $this->connection->scalar(
            "SELECT COUNT(*) FROM `torrents` WHERE `id` = :id AND `status` = 'active'",
            ['id' => $torrentId],
        ) > 0;
    }

    /**
     * Marque une demande ouverte comme remplie, en la liant à un torrent.
     *
     * @return bool false si la demande n'existe pas ou n'est plus ouverte : un
     *              remplissage ne se fait qu'une fois.
     */
    public function markFilled(int $id, ?int $torrentId, ?int $filledBy): bool
    {
        return $this->connection->execute(
            "UPDATE `content_requests`
             SET `status` = 'filled', `torrent_id` = :torrent_id, `filled_by` = :filled_by, `filled_at` = NOW()
             WHERE `id` = :id AND `status` = 'open'",
            ['torrent_id' => $torrentId, 'filled_by' => $filledBy, 'id' => $id],
        ) > 0;
    }

    /**
     * Retire une demande ; l'appartenance est vérifiée (seul l'auteur).
     */
    public function deleteForUser(int $id, int $userId): bool
    {
        return $this->connection->execute(
            'DELETE FROM `content_requests` WHERE `id` = :id AND `user_id` = :user_id',
            ['id' => $id, 'user_id' => $userId],
        ) > 0;
    }
}
