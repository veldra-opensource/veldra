<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Attributs de classement : groupes, valeurs et rattachement aux torrents.
 *
 * Un groupe (« Résolution ») appartient à une catégorie et contient des valeurs
 * (« 1080p »). Un torrent porte autant de valeurs que nécessaire, prises dans
 * les groupes de sa catégorie et d'aucune autre.
 */
final class TorrentAttributeRepository extends Repository
{
    protected string $table = 'torrent_attribute_values';

    /**
     * Groupes et valeurs d'une catégorie, prêts pour un formulaire.
     *
     * @return array<int, array{
     *     id: int, slug: string, name: string, multiple: bool, required: bool,
     *     values: array<int, array{id: int, slug: string, name: string}>
     * }>
     */
    public function groupsForCategory(int $categoryId): array
    {
        $rows = $this->connection->select(
            'SELECT g.`id` AS `group_id`, g.`slug` AS `group_slug`, g.`name` AS `group_name`,
                    g.`is_multiple`, g.`is_required`,
                    v.`id` AS `value_id`, v.`slug` AS `value_slug`, v.`name` AS `value_name`
             FROM `torrent_attribute_groups` g
             JOIN `torrent_attribute_values` v ON v.`group_id` = g.`id`
             WHERE g.`category_id` = :category_id
             ORDER BY g.`position`, g.`id`, v.`position`, v.`id`',
            ['category_id' => $categoryId],
        );

        return $this->assemble($rows);
    }

    /**
     * Tous les groupes, indexés par catégorie.
     *
     * Le formulaire de publication les charge d'un coup : une requête par
     * catégorie à chaque changement de menu ferait attendre pour une donnée
     * qui tient entièrement en mémoire.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function groupsByCategory(): array
    {
        $rows = $this->connection->select(
            'SELECT g.`category_id`, g.`id` AS `group_id`, g.`slug` AS `group_slug`,
                    g.`name` AS `group_name`, g.`is_multiple`, g.`is_required`,
                    v.`id` AS `value_id`, v.`slug` AS `value_slug`, v.`name` AS `value_name`
             FROM `torrent_attribute_groups` g
             JOIN `torrent_attribute_values` v ON v.`group_id` = g.`id`
             ORDER BY g.`category_id`, g.`position`, g.`id`, v.`position`, v.`id`'
        );

        $parCategorie = [];

        foreach ($rows as $row) {
            $parCategorie[(int) $row['category_id']][] = $row;
        }

        return array_map(fn (array $lignes): array => $this->assemble($lignes), $parCategorie);
    }

    /**
     * Valeurs portées par un torrent, groupées pour l'affichage.
     *
     * @return array<int, array{group: string, values: array<int, array{slug: string, name: string}>}>
     */
    public function forTorrent(int $torrentId): array
    {
        $rows = $this->connection->select(
            'SELECT g.`slug` AS `group_slug`, g.`name` AS `group_name`,
                    v.`slug` AS `value_slug`, v.`name` AS `value_name`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` = :torrent_id
             ORDER BY g.`position`, g.`id`, v.`position`, v.`id`',
            ['torrent_id' => $torrentId],
        );

        $groupes = [];

        foreach ($rows as $row) {
            $cle = (string) $row['group_slug'];
            $groupes[$cle]['group'] = (string) $row['group_name'];
            $groupes[$cle]['slug'] = $cle;
            $groupes[$cle]['values'][] = [
                'slug' => (string) $row['value_slug'],
                'name' => (string) $row['value_name'],
            ];
        }

        return array_values($groupes);
    }

    /**
     * Identifiants des valeurs portées par un torrent.
     *
     * @return array<int, int>
     */
    public function idsForTorrent(int $torrentId): array
    {
        $rows = $this->connection->select(
            'SELECT `value_id` FROM `torrent_attributes` WHERE `torrent_id` = :id',
            ['id' => $torrentId],
        );

        return array_map(static fn (array $row): int => (int) $row['value_id'], $rows);
    }

    /**
     * Valeurs d'un torrent, sous forme de libellés courts pour une carte.
     *
     * @param array<int, int> $torrentIds
     * @return array<int, array<int, string>>
     */
    public function labelsFor(array $torrentIds): array
    {
        if ($torrentIds === []) {
            return [];
        }

        $in = implode(',', array_map('intval', $torrentIds));

        $rows = $this->connection->select(
            'SELECT ta.`torrent_id`, v.`name`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` IN (' . $in . ')
             ORDER BY g.`position`, v.`position`'
        );

        $parTorrent = [];

        foreach ($rows as $row) {
            $parTorrent[(int) $row['torrent_id']][] = (string) $row['name'];
        }

        return $parTorrent;
    }

