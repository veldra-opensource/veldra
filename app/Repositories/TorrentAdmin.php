<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

/**
 * Vue d'administration : recherche tous statuts et marquage freeleech.
 *
 * Consommé par `TorrentRepository`, qui fournit les clauses partagées
 * (`searchClause()`, `listSelect()`, `listQuery()`…) et la connexion.
 */
trait TorrentAdmin
{
    /**
     * Catalogue en ligne, dans la forme attendue par le diagnostic global.
     *
     * Volontairement maigre : le diagnostic croise ces lignes avec les
     * compteurs du tracker, et charger les descriptions rendues de tout le
     * catalogue pour n'afficher qu'un titre serait du gaspillage.
     *
     * @return list<array{id: int, title: string, info_hash: string, is_public: bool, is_freeleech: bool, freeleech_auto: bool, swarm_alerted_at: string|null, public_seeders: int, public_leechers: int, created_at: string, uploader_id: int|null, uploader_retired: bool}>
     */
    public function allActiveForDiagnostic(): array
    {
        $rows = $this->connection->select(
            "SELECT `id`, `title`, `info_hash`, `is_public`, `is_freeleech`, `freeleech_auto`,
                    `swarm_alerted_at`, `public_seeders`, `public_leechers`, `created_at`,
                    `uploader_id`, `uploader_retired_at`
             FROM `torrents`
             WHERE `status` = 'active'
             ORDER BY `id`",
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'info_hash' => (string) $row['info_hash'],
            'is_public' => (bool) $row['is_public'],
            'is_freeleech' => (bool) $row['is_freeleech'],
            'freeleech_auto' => (bool) $row['freeleech_auto'],
            'swarm_alerted_at' => $row['swarm_alerted_at'],
            'public_seeders' => (int) $row['public_seeders'],
            'public_leechers' => (int) $row['public_leechers'],
            'created_at' => (string) $row['created_at'],
            'uploader_id' => $row['uploader_id'] !== null ? (int) $row['uploader_id'] : null,
            'uploader_retired' => $row['uploader_retired_at'] !== null,
        ], $rows);
    }
    /**
     * Recherche du panneau d'administration, tous statuts confondus.
     *
     * Le catalogue public n'expose que les torrents en ligne : ni les
     * publications en attente, ni celles retirées. Le staff a besoin des trois,
     * sans quoi un torrent refusé par erreur est introuvable.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(string $search, string $status, int $limit, int $offset): array
    {
        [$where, $params] = $this->adminFilters($search, $status);

        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, t.`is_public`, t.`is_freeleech`,
                    t.`size_bytes`, t.`seeders`, t.`leechers`, t.`created_at`,
                    t.`public_seeders`, t.`public_leechers`,
                    c.`name` AS `category_name`,
                    u.`username` AS `uploader_name`
             FROM `torrents` t
             LEFT JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             LEFT JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE ' . $where . '
             ORDER BY t.`id` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        );
    }
    /**
     * Torrents encore marqués exclusifs dont l'exclusivité est échue.
     *
     * La durée se compte depuis la mise à disposition (publication, à défaut
     * création), pas depuis un éventuel re-marquage par l'auteur.
     *
     * @return list<array{id: int, title: string}>
     */
    public function exclusivesOlderThan(int $days, int $limit): array
    {
        $lignes = $this->connection->select(
            'SELECT `id`, `title` FROM `torrents`
             WHERE `is_exclusive` = 1 AND COALESCE(`published_at`, `created_at`) < (NOW() - INTERVAL :days DAY)
             ORDER BY `id` LIMIT ' . max(1, $limit),
            ['days' => $days],
        );

        return array_map(
            static fn (array $ligne): array => ['id' => (int) $ligne['id'], 'title' => (string) $ligne['title']],
            $lignes,
        );
    }

    /** Retire le marquage exclusif ; faux si le torrent ne l'avait déjà plus. */
    public function endExclusive(int $id): bool
    {
        return $this->connection->execute(
            'UPDATE `torrents` SET `is_exclusive` = 0 WHERE `id` = :id AND `is_exclusive` = 1',
            ['id' => $id],
        ) === 1;
    }

    public function correctTitle(int $id, string $previous, string $title): bool
    {
        return $this->connection->execute(
            'UPDATE `torrents` SET `title` = :title WHERE `id` = :id AND BINARY `title` = BINARY :previous',
            ['title' => $title, 'id' => $id, 'previous' => $previous],
        ) === 1;
    }

    /**
     * Titre et statut d'un torrent, tous statuts confondus.
     *
     * @return array{title: string, status: string}|null
     */
    public function titleAndStatus(int $id): ?array
    {
        $ligne = $this->connection->selectOne(
            'SELECT `title`, `status` FROM `torrents` WHERE `id` = :id',
            ['id' => $id],
        );

        return $ligne === null ? null : ['title' => (string) $ligne['title'], 'status' => (string) $ligne['status']];
    }

    public function adminCount(string $search, string $status): int
    {
        [$where, $params] = $this->adminFilters($search, $status);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` t
             LEFT JOIN `users` u ON u.`id` = t.`uploader_id`
             WHERE ' . $where,
            $params,
        );
    }
    /**
     * Condition et paramètres communs à la liste et à son décompte.
     *
     * Partagés pour que la pagination ne puisse pas porter sur un ensemble
     * différent de celui qu'elle prétend compter.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function adminFilters(string $search, string $status): array
    {
        $conditions = ['1 = 1'];
        $params = [];

        if (in_array($status, ['active', 'pending', 'removed'], true)) {
            $conditions[] = 't.`status` = :status';
            $params['status'] = $status;
        }

        $search = trim($search);

        if ($search !== '') {
            [
                'where' => $searchWhere,
                'bindings' => $searchBindings,
            ] = $this->searchClause($search, 't.');

            // Un identifiant se cherche aussi bien qu'un titre : le staff
            // arrive souvent avec un numéro tiré d'un signalement.
            // Un placeholder nommé ne peut pas servir deux fois : la
            // préparation est native (ATTR_EMULATE_PREPARES à false), et PDO
            // ne réécrit alors pas les répétitions.
            if (ctype_digit($search)) {
                $conditions[] = '(t.`id` = :id OR ' . $searchWhere . ' OR u.`username` LIKE :like_user)';
                $params['id'] = (int) $search;
            } else {
                $conditions[] = '(' . $searchWhere . ' OR u.`username` LIKE :like_user OR t.`info_hash` = :hash)';
                $params['hash'] = strtolower($search);
            }

            $params += $searchBindings;
            $params['like_user'] = '%' . $search . '%';
        }

        return [implode(' AND ', $conditions), $params];
    }
    /**
     * Pose ou lève le marquage freeleech d'un torrent.
     *
     * Le drapeau n'était posé qu'à la publication : le droit
     * `torrent.freeleech` existait sans qu'aucun écran ne permette de s'en
     * servir ensuite.
     */
    public function setFreeleech(int $id, bool $isFreeleech): void
    {
        // Le staff décide sans échéance : poser le drapeau à la main efface la
        // date de publication, le lever aussi. C'est une décision explicite,
        // elle n'a pas à s'éteindre toute seule au bout de trois jours.
        $this->connection->execute(
            'UPDATE `torrents`
             SET `is_freeleech` = :f, `freeleech_until` = NULL
             WHERE `id` = :id',
            ['f' => $isFreeleech ? 1 : 0, 'id' => $id],
        );
    }

    /**
     * Publications en ligne qui n'ont pas de fiche TMDB.
     *
     * Sert au rattrapage : pendant des semaines, un titre accentué ne pouvait
     * pas être reconnu, et ces publications sont sorties sans résumé ni
     * affiche. Elles se traitent par petits lots, pour ne pas saturer TMDB.
     *
     * Les publications jamais examinées passent d'abord ; celles déjà
     * examinées sans résultat attendent `$retryDays` jours, sinon les mêmes
     * lignes bloqueraient le lot à chaque passe.
     *
     * @return list<array{id: int, title: string, description: string, category_slug: string}>
     */
    public function activeWithoutTmdb(int $limit, int $retryDays = 30): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`, t.`description`, c.`slug` AS `category_slug`
             FROM `torrents` t
             INNER JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`status` = 'active' AND t.`tmdb_id` IS NULL
               AND (t.`tmdb_checked_at` IS NULL
                    OR t.`tmdb_checked_at` < NOW() - INTERVAL " . max(1, $retryDays) . " DAY)
             ORDER BY (t.`tmdb_checked_at` IS NULL) DESC, t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    /**
     * Une publication sans fiche TMDB, quel que soit son statut (envoi tout
     * juste fait, en attente comprise), dans la forme du rattrapage.
     *
     * @return array<string, mixed>|null Null si elle a déjà une fiche ou n'existe pas.
     */
    public function withoutTmdbById(int $id): ?array
    {
        $ligne = $this->connection->selectOne(
            "SELECT t.`id`, t.`title`, t.`description`, c.`slug` AS `category_slug`
             FROM `torrents` t
             INNER JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`id` = :id AND t.`tmdb_id` IS NULL AND t.`status` IN ('active', 'pending')",
            ['id' => $id],
        );

        return $ligne === null || $ligne === [] ? null : $ligne;
    }

    /**
     * Note qu'une publication a été examinée sans résultat (fiche ou affiche).
     */
    public function markTmdbChecked(int $id, string $what = 'fiche'): void
    {
        $colonne = match ($what) {
            'images' => 'tmdb_images_checked_at',
            'genres' => 'tmdb_genres_checked_at',
            default => 'tmdb_checked_at',
        };

        $this->connection->execute(
            'UPDATE `torrents` SET `' . $colonne . '` = NOW() WHERE `id` = :id',
            ['id' => $id],
        );
    }

    /**
     * Publications dont la fiche TMDB est connue mais qui n'ont aucun genre.
     *
     * Seules celles dont la catégorie a un groupe « genre » sont retenues, et
     * seulement si aucune valeur de ce groupe n'est déjà posée : un genre
     * choisi par quelqu'un n'est jamais retouché.
     *
     * @return list<array{id: int, title: string, category_id: int, tmdb_id: int, tmdb_type: ?string}>
     */
    public function activeWithTmdbWithoutGenre(int $limit, int $retryDays = 7): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`, t.`category_id`, t.`tmdb_id`, t.`tmdb_type`
             FROM `torrents` t
             INNER JOIN `torrent_attribute_groups` g ON g.`category_id` = t.`category_id` AND g.`slug` = 'genre'
             WHERE t.`status` = 'active'
               AND t.`tmdb_id` IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1 FROM `torrent_attributes` ta
                   INNER JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
                   WHERE ta.`torrent_id` = t.`id` AND v.`group_id` = g.`id`
               )
               AND (t.`tmdb_genres_checked_at` IS NULL
                    OR t.`tmdb_genres_checked_at` < NOW() - INTERVAL " . max(1, $retryDays) . " DAY)
             ORDER BY (t.`tmdb_genres_checked_at` IS NULL) DESC, t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    /**
     * Publications dont la fiche TMDB est connue mais qui n'ont aucune image.
     *
     * Le cas se produit quand l'affiche n'a pas pu être récupérée au moment
     * de la publication — réseau, quota, conversion — ou quand la publication
     * est antérieure à ce rattrapage. Rien ne les reprenait : le rattrapage
     * principal ne regarde que les fiches sans identifiant, et celles-ci en
     * ont un.
     *
     * @return list<array{id: int, title: string, tmdb_id: int, tmdb_type: ?string}>
     */
    public function activeWithTmdbWithoutImage(int $limit, int $retryDays = 7): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`, t.`tmdb_id`, t.`tmdb_type`
             FROM `torrents` t
             LEFT JOIN `torrent_screenshots` s ON s.`torrent_id` = t.`id`
             WHERE t.`status` = 'active'
               AND t.`tmdb_id` IS NOT NULL
               AND s.`id` IS NULL
               AND (t.`tmdb_images_checked_at` IS NULL
                    OR t.`tmdb_images_checked_at` < NOW() - INTERVAL " . max(1, $retryDays) . " DAY)
             ORDER BY (t.`tmdb_images_checked_at` IS NULL) DESC, t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    /**
     * Publications qui ont une fiche TMDB mais dont on ignore la nature.
     *
     * Elles datent d'avant la colonne `tmdb_type` : leur identifiant est
     * connu, mais pas l'adresse à construire. Le rattrapage les reprend pour
     * retrouver cette information.
     *
     * @return list<array{id: int, title: string, tmdb_id: int, imdb_id: ?string}>
     */
    public function activeWithTmdbWithoutType(int $limit): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`, t.`tmdb_id`, t.`imdb_id`
             FROM `torrents` t
             WHERE t.`status` = 'active'
               AND t.`tmdb_id` IS NOT NULL
               AND t.`tmdb_type` IS NULL
             ORDER BY t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    /**
     * Nature de la fiche TMDB, écrite seule.
     *
     * Rien d'autre n'est touché : la publication est déjà complète, il ne
     * manquait que de quoi construire le lien.
     */
    public function setTmdbType(int $id, string $type): void
    {
        if ($type !== 'movie' && $type !== 'tv') {
            return;
        }

        $this->connection->execute(
            'UPDATE `torrents` SET `tmdb_type` = :type WHERE `id` = :id AND `tmdb_type` IS NULL',
            ['type' => $type, 'id' => $id],
        );
    }

    /**
     * Complète une publication avec ce que TMDB a donné.
     *
     * Chaque champ est facultatif : on n'écrase jamais ce qui existe déjà,
     * l'appelant ne transmet que ce qui manquait.
     */
    public function completeFromTmdb(
        int $id,
        ?int $tmdbId,
        ?string $imdbId,
        ?string $description,
        ?string $rendered,
        ?string $tmdbType = null,
    ): void {
        $colonnes = [];
        $valeurs = ['id' => $id];

        foreach ([
            'tmdb_id' => $tmdbId,
            'tmdb_type' => $tmdbType,
            'imdb_id' => $imdbId,
            'description' => $description,
            'description_rendered' => $rendered,
        ] as $colonne => $valeur) {
            if ($valeur !== null) {
                $colonnes[] = '`' . $colonne . '` = :' . $colonne;
                $valeurs[$colonne] = $valeur;
            }
        }

        if ($colonnes === []) {
            return;
        }

        $this->connection->execute(
            'UPDATE `torrents` SET ' . implode(', ', $colonnes) . ' WHERE `id` = :id',
            $valeurs,
        );
    }

    /**
     * Titres en ligne à passer en revue, à partir d'un identifiant.
     *
     * Le parcours se fait par identifiant croissant : la passe avance d'un
     * lot au suivant sans jamais repasser sur les mêmes lignes, et sans
     * colonne supplémentaire en base.
     *
     * @param list<string> $categorySlugs Fragments de slug acceptés.
     * @return list<array{id: int, title: string}>
     */
    public function activeTitlesAfter(int $afterId, int $limit, array $categorySlugs): array
    {
        if ($categorySlugs === []) {
            return [];
        }

        $conditions = [];
        $params = ['after' => $afterId];

        foreach (array_values($categorySlugs) as $index => $fragment) {
            $conditions[] = 'c.`slug` LIKE :slug' . $index;
            $params['slug' . $index] = '%' . $fragment . '%';
        }

        return $this->connection->select(
            "SELECT t.`id`, t.`title`
             FROM `torrents` t
             INNER JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`status` = 'active' AND t.`id` > :after AND (" . implode(' OR ', $conditions) . ")
             ORDER BY t.`id` ASC
             LIMIT " . max(1, $limit),
            $params,
        );
    }

    /** Un autre torrent en ligne porte-t-il déjà ce titre ? */
    public function titleTakenByOther(int $id, string $title): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` WHERE `id` <> :id AND BINARY `title` = BINARY :title',
            ['id' => $id, 'title' => $title],
        ) > 0;
    }
}
