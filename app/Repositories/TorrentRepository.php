<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Torrents du catalogue.
 *
 * Les compteurs seeders/leechers/times_completed sont une copie locale des
 * valeurs du tracker, actualisée à l'affichage via l'API interne lorsque
 * celui-ci est joignable (TRACKER_ENGINE.md) : ils ne sont jamais la source
 * de vérité.
 */
final class TorrentRepository extends Repository
{
    protected string $table = 'torrents';

    /**
     * Colonnes de liste, communes au catalogue, aux favoris et aux teams.
     * La team du torrent est jointe à gauche : un torrent sans team a des
     * champs team_* nuls, que la vue ignore.
     */
    private const LIST_COLUMNS = 't.`id`, t.`category_id`, t.`title`, t.`info_hash`,
        t.`description_rendered`, t.`size_bytes`, t.`file_count`, t.`seeders`,
        t.`leechers`, t.`times_completed`, t.`is_freeleech`, t.`is_exclusive`,
        t.`is_public`, t.`public_seeders`, t.`public_leechers`, t.`public_completed`, t.`created_at`,
        COALESCE(t.`published_at`, t.`created_at`) AS `available_at`,
        t.`uploader_retired_at`, t.`tmdb_id`, t.`imdb_id`, t.`tvdb_id`, t.`show_uploader`,
        (t.`nfo` IS NOT NULL) AS `has_nfo`,
        c.`name` AS `category_name`, c.`slug` AS `category_slug`,
        cp.`name` AS `category_parent_name`, cp.`slug` AS `category_parent_slug`,
        u.`username` AS `uploader_name`,
        tm.`name` AS `team_name`, tm.`slug` AS `team_slug`, tm.`color` AS `team_color`';

    use TorrentSearch;
    use TorrentListing;
    use TorrentShowcase;
    use TorrentStats;
    use TorrentAdmin;
    use TorrentFreeleech;
    use TorrentSwarm;
    /**
     * Liste antéchronologique restreinte par une condition.
     *
     * Mutualise les vitrines de l'accueil, qui ne diffèrent que par leur
     * filtre : une seule écriture des jointures et de l'ordre.
     *
     * @param array<string, mixed> $bindings
     * @param list<int> $favoriteIds
     * @return array<int, array<string, mixed>>
     */
    private function listQuery(
        string $where,
        array $bindings,
        int $limit,
        array $favoriteIds,
        int $userId,
        bool $hideAdult = false,
    ): array {
        [$favoriteClause, $favoriteBindings] = $this->favoriteClause($favoriteIds, $userId);

        if ($hideAdult) {
            $where .= ' AND ' . implode(' ', $this->adultClause(true));
        }

        return $this->connection->select(
            $this->listSelect($favoriteClause)
            . ' WHERE ' . $where
            . ' ORDER BY COALESCE(t.`published_at`, t.`created_at`) DESC, t.`id` DESC'
            . ' LIMIT ' . max(1, $limit),
            $bindings + $favoriteBindings,
        );
    }

    /**
     * Condition de recherche du catalogue (FULLTEXT, repli LIKE).
     *
     * L'index FULLTEXT InnoDB de MariaDB indexe des mots entiers d'au moins
     * `innodb_ft_min_token_size` caractères (3). Une recherche se décompose
     * donc :
     * - si aucun mot n'atteint cette taille (« 4k », « uhd »), le FULLTEXT ne
     *   matcherait rien : on retombe sur le LIKE, qui balaie la table mais
     *   répond — ces recherches sont rares et bornées par la pagination ;
     * - sinon, BOOLEAN MODE sans opérateur fait un OU implicite sur les mots :
     *   « avatar dune » retrouve les deux, le tri par score classe ensuite.
     *   Chaque mot est suivi d'une astérisque (`cow*`) pour couvrir les mots
     *   qui commencent par lui : « cow » retrouve aussi « Cowboy ». Les tokens
     *   ne contiennent que des lettres et des chiffres (le découpage les a
     *   déjà débarrassés des opérateurs de syntaxe FULLTEXT), l'astérisque
     *   ajoutée est donc sans risque.
     *
     * Les bindings d'ordre ont un nom distinct (`q2`) de ceux du filtre (`q1`)
     * : PDO en prepares natifs rejette un paramètre nommé répété, et le score
     * doit pouvoir apparaître dans le WHERE et l'ORDER BY de la même requête.
     *
     * @return array{where: string, bindings: array<string, string>, order: string, orderBindings: array<string, string>}
     */
    private function searchClause(string $search, string $alias = ''): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $indexable = false;