    /**
     * Ne retient, parmi les identifiants proposés, que ceux qui appartiennent
     * réellement aux groupes de la catégorie visée.
     *
     * Filtrer par une requête plutôt que faire confiance au formulaire : c'est
     * le seul endroit qui garantisse qu'un torrent « Films » ne portera jamais
     * un attribut de « Musique ».
     *
     * @param array<int, int> $valueIds
     * @return array<int, array{id: int, group_id: int, group_slug: string, multiple: bool}>
     */
    public function resolveForCategory(int $categoryId, array $valueIds): array
    {
        if ($valueIds === []) {
            return [];
        }

        $in = implode(',', array_map('intval', $valueIds));

        $rows = $this->connection->select(
            'SELECT v.`id`, g.`id` AS `group_id`, g.`slug` AS `group_slug`, g.`is_multiple`
             FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE g.`category_id` = :category_id AND v.`id` IN (' . $in . ')',
            ['category_id' => $categoryId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'group_id' => (int) $row['group_id'],
            'group_slug' => (string) $row['group_slug'],
            'multiple' => (bool) $row['is_multiple'],
        ], $rows);
    }

    /**
     * Décrit un jeu de valeurs, groupé comme à l'affichage.
     *
     * Sert à la génération du NFO, qui a besoin des libellés au moment même de
     * la publication — avant que le torrent existe, donc avant que
     * `forTorrent()` puisse répondre.
     *
     * @param array<int, int> $valueIds
     * @return array<int, array{group: string, values: array<int, array{name: string}>}>
     */
    public function describe(array $valueIds): array
    {
        if ($valueIds === []) {
            return [];
        }

        $in = implode(',', array_map('intval', $valueIds));

        $rows = $this->connection->select(
            'SELECT g.`name` AS `group_name`, v.`name` AS `value_name`
             FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE v.`id` IN (' . $in . ')
             ORDER BY g.`position`, g.`id`, v.`position`, v.`id`'
        );

        $groupes = [];

        foreach ($rows as $row) {
            $cle = (string) $row['group_name'];
            $groupes[$cle]['group'] = $cle;
            $groupes[$cle]['values'][] = ['name' => (string) $row['value_name']];
        }

        return array_values($groupes);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function group(int $id): ?array
    {
        return $this->connection->selectOne(
            'SELECT * FROM `torrent_attribute_groups` WHERE `id` = :id LIMIT 1',
            ['id' => $id],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function value(int $id): ?array
    {
        return $this->connection->selectOne(
            'SELECT * FROM `torrent_attribute_values` WHERE `id` = :id LIMIT 1',
            ['id' => $id],
        );
    }

    public function insertGroup(array $attributes): int
    {
        return $this->connection->execute(
            'INSERT INTO `torrent_attribute_groups`
                (`category_id`, `slug`, `name`, `is_multiple`, `is_required`, `position`)
             VALUES (:category_id, :slug, :name, :is_multiple, :is_required, :position)',
            $attributes,
        );
    }

    public function updateGroup(int $id, array $attributes): void
    {
        $this->connection->execute(
            'UPDATE `torrent_attribute_groups`
             SET `slug` = :slug, `name` = :name, `is_multiple` = :is_multiple,
                 `is_required` = :is_required, `position` = :position
             WHERE `id` = :id',
            [...$attributes, 'id' => $id],
        );
    }

    public function deleteGroup(int $id): void
    {
        $this->connection->execute(
            'DELETE FROM `torrent_attribute_groups` WHERE `id` = :id',
            ['id' => $id],
        );
    }

    public function insertValue(array $attributes): int
    {
        return $this->connection->execute(
            'INSERT INTO `torrent_attribute_values` (`group_id`, `slug`, `name`, `position`)
             VALUES (:group_id, :slug, :name, :position)',
            $attributes,
        );
    }

    public function updateValue(int $id, array $attributes): void
    {
        $this->connection->execute(
            'UPDATE `torrent_attribute_values`
             SET `slug` = :slug, `name` = :name, `position` = :position
             WHERE `id` = :id',
            [...$attributes, 'id' => $id],
        );
    }

    public function deleteValue(int $id): void
    {
        $this->connection->execute(
            'DELETE FROM `torrent_attribute_values` WHERE `id` = :id',
            ['id' => $id],
        );
    }

    /**
     * Combien de valeurs un groupe compte-t-il ?
     */
    public function countGroupValues(int $groupId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrent_attribute_values` WHERE `group_id` = :group_id',
            ['group_id' => $groupId],
        );
    }

    /**
     * Combien de torrents portent une valeur de ce groupe ?
     */
    public function countGroupUses(int $groupId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*)
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             WHERE v.`group_id` = :group_id',
            ['group_id' => $groupId],
        );
    }

    /**
     * Combien de torrents portent cette valeur ?
     */
    public function countValueUses(int $valueId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrent_attributes` WHERE `value_id` = :value_id',
            ['value_id' => $valueId],
        );
    }

    /**
     * Le slug de groupe est-il pris dans cette catégorie ?
     */
    public function groupSlugExists(int $categoryId, string $slug, int $exceptId = 0): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrent_attribute_groups`
             WHERE `category_id` = :category_id AND `slug` = :slug AND `id` <> :except',
            ['category_id' => $categoryId, 'slug' => $slug, 'except' => $exceptId],
        ) > 0;
    }

    /**
     * Le slug de valeur est-il pris dans ce groupe ?
     */
    public function valueSlugExists(int $groupId, string $slug, int $exceptId = 0): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrent_attribute_values`
             WHERE `group_id` = :group_id AND `slug` = :slug AND `id` <> :except',
            ['group_id' => $groupId, 'slug' => $slug, 'except' => $exceptId],
        ) > 0;
    }

