<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Lecture des valeurs de fiche qui servent à compléter un titre (langue audio,
 * source). Lecture seule : le classement des torrents reste l'affaire de
 * TorrentAttributeRepository.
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
            'SELECT ta.`torrent_id`, g.`slug` AS `group_slug`, v.`name`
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
            $noms[(int) $row['torrent_id']][(string) $row['group_slug']][] = (string) $row['name'];
        }

        return $noms;
    }
}
