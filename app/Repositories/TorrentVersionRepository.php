<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Lecture des versions déjà publiées (ou en attente) d'une même œuvre.
 *
 * Sert à montrer à l'uploader ce qui existe avant qu'il ne publie, et à
 * repérer un doublon possible pour la modération. Rien n'est écrit ici.
 */
final class TorrentVersionRepository extends Repository
{
    protected string $table = 'torrents';

    /**
     * Torrents en ligne ou en attente rattachés à une fiche TMDB.
     *
     * Un ancien dépôt sans type TMDB reste candidat : le refuser ferait
     * passer à côté d'un vrai doublon pour une simple colonne vide.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forWork(int $tmdbId, ?string $type, ?int $excludeId = null): array
    {
        return $this->connection->select(
            'SELECT `id`, `title`, `status`, `size_bytes`, `seeders`, `uploader_id`, `created_at`
             FROM `torrents`
             WHERE `tmdb_id` = :tmdb
               AND `status` IN (\'pending\', \'active\')
               AND (:type_vide = 1 OR `tmdb_type` IS NULL OR `tmdb_type` = :type)
               AND `id` <> :exclude
             ORDER BY `id` DESC
             LIMIT 100',
            [
                'tmdb' => $tmdbId,
                'type_vide' => $type === null ? 1 : 0,
                'type' => $type ?? '',
                'exclude' => $excludeId ?? 0,
            ],
        );
    }

    /**
     * Identité TMDB et titre d'un torrent.
     *
     * @return array{title: string, tmdb_id: int, tmdb_type: ?string}|null Null sans fiche TMDB.
     */
    public function identity(int $torrentId): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT `title`, `tmdb_id`, `tmdb_type` FROM `torrents` WHERE `id` = :id AND `tmdb_id` IS NOT NULL',
            ['id' => $torrentId],
        );

        if ($row === null) {
            return null;
        }

        return [
            'title' => (string) $row['title'],
            'tmdb_id' => (int) $row['tmdb_id'],
            'tmdb_type' => $row['tmdb_type'] === null ? null : (string) $row['tmdb_type'],
        ];
    }

    /**
     * Valeurs d'attributs des torrents donnés : identifiant → groupe → valeurs.
     *
     * @param array<int, int> $torrentIds
     * @return array<int, array<string, array<int, string>>>
     */
    public function attributesFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $bindings = [];
        $marques = [];

        foreach (array_values($torrentIds) as $i => $id) {
            $marques[] = ':t' . $i;
            $bindings['t' . $i] = $id;
        }

        $rows = $this->connection->select(
            'SELECT ta.`torrent_id`, g.`slug` AS `group_slug`, v.`slug` AS `value_slug`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` IN (' . implode(', ', $marques) . ')',
            $bindings,
        );

        $parTorrent = [];

        foreach ($rows as $row) {
            $parTorrent[(int) $row['torrent_id']][(string) $row['group_slug']][] = (string) $row['value_slug'];
        }

        return $parTorrent;
    }

    /**
     * Libellés lisibles des attributs : identifiant → groupe → noms.
     *
     * Même lecture que {@see attributesFor()}, avec les noms affichables
     * (« x264 / H.264 ») à la place des identifiants internes.
     *
     * @param array<int, int> $torrentIds
     * @return array<int, array<string, array<int, string>>>
     */
    public function labelsFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $bindings = [];
        $marques = [];

        foreach (array_values($torrentIds) as $i => $id) {
            $marques[] = ':t' . $i;
            $bindings['t' . $i] = $id;
        }

        $rows = $this->connection->select(
            'SELECT ta.`torrent_id`, g.`slug` AS `group_slug`, v.`name` AS `value_name`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` IN (' . implode(', ', $marques) . ')
             ORDER BY v.`position`, v.`id`',
            $bindings,
        );

        $parTorrent = [];

        foreach ($rows as $row) {
            $parTorrent[(int) $row['torrent_id']][(string) $row['group_slug']][] = (string) $row['value_name'];
        }

        return $parTorrent;
    }

    /**
     * Slugs de groupe et de valeur des identifiants de valeurs donnés.
     *
     * Sert à comparer un dépôt qui n'existe pas encore (il n'a que des
     * identifiants de formulaire) aux versions déjà publiées, qui se lisent
     * par slugs.
     *
     * @param array<int, int> $valueIds
     * @return array<string, array<int, string>> Groupe → slugs de valeurs.
     */
    public function slugsForValues(array $valueIds): array
    {
        if ($valueIds === []) {
            return [];
        }

        $in = implode(',', array_map('intval', $valueIds));

        $rows = $this->connection->select(
            'SELECT g.`slug` AS `group_slug`, v.`slug` AS `value_slug`
             FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE v.`id` IN (' . $in . ')',
        );

        $parGroupe = [];

        foreach ($rows as $row) {
            $parGroupe[(string) $row['group_slug']][] = (string) $row['value_slug'];
        }

        return $parGroupe;
    }
}