    /**
     * Groupes obligatoires d'une catégorie.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function requiredGroups(int $categoryId): array
    {
        return $this->connection->select(
            'SELECT `id`, `name` FROM `torrent_attribute_groups`
             WHERE `category_id` = :category_id AND `is_required` = 1
             ORDER BY `position`',
            ['category_id' => $categoryId],
        );
    }

    /**
     * Remplace, pour un torrent, la valeur qu'il porte dans un groupe par une
     * autre valeur du même groupe (ex. Source : « BluRay Remux » → « BluRay »).
     *
     * @return list<string>|null Anciennes valeurs, null si le torrent n'a rien
     *                           dans ce groupe ou si la nouvelle valeur n'existe pas.
     */
    public function replaceInGroup(int $torrentId, string $groupName, string $valueName): ?array
    {
        $actuelles = $this->connection->select(
            'SELECT v.`id`, v.`group_id`, v.`name`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` = :torrent_id AND g.`name` = :group_name',
            ['torrent_id' => $torrentId, 'group_name' => $groupName],
        );

        if ($actuelles === []) {
            return null;
        }

        $cible = $this->connection->scalar(
            'SELECT `id` FROM `torrent_attribute_values` WHERE `group_id` = :group_id AND `name` = :name LIMIT 1',
            ['group_id' => (int) $actuelles[0]['group_id'], 'name' => $valueName],
        );

        if ($cible === null || $cible === false) {
            return null;
        }

        foreach ($actuelles as $ligne) {
            $this->connection->execute(
                'DELETE FROM `torrent_attributes` WHERE `torrent_id` = :torrent_id AND `value_id` = :value_id',
                ['torrent_id' => $torrentId, 'value_id' => (int) $ligne['id']],
            );
        }
        $this->connection->execute(
            'INSERT IGNORE INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:torrent_id, :value_id)',
            ['torrent_id' => $torrentId, 'value_id' => (int) $cible],
        );

        return array_map(static fn (array $ligne): string => (string) $ligne['name'], $actuelles);
    }

    /**
     * Slugs des valeurs qu'un torrent porte dans un groupe, désigné par son slug.
     *
     * @return list<string>
     */
    public function slugsInGroup(int $torrentId, string $groupSlug): array
    {
        $rows = $this->connection->select(
            'SELECT v.`slug`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` = :torrent_id AND g.`slug` = :group_slug
             ORDER BY v.`slug`',
            ['torrent_id' => $torrentId, 'group_slug' => $groupSlug],
        );

        return array_map(static fn (array $row): string => (string) $row['slug'], $rows);
    }

