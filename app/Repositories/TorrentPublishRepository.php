<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Écritures liées à la publication d'un torrent.
 *
 * Séparées de TorrentRepository, qui sert la consultation : la file de
 * validation et la création lisent des torrents *non actifs*, invisibles pour
 * tout le reste du site. Les mêler exposerait ces lignes par inadvertance.
 */
final class TorrentPublishRepository extends Repository
{
    protected string $table = 'torrents';

    /**
     * Retrouve une publication portant la même empreinte.
     *
     * La clé `uq_torrents_info_hash` rend un doublon impossible en écriture ;
     * cette lecture sert à refuser le dépôt avant d'arriver à la base, et à
     * diriger le membre vers la fiche existante.
     *
     * @return array{id: int, title: string, status: string, uploader_id: ?int}|null
     */
    public function findDuplicate(string $infoHash): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT `id`, `title`, `status`, `uploader_id` FROM `torrents` WHERE `info_hash` = :hash LIMIT 1',
            ['hash' => $infoHash],
        );

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'uploader_id' => $row['uploader_id'] === null ? null : (int) $row['uploader_id'],
        ];
    }

    public function isPending(int $torrentId): bool
    {
        return $this->connection->scalar(
            'SELECT 1 FROM `torrents` WHERE `id` = :id AND `status` = \'pending\' LIMIT 1',
            ['id' => $torrentId],
        ) !== null;
    }

    /**
     * Insère le torrent et la liste de ses fichiers.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $this->connection->execute(
            'INSERT INTO `torrents` (
                `category_id`, `uploader_id`, `team_id`, `show_uploader`, `title`, `info_hash`,
                `tmdb_id`, `tmdb_type`, `imdb_id`, `tvdb_id`,
                `description`, `description_rendered`, `nfo`, `nfo_source`,
                `size_bytes`, `file_count`, `is_freeleech`, `freeleech_until`, `is_exclusive`,
                `is_public`, `announce_urls`, `status`, `published_at`, `publish_after_seed`, `request_id`, `deferred_migration`
             ) VALUES (
                :category_id, :uploader_id, :team_id, :show_uploader, :title, :info_hash,
                :tmdb_id, :tmdb_type, :imdb_id, :tvdb_id,
                :description, :description_rendered, :nfo, :nfo_source,
                :size_bytes, :file_count, :is_freeleech, :freeleech_until, :is_exclusive,
                :is_public, :announce_urls, :status,
                IF(:published = \'active\', NOW(), NULL), :publish_after_seed, :request_id, :deferred_migration
             )',
            [
                'category_id' => $data['category_id'],
                'uploader_id' => $data['uploader_id'],
                'team_id' => $data['team_id'],
                'show_uploader' => ($data['show_uploader'] ?? false) ? 1 : 0,
                'title' => $data['title'],
                'info_hash' => $data['info_hash'],
                'tmdb_id' => $data['tmdb_id'] ?? null,
                'tmdb_type' => $data['tmdb_type'] ?? null,
                'imdb_id' => $data['imdb_id'] ?? null,
                'tvdb_id' => $data['tvdb_id'] ?? null,
                'description' => $data['description'],
                'description_rendered' => $data['description_rendered'],
                'nfo' => $data['nfo'] ?? null,
                'nfo_source' => $data['nfo_source'] ?? null,
                'size_bytes' => $data['size_bytes'],
                'file_count' => $data['file_count'],
                'is_freeleech' => $data['is_freeleech'] ? 1 : 0,
                'freeleech_until' => $data['freeleech_until'] ?? null,
                'is_exclusive' => $data['is_exclusive'] ? 1 : 0,
                'is_public' => $data['is_public'] ? 1 : 0,
                'announce_urls' => $data['announce_urls'] === [] ? null : json_encode($data['announce_urls']),
                'status' => $data['status'],
                'published' => $data['status'],
                'publish_after_seed' => !empty($data['publish_after_seed']) ? 1 : 0,
                'request_id' => $data['request_id'] ?? null,
                'deferred_migration' => !empty($data['deferred_migration']) ? 1 : 0,
            ],
        );

        $torrentId = $this->connection->lastInsertId();

        foreach (array_values($data['files']) as $position => $file) {
            $this->connection->execute(
                'INSERT INTO `torrent_files` (`torrent_id`, `path`, `size_bytes`, `position`)
                 VALUES (:torrent_id, :path, :size_bytes, :position)',
                [
                    'torrent_id' => $torrentId,
                    'path' => $file['path'],
                    'size_bytes' => $file['size'],
                    'position' => $position,
                ],
            );
        }

        return $torrentId;
    }

    /**
     * Remplace la fiche technique d'une publication.
     */
    public function updateNfo(int $torrentId, string $nfo, string $source): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `nfo` = :nfo, `nfo_source` = :source WHERE `id` = :id',
            ['nfo' => $nfo, 'source' => $source, 'id' => $torrentId],
        );
    }

    /**
     * Identifiants externes (TMDB, IMDb, TVDB) d'une publication.
     */
    public function updateExternalIds(
        int $torrentId,
        ?int $tmdbId,
        ?string $imdbId,
        ?int $tvdbId,
        ?string $tmdbType = null,
    ): void {
        $this->connection->execute(
            'UPDATE `torrents`
             SET `tmdb_id` = :tmdb, `tmdb_type` = :type, `imdb_id` = :imdb, `tvdb_id` = :tvdb
             WHERE `id` = :id',
            ['tmdb' => $tmdbId, 'type' => $tmdbId === null ? null : $tmdbType, 'imdb' => $imdbId, 'tvdb' => $tvdbId, 'id' => $torrentId],
        );
    }

    /**
     * Met à jour ce qui se corrige après publication.
     *
     * `info_hash`, taille et liste des fichiers en sont exclus : ils décrivent
     * le contenu réel, que la correction d'une fiche ne change pas.
     *
     * @param array<string, mixed> $data
     */
    public function updateDetails(int $torrentId, array $data): void
    {
        // L'échéance du freeleech ne se renouvelle pas à chaque correction :
        // sans le COALESCE ci-dessous, il suffirait de réenregistrer sa fiche
        // pour repousser indéfiniment la fin du freeleech.
        $this->connection->execute(
            'UPDATE `torrents` SET
                `category_id` = :category_id,
                `team_id` = :team_id,
                `show_uploader` = :show_uploader,
                `title` = :title,
                `description` = :description,
                `description_rendered` = :description_rendered,
                `is_exclusive` = :is_exclusive,
                `is_freeleech` = :is_freeleech,
                `freeleech_until` = CASE
                    WHEN :flag = 0 THEN NULL
                    ELSE COALESCE(`freeleech_until`, :freeleech_until)
                END
             WHERE `id` = :id',
            [
                'category_id' => $data['category_id'],
                'team_id' => $data['team_id'],
                'show_uploader' => ($data['show_uploader'] ?? false) ? 1 : 0,
                'title' => $data['title'],
                'description' => $data['description'],
                'description_rendered' => $data['description_rendered'],
                'is_exclusive' => $data['is_exclusive'] ? 1 : 0,
                'is_freeleech' => $data['is_freeleech'] ? 1 : 0,
                'flag' => $data['is_freeleech'] ? 1 : 0,
                'freeleech_until' => $data['freeleech_until'] ?? null,
                'id' => $torrentId,
            ],
        );
    }

    /** @return array<int, int> Identifiants des torrents et de leurs auteurs. */
    public function waitingForSeedAfter(int $afterId): array
    {
        $rows = $this->connection->select(
            "SELECT id, uploader_id FROM torrents
             WHERE status = 'pending' AND publish_after_seed = 1 AND id > :after_id
             ORDER BY id LIMIT 100",
            ['after_id' => $afterId],
        );

        return array_map('intval', array_column($rows, 'uploader_id', 'id'));
    }

    public function publishAfterSeed(int $torrentId, int $uploaderId): bool
    {
        return $this->connection->execute(
            "UPDATE torrents SET status = 'active', published_at = NOW(), publish_after_seed = 0
             WHERE id = :id AND uploader_id = :uploader AND status = 'pending' AND publish_after_seed = 1",
            ['id' => $torrentId, 'uploader' => $uploaderId],
        ) === 1;
    }

    public function setStatus(int $torrentId, string $status): void
    {
        // La mise en ligne date le torrent dans le catalogue : validé
        // aujourd'hui, il passe en tête même s'il a été déposé avant.
        $this->connection->execute(
            "UPDATE `torrents`
             SET `published_at` = IF(:active = 'active' AND `status` <> 'active', NOW(), `published_at`),
                 `status` = :status, `publish_after_seed` = 0
             WHERE `id` = :id",
            ['active' => $status, 'status' => $status, 'id' => $torrentId],
        );
    }

    /**
     * Désengage l'uploader d'un torrent conservé au catalogue.
     *
     * Le torrent reste actif : la ligne n'est plus attribuée à l'auteur, la
     * modération prend la main sur la fiche.
     */
    public function retireUploader(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `uploader_retired_at` = NOW() WHERE `id` = :id',
            ['id' => $torrentId],
        );
    }

    private const PENDING_SELECT = <<<'SQL'
        SELECT t.`id`, t.`title`, t.`info_hash`, t.`size_bytes`, t.`file_count`,
               t.`is_exclusive`, t.`created_at`, t.`description_rendered`,
               t.`uploader_id`, t.`correction_requested_at`,
               c.`name` AS `category_name`,
               u.`username` AS `uploader_name`,
               tm.`name` AS `team_name`,
               t.`request_id`, cr.`title` AS `request_title`,
               CASE
                   WHEN cr.`tmdb_id` IS NULL OR t.`tmdb_id` IS NULL OR cr.`tmdb_type` IS NULL OR t.`tmdb_type` IS NULL THEN NULL
                   WHEN cr.`tmdb_id` = t.`tmdb_id` AND cr.`tmdb_type` = t.`tmdb_type` THEN 1
                   ELSE 0
               END AS `request_match`
        FROM `torrents` t
        JOIN `torrent_categories` c ON c.`id` = t.`category_id`
        JOIN `users` u ON u.`id` = t.`uploader_id`
        LEFT JOIN `teams` tm ON tm.`id` = t.`team_id`
        LEFT JOIN `content_requests` cr ON cr.`id` = t.`request_id`
        SQL;

    /**
     * File d'attente de validation, du plus ancien au plus récent.
     *
     * L'ordre est volontaire : une publication qui attend depuis trois jours
     * passe avant celle d'il y a une heure.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pending(int $limit, int $offset): array
    {
        return $this->connection->select(
            self::PENDING_SELECT . '
             WHERE t.`status` = \'pending\'
             ORDER BY t.`created_at` ASC, t.`id` ASC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
    }

    /**
     * Toute la file, réduite à ce qu'il faut pour la trier par preuve de
     * seed : identifiant et auteur, dans l'ordre d'ancienneté.
     *
     * @param string $author Pseudo en minuscules ; vide pour toute la file.
     * @return list<array{id: int, uploader_id: int, correction: bool}>
     */
    public function pendingRefs(string $author = ''): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`uploader_id`, (t.`correction_requested_at` IS NOT NULL) AS `correction` FROM `torrents` t
             JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE t.`status` = \'pending\'
               AND (:author = \'\' OR u.`username_canonical` = :author_name)
             ORDER BY t.`created_at` ASC, t.`id` ASC',
            ['author' => $author, 'author_name' => $author],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'uploader_id' => (int) $row['uploader_id'],
                'correction' => (bool) $row['correction'],
            ],
            $rows,
        );
    }

    /**
     * Auteurs ayant des publications en attente, avec leur nombre, pour proposer le filtre.
     *
     * @return list<array{username: string, total: int}>
     */
    public function pendingAuthors(): array
    {
        $rows = $this->connection->select(
            'SELECT u.`username`, COUNT(*) AS `total` FROM `torrents` t
             JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE t.`status` = \'pending\'
             GROUP BY u.`id`, u.`username`
             ORDER BY `total` DESC, u.`username` ASC
             LIMIT 100'
        );

        return array_map(
            static fn (array $row): array => ['username' => (string) $row['username'], 'total' => (int) $row['total']],
            $rows,
        );
    }

    /** L'auteur a modifié sa publication : plus de correction en attente de sa part. */
    public function clearCorrectionRequest(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `correction_requested_at` = NULL WHERE `id` = :id',
            ['id' => $torrentId],
        );
    }

    /** Note qu'une correction vient d'être demandée à l'auteur de cette publication. */
    public function markCorrectionRequested(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `correction_requested_at` = NOW() WHERE `id` = :id',
            ['id' => $torrentId],
        );
    }

    /**
     * Publications en attente d'après leurs identifiants, dans l'ordre donné.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function pendingByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $params = [];

        foreach (array_values($ids) as $i => $id) {
            $params['id' . $i] = $id;
        }

        $rows = $this->connection->select(
            self::PENDING_SELECT . '
             WHERE t.`status` = \'pending\'
               AND t.`id` IN (:' . implode(', :', array_keys($params)) . ')',
            $params,
        );

        $parId = array_column($rows, null, 'id');

        return array_values(array_filter(array_map(
            static fn (int $id): ?array => $parId[$id] ?? null,
            $ids,
        )));
    }

    /**
     * Premières publications en attente depuis plus de `$hours` heures.
     *
     * Une publication déjà validée une fois puis repassée en attente (après
     * une modification de son auteur) n'en fait pas partie : son ancienneté
     * ne dit rien du temps passé en relecture.
     *
     * Un torrent repris de l'ancien site compte son délai depuis sa reprise
     * (`migration_seed_started_at`), pas depuis sa date d'origine rendue à
     * `created_at` ; une reprise différée, que le membre complète quand il
     * veut, n'est jamais refusée faute de seed.
     *
     * @return list<array{id: int, uploader_id: int}>
     */
    public function pendingOlderThan(int $hours, int $limit): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`uploader_id` FROM `torrents` t
             WHERE t.`status` = \'pending\'
               AND t.`deferred_migration` = 0
               AND COALESCE(t.`migration_seed_started_at`, t.`created_at`) < (NOW() - INTERVAL :hours HOUR)
               AND NOT EXISTS (
                   SELECT 1 FROM `validated_torrent_publications` v
                   WHERE v.`user_id` = t.`uploader_id` AND v.`info_hash` = t.`info_hash`
               )
             ORDER BY t.`created_at` ASC, t.`id` ASC
             LIMIT ' . max(1, $limit),
            ['hours' => max(1, $hours)],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'uploader_id' => (int) $row['uploader_id']],
            $rows,
        );
    }

    public function countPending(): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` WHERE `status` = \'pending\''
        );
    }

    /**
     * Publications d'un membre qui ne sont pas encore en ligne.
     *
     * @return array<int, array<string, mixed>>
     */
    public function countOwnPending(int $userId): int
    {
        return (int) $this->connection->scalar(
            "SELECT COUNT(*) FROM torrents WHERE uploader_id = :user_id AND status = 'pending'",
            ['user_id' => $userId],
        );
    }

    public function countOwn(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` WHERE `uploader_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Tous les envois d'un membre, quel que soit leur état, du plus récent
     * au plus ancien. Réservé à son auteur : la liste montre aussi ce qui est
     * en attente ou refusé, que les autres ne voient pas.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginateOwn(int $userId, int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, t.`size_bytes`, t.`created_at`,
                    (t.`seeders` + t.`public_seeders`) AS `seeders`,
                    c.`name` AS `category_name`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`uploader_id` = :user_id
             ORDER BY t.`created_at` DESC, t.`id` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            ['user_id' => $userId],
        );
    }

    public function ownUnpublished(int $userId): array
    {
        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, t.`created_at`, c.`name` AS `category_name`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`uploader_id` = :user_id AND t.`status` <> \'active\'
             ORDER BY t.`created_at` DESC
             LIMIT 20',
            ['user_id' => $userId],
        );
    }

    /**
     * Torrents en ligne, dans la forme attendue par le tracker.
     *
     * Sert au rattrapage complet : le tracker n'apprend l'existence d'un
     * torrent qu'à sa mise en ligne, il faut donc pouvoir tout lui redonner.
     * Les publications en attente et retirées sont exclues — personne ne doit
     * pouvoir les annoncer.
     *
     * @return list<array{id: int, info_hash: string, is_freeleech: bool, is_public: bool}>
     */
    public function onlineForTracker(): array
    {
        // Actifs **et en attente** : un torrent en attente doit être connu du
        // tracker pour que son auteur puisse annoncer et prouver son seed —
        // condition de validation. Le tracker ne le voit pas pour autant
        // comme public : le hash n'est visible de personne.
        $rows = $this->connection->select(
            "SELECT `id`, `info_hash`, `is_freeleech`, `is_public`
             FROM `torrents`
             WHERE `status` IN ('active', 'pending')
             ORDER BY `id`",
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'info_hash' => (string) $row['info_hash'],
            'is_freeleech' => (bool) $row['is_freeleech'],
            'is_public' => (bool) $row['is_public'],
        ], $rows);
    }
}
