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
}
