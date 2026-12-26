<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Connection;

/**
 * Ce que la reprise d'un torrent de l'ancien site demande à atlas_web en plus
 * d'une publication ordinaire : retrouver catégories et attributs par leur
 * slug, et rendre au torrent sa date d'origine.
 */
final class MigratedTorrentRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function categoryIdBySlug(string $slug): ?int
    {
        $id = $this->connection->scalar(
            'SELECT `id` FROM `torrent_categories` WHERE `slug` = :slug AND `is_active` = 1 LIMIT 1',
            ['slug' => $slug],
        );

        return $id === null || $id === false ? null : (int) $id;
    }

    /**
     * Identifiants des valeurs d'attributs désignées par leurs slugs, dans les
     * groupes de la catégorie donnée : le même slug existe dans plusieurs
     * catégories (Films, Séries…). Les slugs inconnus sont ignorés.
     *
     * @param array<string, array<int, string>> $grouped slug de groupe => slugs de valeurs
     * @return array<int, int>
     */
    public function valueIdsBySlugs(int $categoryId, array $grouped): array
    {
        $ids = [];

        foreach ($grouped as $groupSlug => $valueSlugs) {
            foreach (array_unique($valueSlugs) as $valueSlug) {
                $id = $this->connection->scalar(
                    'SELECT v.`id`
                     FROM `torrent_attribute_values` v
                     JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
                     WHERE g.`category_id` = :category AND g.`slug` = :group AND v.`slug` = :value
                     LIMIT 1',
                    ['category' => $categoryId, 'group' => (string) $groupSlug, 'value' => (string) $valueSlug],
                );

                if ($id !== null && $id !== false) {
                    $ids[] = (int) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Rend au torrent sa date de publication sur l'ancien site.
     */
    public function backdate(int $torrentId, string $createdAt): void
    {
        if (strtotime($createdAt) === false) {
            return;
        }

        $this->connection->execute(
            'UPDATE `torrents` SET `migration_seed_started_at` = `created_at`, `created_at` = :created_at WHERE `id` = :id',
            ['created_at' => $createdAt, 'id' => $torrentId],
        );
    }

    /**
     * Torrents repris de l'ancien site, publiés par le membre sans team.
     *
     * Une reprise porte `migration_seed_started_at` (posé par backdate) : c'est
     * ce qui la distingue d'un upload ordinaire.
     */
    public function countWithoutTeam(int $memberId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents`
             WHERE `uploader_id` = :uploader AND `team_id` IS NULL AND `migration_seed_started_at` IS NOT NULL',
            ['uploader' => $memberId],
        );
    }

    /** Rattache ces torrents à la team et rend le nombre de lignes changées. */
    public function attachTeam(int $memberId, int $teamId): int
    {
        return $this->connection->execute(
            'UPDATE `torrents` SET `team_id` = :team
             WHERE `uploader_id` = :uploader AND `team_id` IS NULL AND `migration_seed_started_at` IS NOT NULL',
            ['team' => $teamId, 'uploader' => $memberId],
        );
    }

    /**
     * Fiches reprises du membre encore en ligne, avec ce qu'il faut pour juger leur titre.
     *
     * Lecture seule. Le NFO sert à mesurer la résolution réelle de la vidéo.
     * Avec `$migratedOnly` à faux, toutes les fiches non retirées du membre
     * (déposées sur le site comprises), pour un contrôle de tout le catalogue.
     *
     * @return list<array{id: int, title: string, category_slug: string, nfo: string, description: string}>
     */
    public function titleRowsOf(int $memberId, bool $migratedOnly = true): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`title`, c.`slug` AS `category_slug`, COALESCE(t.`nfo`, \'\') AS `nfo`, COALESCE(t.`description`, \'\') AS `description`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`uploader_id` = :uploader' . ($migratedOnly ? ' AND t.`migration_seed_started_at` IS NOT NULL' : '') . '
               AND t.`status` <> \'removed\'
             ORDER BY t.`id`',
            ['uploader' => $memberId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'category_slug' => (string) $row['category_slug'],
            'nfo' => (string) $row['nfo'],
            'description' => (string) $row['description'],
        ], $rows);
    }

    /**
     * Fiches désignées une à une, hors fiches retirées, au même format que
     * `titleRowsOf()`.
     *
     * Pour des fiches qui ne portent pas la marque de reprise (restaurées,
     * rendues à un autre compte) : elles échappent à `titleRowsOf()`. Lecture
     * seule ; les identifiants inconnus sont ignorés.
     *
     * @param list<int> $ids
     * @return list<array{id: int, title: string, category_slug: string, nfo: string, description: string}>
     */
    public function titleRowsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $marks = [];
        $bindings = [];

        foreach ($ids as $position => $id) {
            $marks[] = ':id' . $position;
            $bindings['id' . $position] = $id;
        }

        $rows = $this->connection->select(
            'SELECT t.`id`, t.`title`, c.`slug` AS `category_slug`, COALESCE(t.`nfo`, \'\') AS `nfo`, COALESCE(t.`description`, \'\') AS `description`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`id` IN (' . implode(',', $marks) . ') AND t.`status` <> \'removed\'
             ORDER BY t.`id`',
            $bindings,
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'category_slug' => (string) $row['category_slug'],
            'nfo' => (string) $row['nfo'],
            'description' => (string) $row['description'],
        ], $rows);
    }

    /**
     * Membres qui ont au moins une fiche reprise encore en ligne (ou, avec
     * `$migratedOnly` à faux, au moins une fiche non retirée, reprise ou non).
     *
     * Lecture seule, sert aux scripts `titles-*` en mode `--all`.
     *
     * @return list<int>
     */
    public function memberIdsWithMigratedTorrents(bool $migratedOnly = true): array
    {
        $rows = $this->connection->select(
            'SELECT DISTINCT `uploader_id` FROM `torrents`
             WHERE ' . ($migratedOnly ? '`migration_seed_started_at` IS NOT NULL AND ' : '') . '`status` <> \'removed\'
             ORDER BY `uploader_id`',
        );

        return array_map(static fn (array $row): int => (int) $row['uploader_id'], $rows);
    }

    /**
     * Fiches reprises du membre avec ce qu'elles ont de renseigné : fiche TMDB,
     * groupes d'attributs cochés (genre, codec audio…) et NFO.
     *
     * Lecture seule, pour le contrôle `bin/sheets-audit`.
     *
     * @return list<array{id: int, category_id: int, category_slug: string, tmdb: bool, groups: list<string>, nfo: string, description: string}>
     */
    public function sheetAuditRowsOf(int $memberId): array
    {
        $rows = $this->connection->select(
            'SELECT t.`id`, t.`category_id`, MAX(c.`slug`) AS `category_slug`, t.`tmdb_id` IS NOT NULL AS `tmdb`, COALESCE(t.`nfo`, \'\') AS `nfo`, t.`description`,
                    COALESCE(GROUP_CONCAT(DISTINCT g.`slug`), \'\') AS `groups`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             LEFT JOIN `torrent_attributes` a ON a.`torrent_id` = t.`id`
             LEFT JOIN `torrent_attribute_values` v ON v.`id` = a.`value_id`
             LEFT JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE t.`uploader_id` = :uploader AND t.`migration_seed_started_at` IS NOT NULL
               AND t.`status` <> \'removed\'
             GROUP BY t.`id`
             ORDER BY t.`id`',
            ['uploader' => $memberId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'category_id' => (int) $row['category_id'],
            'tmdb' => (bool) $row['tmdb'],
            'groups' => $row['groups'] === '' ? [] : explode(',', (string) $row['groups']),
            'category_slug' => (string) $row['category_slug'],
            'nfo' => (string) $row['nfo'],
            'description' => (string) $row['description'],
        ], $rows);
    }

    /**
     * Slugs des codecs vidéo et audio cochés sur ces fiches.
     *
     * @param list<int> $torrentIds
     * @return array<int, array{video: list<string>, audio: list<string>}>
     */
    public function codecSlugsFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $params = [];
        $marks = [];

        foreach (array_values($torrentIds) as $index => $id) {
            $params['t' . $index] = $id;
            $marks[] = ':t' . $index;
        }

        $codecs = [];

        foreach ($this->connection->select(
            'SELECT a.`torrent_id`, g.`slug` AS `group_slug`, v.`slug`
             FROM `torrent_attributes` a
             JOIN `torrent_attribute_values` v ON v.`id` = a.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE a.`torrent_id` IN (' . implode(',', $marks) . ') AND g.`slug` IN (\'codec-video\', \'codec-audio\')
             ORDER BY v.`slug`',
            $params,
        ) as $row) {
            $key = $row['group_slug'] === 'codec-video' ? 'video' : 'audio';
            $codecs[(int) $row['torrent_id']][$key][] = (string) $row['slug'];
        }

        return array_map(static fn (array $c): array => ['video' => $c['video'] ?? [], 'audio' => $c['audio'] ?? []], $codecs);
    }

    /**
     * Chemins des fichiers (hors remplissage) de ces torrents.
     *
     * @param list<int> $torrentIds
     * @return array<int, list<string>>
     */
    public function filePathsFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $params = [];
        $marks = [];

        foreach (array_values($torrentIds) as $index => $id) {
            $params['t' . $index] = $id;
            $marks[] = ':t' . $index;
        }

        $paths = [];

        foreach ($this->connection->select(
            'SELECT `torrent_id`, `path` FROM `torrent_files`
             WHERE `torrent_id` IN (' . implode(',', $marks) . ') AND `is_padding` = 0
             ORDER BY `torrent_id`, `position`',
            $params,
        ) as $row) {
            $paths[(int) $row['torrent_id']][] = (string) $row['path'];
        }

        return $paths;
    }
}
