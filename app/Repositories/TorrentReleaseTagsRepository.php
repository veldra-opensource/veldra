<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Lecture des valeurs de fiche d'une série de torrents, en une requête : pour
 * compléter un titre (langue audio, source) ou pour montrer au staff ce que
 * l'auteur a coché. Lecture seule : le classement des torrents reste l'affaire
 * de TorrentAttributeRepository.
 */
final class TorrentReleaseTagsRepository extends Repository
{
    protected string $table = 'torrent_attributes';

    /**
     * Libellés des valeurs de fiche, par torrent puis par groupe.
     *
     * @param list<int> $torrentIds
     * @param list<string> $groupSlugs
     * @return array<int, array<string, list<string>>>
     */
    public function namesFor(array $torrentIds, array $groupSlugs): array
    {
        return $this->valuesFor($torrentIds, $groupSlugs, 'name');
    }

    /**
     * Slugs des valeurs de fiche, par torrent puis par groupe : la forme que
     * comprend la reprise (« 4k-2160p », « vff-france »).
     *
     * @param list<int> $torrentIds
     * @param list<string> $groupSlugs
     * @return array<int, array<string, list<string>>>
     */
    public function slugsFor(array $torrentIds, array $groupSlugs): array
    {
        return $this->valuesFor($torrentIds, $groupSlugs, 'slug');
    }

    /**
     * @param list<int> $torrentIds
     * @param list<string> $groupSlugs
     * @param 'name'|'slug' $column
     * @return array<int, array<string, list<string>>>
     */
    private function valuesFor(array $torrentIds, array $groupSlugs, string $column): array
    {
        if ($torrentIds === [] || $groupSlugs === []) {
            return [];
        }

        $params = [];
        $torrents = [];
        $groupes = [];

        foreach (array_values($torrentIds) as $index => $id) {
            $params['t' . $index] = $id;
            $torrents[] = ':t' . $index;
        }

        foreach (array_values($groupSlugs) as $index => $slug) {
            $params['g' . $index] = $slug;
            $groupes[] = ':g' . $index;
        }

        $rows = $this->connection->select(
            'SELECT ta.`torrent_id`, g.`slug` AS `group_slug`, v.`' . $column . '` AS `value`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` IN (' . implode(',', $torrents) . ')
               AND g.`slug` IN (' . implode(',', $groupes) . ')
             ORDER BY v.`position`',
            $params,
        );

        $noms = [];

        foreach ($rows as $row) {
            $noms[(int) $row['torrent_id']][(string) $row['group_slug']][] = (string) $row['value'];
        }

        return $noms;
    }

    /**
     * Fiche complète de chaque torrent : groupes dans l'ordre du formulaire,
     * avec les libellés choisis.
     *
     * @param list<int> $torrentIds
     * @return array<int, list<array{group: string, values: list<string>}>>
     */
    public function sheetsFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $params = [];
        $torrents = [];

        foreach (array_values($torrentIds) as $index => $id) {
            $params['t' . $index] = $id;
            $torrents[] = ':t' . $index;
        }

        $rows = $this->connection->select(
            'SELECT ta.`torrent_id`, g.`id` AS `group_id`, g.`name` AS `group_name`, v.`name`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` IN (' . implode(',', $torrents) . ')
             ORDER BY g.`position`, g.`id`, v.`position`, v.`id`',
            $params,
        );

        $fiches = [];

        foreach ($rows as $row) {
            $torrent = (int) $row['torrent_id'];
            $groupe = (int) $row['group_id'];
            $fiches[$torrent][$groupe]['group'] = (string) $row['group_name'];
            $fiches[$torrent][$groupe]['values'][] = (string) $row['name'];
        }

        return array_map(static fn (array $groupes): array => array_values($groupes), $fiches);
    }
}