    /** La catégorie du torrent propose-t-elle cette valeur (slug) dans ce groupe (slug) ? */
    public function valueExistsFor(int $torrentId, string $groupSlug, string $valueSlug): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*)
             FROM `torrents` t
             JOIN `torrent_attribute_groups` g ON g.`category_id` = t.`category_id`
             JOIN `torrent_attribute_values` v ON v.`group_id` = g.`id`
             WHERE t.`id` = :torrent_id AND g.`slug` = :group_slug AND v.`slug` = :value_slug',
            ['torrent_id' => $torrentId, 'group_slug' => $groupSlug, 'value_slug' => $valueSlug],
        ) > 0;
    }

    /**
     * Remplace ce qu'un torrent porte dans un groupe par une valeur du même groupe,
     * le tout désigné par des slugs (`replaceInGroup()` passe par les noms affichés).
     *
     * @return list<string>|null Anciens slugs, null si le torrent n'a rien dans ce
     *                           groupe ou si la valeur visée n'y existe pas.
     */
    public function replaceInGroupBySlug(int $torrentId, string $groupSlug, string $valueSlug): ?array
    {
        $current = $this->connection->select(
            'SELECT v.`id`, v.`group_id`, v.`slug`
             FROM `torrent_attributes` ta
             JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE ta.`torrent_id` = :torrent_id AND g.`slug` = :group_slug',
            ['torrent_id' => $torrentId, 'group_slug' => $groupSlug],
        );

        if ($current === []) {
            return null;
        }

        $target = $this->connection->scalar(
            'SELECT `id` FROM `torrent_attribute_values` WHERE `group_id` = :group_id AND `slug` = :slug LIMIT 1',
            ['group_id' => (int) $current[0]['group_id'], 'slug' => $valueSlug],
        );

        if ($target === null || $target === false) {
            return null;
        }

        foreach ($current as $row) {
            $this->connection->execute(
                'DELETE FROM `torrent_attributes` WHERE `torrent_id` = :torrent_id AND `value_id` = :value_id',
                ['torrent_id' => $torrentId, 'value_id' => (int) $row['id']],
            );
        }

        $this->connection->execute(
            'INSERT IGNORE INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:torrent_id, :value_id)',
            ['torrent_id' => $torrentId, 'value_id' => (int) $target],
        );

        return array_map(static fn (array $row): string => (string) $row['slug'], $current);
    }

    /**
     * @param array<int, int> $valueIds
     */
    public function attach(int $torrentId, array $valueIds): void
    {
        $this->connection->execute(
            'DELETE FROM `torrent_attributes` WHERE `torrent_id` = :torrent_id',
            ['torrent_id' => $torrentId],
        );

        foreach ($valueIds as $valueId) {
            $this->connection->execute(
                'INSERT IGNORE INTO `torrent_attributes` (`torrent_id`, `value_id`)
                 VALUES (:torrent_id, :value_id)',
                ['torrent_id' => $torrentId, 'value_id' => $valueId],
            );
        }
    }

    /**
     * Identifiants des valeurs désignées par des slugs « groupe:valeur ».
     *
     * Sert au filtrage du catalogue, où les attributs voyagent en clair dans
     * l'URL pour rester partageables.
     *
     * @param array<string, array<int, string>> $filters groupe => valeurs
     * @return array<int, array<int, int>> Un tableau d'identifiants par groupe.
     */
    public function idsForFilters(array $filters): array
    {
        $parGroupe = [];

        foreach ($filters as $groupSlug => $valueSlugs) {
            if ($valueSlugs === []) {
                continue;
            }

            $placeholders = [];
            $bindings = ['group' => $groupSlug];

            foreach (array_values($valueSlugs) as $index => $slug) {
                $placeholders[] = ':v' . $index;
                $bindings['v' . $index] = $slug;
            }

            $rows = $this->connection->select(
                'SELECT v.`id`
                 FROM `torrent_attribute_values` v
                 JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
                 WHERE g.`slug` = :group AND v.`slug` IN (' . implode(',', $placeholders) . ')',
                $bindings,
            );

            if ($rows !== []) {
                $parGroupe[] = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            }
        }

        return $parGroupe;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function assemble(array $rows): array
    {
        $groupes = [];

        foreach ($rows as $row) {
            $id = (int) $row['group_id'];

            $groupes[$id] ??= [
                'id' => $id,
                'slug' => (string) $row['group_slug'],
                'name' => (string) $row['group_name'],
                'multiple' => (bool) $row['is_multiple'],
                'required' => (bool) $row['is_required'],
                'values' => [],
            ];

            $groupes[$id]['values'][] = [
                'id' => (int) $row['value_id'],
                'slug' => (string) $row['value_slug'],
                'name' => (string) $row['value_name'],
            ];
        }

        return array_values($groupes);
    }
}