        foreach ($tokens as $token) {
            if (mb_strlen($token) >= 3) {
                $indexable = true;

                break;
            }
        }

        if (!$indexable) {
            $like = '%' . addcslashes($search, '\\%_') . '%';

            return [
                'where' => "({$alias}`title` LIKE :search1 OR {$alias}`description` LIKE :search2)",
                'bindings' => ['search1' => $like, 'search2' => $like],
                'order' => '',
                'orderBindings' => [],
            ];
        }

        $query = implode(' ', array_map(static fn (string $token): string => $token . '*', $tokens));

        return [
            'where' => "MATCH ({$alias}`title`, {$alias}`description`) AGAINST (:q1 IN BOOLEAN MODE)",
            'bindings' => ['q1' => $query],
            'order' => "MATCH ({$alias}`title`, {$alias}`description`) AGAINST (:q2 IN BOOLEAN MODE) DESC",
            'orderBindings' => ['q2' => $query],
        ];
    }

    /**
     * Condition d'exclusion des torrents adultes.
     *
     * Le drapeau vit sur la catégorie, pas sur le torrent : décider le statut
     * adulte au niveau du contenu aurait exigé de juger chaque release, alors
     * qu'une catégorie est une déclaration unique. La clause porte le préfixe
     * de table pour servir les requêtes à alias (`t.`) comme sans.
     *
     * @return array<int, string>
     */
    private function adultClause(bool $hideAdult, string $table = 't'): array
    {
        if (!$hideAdult) {
            return [];
        }

        return [$table . '.`category_id` NOT IN (
            SELECT `id` FROM `torrent_categories` WHERE `is_adult` = 1
        )'];
    }

    /**
     * Corps du SELECT de liste : colonnes, jointures. La clause favori est
     * injectée par l'appelant (constante '1' pour une liste de favoris).
     */
    private function listSelect(string $favoriteClause): string
    {
        return 'SELECT ' . self::LIST_COLUMNS . ',
                (' . $favoriteClause . ') AS `is_favorite`,
                (SELECT s.`filename` FROM `torrent_screenshots` s
                 WHERE s.`torrent_id` = t.`id` ORDER BY s.`position` LIMIT 1) AS `preview_filename`,
                (SELECT s.`filename` FROM `torrent_screenshots` s
                 WHERE s.`torrent_id` = t.`id` AND s.`height` > s.`width`
                 ORDER BY s.`position` LIMIT 1) AS `poster_filename`,
                (SELECT COUNT(*) FROM `torrent_comments` cm
                 WHERE cm.`torrent_id` = t.`id`) AS `comment_count`
         FROM `torrents` t
         JOIN `torrent_categories` c ON c.`id` = t.`category_id`
         LEFT JOIN `torrent_categories` cp ON cp.`id` = c.`parent_id`
         JOIN `users` u ON u.`id` = t.`uploader_id`
         LEFT JOIN `teams` tm ON tm.`id` = t.`team_id`';
    }

    /**
     * Conditions de filtrage par attributs.
     *
     * Un groupe se lit « OU » (1080p **ou** 4K), plusieurs groupes se lisent
     * « ET » (1080p **et** BluRay) : c'est ainsi qu'on affine une recherche, en
     * élargissant à l'intérieur d'une dimension et en restreignant entre elles.
     *
     * Les identifiants sont déjà résolus depuis la base et passés en entiers,
     * jamais des valeurs d'URL brutes.
     *
     * @param array<int, array<int, int>> $groups
     * @return array<int, string>
     */
    private function attributeClauses(array $groups, string $table = 't'): array
    {
        $clauses = [];

        foreach ($groups as $valueIds) {
            if ($valueIds === []) {
                continue;
            }

            $in = implode(',', array_map('intval', $valueIds));

            $clauses[] = 'EXISTS (
                SELECT 1 FROM `torrent_attributes` ta
                WHERE ta.`torrent_id` = ' . $table . '.`id` AND ta.`value_id` IN (' . $in . ')
            )';
        }

        return $clauses;
    }

    /**
     * Conditions de la recherche avancée : taille, dates d'ajout, seedeurs
     * minimum, uploader et tags.
     *
     * Toutes les valeurs arrivent déjà validées par le contrôleur ; le
     * repository se borne à les placer dans des requêtes préparées. Les tags
     * sont filtrés par slug via une sous-requête EXISTS : exiger plusieurs
     * tags impose plusieurs EXISTS, chaque tag devant être présent.
     *
     * @param array<string, mixed> $filters
     * @return array{0: array<int, string>, 1: array<string, mixed>}
     */
    private function advancedClauses(array $filters, string $table = 't'): array
    {
        $where = [];
        $bindings = [];

        if (($filters['size_min'] ?? null) !== null) {
            $where[] = $table . '.`size_bytes` >= :size_min';
            $bindings['size_min'] = (int) $filters['size_min'];
        }

        if (($filters['size_max'] ?? null) !== null) {
            $where[] = $table . '.`size_bytes` <= :size_max';
            $bindings['size_max'] = (int) $filters['size_max'];
        }

        if (($filters['added_from'] ?? null) !== null) {
            $where[] = $table . '.`created_at` >= :added_from';
            $bindings['added_from'] = (string) $filters['added_from'];
        }

        if (($filters['added_to'] ?? null) !== null) {
            $where[] = $table . '.`created_at` <= :added_to';
            $bindings['added_to'] = (string) $filters['added_to'];
        }

        if (($filters['published_within'] ?? null) !== null) {
            // Calculé par la base plutôt qu'en PHP : NOW() et les dates
            // stockées partagent le même fuseau, quelle que soit l'horloge web.
            $where[] = 'COALESCE(' . $table . '.`published_at`, ' . $table . '.`created_at`)'
                . ' >= NOW() - INTERVAL :published_within HOUR';
            $bindings['published_within'] = (int) $filters['published_within'];
        }

        if (($filters['exclude_uploader_id'] ?? null) !== null) {
            $where[] = $table . '.`uploader_id` <> :exclude_uploader_id';
            $bindings['exclude_uploader_id'] = (int) $filters['exclude_uploader_id'];
        }

        if (($filters['seeders_min'] ?? null) !== null) {
            // Le compte affiché additionne seedeurs privés et publics : le
            // filtre doit suivre ce que le visiteur voit.
            $where[] = '(' . $table . '.`seeders` + ' . $table . '.`public_seeders`) >= :seeders_min';
            $bindings['seeders_min'] = (int) $filters['seeders_min'];
        }

        if (($filters['uploader'] ?? null) !== null) {
            $where[] = $table . '.`uploader_id` IN (
                SELECT `id` FROM `users` WHERE `username` LIKE :uploader
            )';
            $bindings['uploader'] = '%' . addcslashes((string) $filters['uploader'], '\\%_') . '%';
        }

        $tags = array_values(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? $v : '', (array) ($filters['tags'] ?? [])),
            static fn (string $v): bool => $v !== '',
        ));

        if ($tags !== []) {
            foreach (array_slice($tags, 0, 20) as $i => $slug) {
                $clef = 'tag_' . $i;
                $where[] = 'EXISTS (
                    SELECT 1 FROM `torrent_tag_torrent` tt
                    JOIN `torrent_tags` tg ON tg.`id` = tt.`tag_id`
                    WHERE tt.`torrent_id` = ' . $table . '.`id` AND tg.`slug` = :' . $clef . '
                )';
                $bindings[$clef] = $slug;
            }
        }

        return [$where, $bindings];
    }

    /**
     * Clause is_favorite pour marquer les torrents d'un membre.
     *
     * @param list<int> $favoriteIds
     * @return array{string, array<string, int>}
     */
    private function favoriteClause(array $favoriteIds, int $userId): array
    {
        if ($favoriteIds === []) {
            return ['0', []];
        }

        $in = implode(',', array_map('intval', $favoriteIds));

        return [
            'EXISTS (SELECT 1 FROM `torrent_favorites` f
                 WHERE f.`torrent_id` = t.`id` AND f.`user_id` = :user_id
                   AND f.`torrent_id` IN (' . $in . '))',
            ['user_id' => $userId],
        ];
    }
}
