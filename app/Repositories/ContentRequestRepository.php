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
                    r.`tmdb_id`, r.`tmdb_type`, r.`resolution`, r.`anonymous`, r.`bounty`, r.`vote_count`, r.`sheet`,
                    r.`created_at`, r.`filled_at`, r.`filled_by`,
                    u.`username` AS `requester_name`,
                    c.`name` AS `category_name`, c.`slug` AS `category_slug`,
                    t.`id` AS `torrent_id`, t.`title` AS `torrent_title`';

    /** Comparaison des fiches TMDB : 1, 0, ou NULL si l'une manque. Alias r et t. */
    private const MATCH = 'CASE
            WHEN r.`tmdb_id` IS NULL OR t.`tmdb_id` IS NULL OR r.`tmdb_type` IS NULL OR t.`tmdb_type` IS NULL THEN NULL
            WHEN r.`tmdb_id` = t.`tmdb_id` AND r.`tmdb_type` = t.`tmdb_type` THEN 1
            ELSE 0
        END';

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
     * Liste paginée, ouvertes d'abord, les plus votées en tête, avec demandeur, catégorie et torrent lié.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT ' . self::COLUMNS . ' ' . self::JOINS . "
             ORDER BY (r.`status` = 'open') DESC, r.`vote_count` DESC, r.`created_at` DESC, r.`id` DESC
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

    /**
     * Verrouille une demande jusqu'à la fin de la transaction et la relit.
     *
     * Sert à ne décider (verser, rembourser) que sur un état que personne ne
     * peut changer en parallèle. À appeler dans une transaction.
     *
     * @return array{id: int, user_id: int, status: string, bounty: int, title: string}|null
     */
    public function lockForUpdate(int $id): ?array
    {
        $lignes = $this->connection->select(
            'SELECT `id`, `user_id`, `status`, `bounty`, `title` FROM `content_requests` WHERE `id` = :id FOR UPDATE',
            ['id' => $id],
        );

        if ($lignes === []) {
            return null;
        }

        return [
            'id' => (int) $lignes[0]['id'],
            'user_id' => (int) $lignes[0]['user_id'],
            'status' => (string) $lignes[0]['status'],
            'bounty' => (int) $lignes[0]['bounty'],
            'title' => (string) $lignes[0]['title'],
        ];
    }

    /** Le torrent existe-t-il et est-il publié ? */
    public function torrentIsActive(int $torrentId): bool
    {
        return $this->activeTorrentUploader($torrentId) !== null;
    }

    /**
     * Auteur d'un torrent publié, ou null si le torrent n'existe pas ou n'est
     * pas publié.
     */
    public function activeTorrentUploader(int $torrentId): ?int
    {
        $uploader = $this->connection->scalar(
            "SELECT `uploader_id` FROM `torrents` WHERE `id` = :id AND `status` = 'active'",
            ['id' => $torrentId],
        );

        return $uploader === null || $uploader === false ? null : (int) $uploader;
    }

    /**
     * Pose la prime d'une demande ouverte qui n'en a pas encore.
     *
     * @return bool false si la demande n'est pas à `$userId`, n'est plus
     *              ouverte ou porte déjà une prime.
     */
    public function setBounty(int $id, int $userId, int $amount): bool
    {
        return $this->connection->execute(
            "UPDATE `content_requests` SET `bounty` = :amount
             WHERE `id` = :id AND `user_id` = :user_id AND `status` = 'open' AND `bounty` = 0",
            ['amount' => $amount, 'id' => $id, 'user_id' => $userId],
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

    /**
     * Demandes ouvertes proposées à l'envoi d'un torrent : les plus votées
     * d'abord.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openForPicker(int $limit): array
    {
        return $this->connection->select(
            "SELECT `id`, `title`, `year`, `resolution`, `bounty`, `vote_count`, `tmdb_id`, `tmdb_type`
             FROM `content_requests`
             WHERE `status` = 'open'
             ORDER BY `bounty` DESC, `vote_count` DESC, `created_at` DESC
             LIMIT " . max(1, $limit)
        );
    }

    public function isOpen(int $id): bool
    {
        return (int) $this->connection->scalar(
            "SELECT COUNT(*) FROM `content_requests` WHERE `id` = :id AND `status` = 'open'",
            ['id' => $id],
        ) > 0;
    }

    /** Demande visée par un torrent à l'envoi, s'il y en a une. */
    public function requestOfTorrent(int $torrentId): ?int
    {
        $id = $this->connection->scalar(
            'SELECT `request_id` FROM `torrents` WHERE `id` = :id',
            ['id' => $torrentId],
        );

        return $id === null || $id === false ? null : (int) $id;
    }

    /**
     * La fiche TMDB du torrent est-elle celle de la demande ?
     *
     * @return bool|null null quand l'un des deux n'a pas de fiche : rien ne
     *                   permet alors de comparer.
     */
    public function torrentMatches(int $requestId, int $torrentId): ?bool
    {
        $rows = $this->connection->select(
            'SELECT ' . self::MATCH . ' AS `ok`
             FROM `content_requests` r, `torrents` t
             WHERE r.`id` = :r AND t.`id` = :t',
            ['r' => $requestId, 't' => $torrentId],
        );

        $ok = $rows[0]['ok'] ?? null;

        return $ok === null ? null : (int) $ok === 1;
    }

    /**
     * Torrents déposés pour répondre à une demande, avec leur état et la
     * correspondance de fiche.
     *
     * @return array<int, array<string, mixed>>
     */
    public function proposals(int $requestId): array
    {
        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, u.`username` AS `uploader_name`, ' . self::MATCH . ' AS `match_ok`
             FROM `torrents` t
             JOIN `content_requests` r ON r.`id` = t.`request_id`
             JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE t.`request_id` = :r AND t.`status` IN (\'active\', \'pending\')
             ORDER BY t.`created_at`, t.`id`',
            ['r' => $requestId],
        );
    }
}
