<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Catégories de torrents.
 *
 * Hiérarchie multi-niveaux : une catégorie de niveau 0 porte `parent_id`
 * NULL, les suivantes pointent vers leur parent (Films › Qualité › 4K,
 * Jeux vidéo › Console › PS1…). Le slug sert de filtre d'URL stable et de
 * clé pour le seed. Un torrent appartient toujours à une seule catégorie
 * (feuille ou parent).
 */
final class TorrentCategoryRepository extends Repository
{
    protected string $table = 'torrent_categories';

    /**
     * Catégories actives en arbre récursif, avec le nombre de torrents
     * publiés de chacune. Le compteur d'un parent inclut récursivement les
     * torrents de tous ses descendants.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listWithCounts(bool $hideAdult = false): array
    {
        $rows = $this->connection->select(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`position`, c.`parent_id`, c.`upload_permission`, c.`is_adult`,
                    COUNT(t.`id`) AS `torrent_count`
             FROM `torrent_categories` c
             LEFT JOIN `torrents` t
                ON t.`category_id` = c.`id` AND t.`status` = \'active\'
             WHERE c.`is_active` = 1' . ($hideAdult ? ' AND c.`is_adult` = 0' : '')
             . ' GROUP BY c.`id`, c.`name`, c.`slug`, c.`position`, c.`parent_id`, c.`upload_permission`, c.`is_adult`
             ORDER BY c.`position`, c.`name`'
        );

        return $this->buildTree($rows);
    }

    /**
     * Catégories de premier niveau, pour le sélecteur de l'accueil.
     *
     * Sans comptage : l'accueil n'a besoin que des noms, et le comptage
     * parcourrait tous les torrents à chaque affichage.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function topLevel(bool $hideAdult = false): array
    {
        $rows = $this->connection->select(
            'SELECT `id`, `name` FROM `torrent_categories`
             WHERE `is_active` = 1 AND `parent_id` IS NULL' . ($hideAdult ? ' AND `is_adult` = 0' : '')
             . ' ORDER BY `position`, `name`'
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $rows,
        );
    }

    /**
     * Ces catégories et toutes leurs sous-catégories.
     *
     * Un torrent est rangé dans une feuille : masquer « Livres » doit écarter
     * aussi ce qui est classé dans ses sous-catégories.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function withDescendants(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $parents = [];

        foreach ($this->connection->select('SELECT `id`, `parent_id` FROM `torrent_categories`') as $row) {
            if ($row['parent_id'] !== null) {
                $parents[(int) $row['parent_id']][] = (int) $row['id'];
            }
        }

        $tous = $ids;
        $aVoir = $ids;

        while ($aVoir !== []) {
            $courant = array_pop($aVoir);

            foreach ($parents[$courant] ?? [] as $enfant) {
                if (!in_array($enfant, $tous, true)) {
                    $tous[] = $enfant;
                    $aVoir[] = $enfant;
                }
            }
        }

        return $tous;
    }

    /**
     * Catégories dans lesquelles ce membre a le droit de publier.
     *
     * Une catégorie réservée n'est pas grisée mais absente : proposer un choix
     * pour le refuser ensuite ne renseigne personne. La consultation, elle,
     * n'est pas concernée — `listWithCounts()` montre tout.
     *
     * @param callable(string): bool $can
     * @return array<int, array<string, mixed>>
     */
    public function listUploadable(callable $can): array
    {
        return $this->filterUploadable($this->listWithCounts(), $can);
    }

    /**
     * Permission exigée pour publier dans cette catégorie, s'il y en a une.
     */
    public function uploadPermissionOf(int $categoryId): ?string
    {
        $row = $this->findActiveById($categoryId);
        $permission = $row['upload_permission'] ?? null;

        return $permission !== null && $permission !== '' ? (string) $permission : null;
    }

    /**
     * Élague récursivement les branches interdites à la publication.
     *
     * Une catégorie réservée emporte ses descendants : ses sous-catégories
     * n'existent que sous elle.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param callable(string): bool $can
     * @return array<int, array<string, mixed>>
     */
    private function filterUploadable(array $nodes, callable $can): array
    {
        $autorisees = [];

        foreach ($nodes as $node) {
            $permission = $node['upload_permission'] ?? null;

            if ($permission !== null && $permission !== '' && !$can((string) $permission)) {
                continue;
            }

            $node['children'] = $this->filterUploadable($node['children'] ?? [], $can);
            $autorisees[] = $node;
        }

        return $autorisees;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveBySlug(string $slug): ?array
    {
        return $this->findBy(['slug' => $slug, 'is_active' => 1]);
    }

    /**
     * Chemin d'une catégorie vers la racine, de la racine vers la feuille.
     * Sert à ouvrir automatiquement les branches de l'arbre dans la vue.
     *
     * @return list<string> Slugs, racine en premier.
     */
    public function ancestorsOf(string $slug): array
    {
        $chain = [];

        while (true) {
            $row = $this->findBy(['slug' => $slug, 'is_active' => 1]);

            if ($row === null) {
                break;
            }

            $chain[] = (string) $row['slug'];

            if ($row['parent_id'] === null) {
                break;
            }

            $parent = $this->findActiveById((int) $row['parent_id']);

            if ($parent === null) {
                break;
            }

            $slug = (string) $parent['slug'];
        }

        return array_reverse($chain);
    }

    /**
     * Lignée complète d'une catégorie, de la racine vers la feuille.
     * Sert au fil d'Ariane de la page torrent.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function chainOf(int $categoryId): array
    {
        $chain = [];

        while (true) {
            $row = $this->findActiveById($categoryId);

            if ($row === null) {
                break;
            }

            $chain[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
            ];

            if ($row['parent_id'] === null) {
                break;
            }

            $categoryId = (int) $row['parent_id'];
        }

        return array_reverse($chain);
    }

    /**
     * Toutes les catégories, à plat, pour l'administration.
     *
     * L'arbre public sert la navigation ; l'écran de gestion voit la réalité
     * brute : une ligne par catégorie, avec ce qu'elle contient (torrents,
     * groupes d'attributs) pour savoir ce qu'une suppression emporterait.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFlatForAdmin(): array
    {
        return $this->connection->select(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`position`, c.`parent_id`, c.`is_active`,
                    c.`upload_permission`, c.`is_adult`, c.`created_at`,
                    COUNT(DISTINCT t.`id`) AS `torrent_count`,
                    (SELECT COUNT(*) FROM `torrent_attribute_groups` g
                      WHERE g.`category_id` = c.`id`) AS `group_count`
             FROM `torrent_categories` c
             LEFT JOIN `torrents` t ON t.`category_id` = c.`id`
             GROUP BY c.`id`, c.`name`, c.`slug`, c.`position`, c.`parent_id`, c.`is_active`,
                      c.`upload_permission`, c.`is_adult`, c.`created_at`
             ORDER BY c.`position`, c.`name`'
        );
    }

    /**
     * Le slug existe-t-il déjà chez une autre catégorie ?
     */
    public function slugExists(string $slug, int $exceptId = 0): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrent_categories` WHERE `slug` = :slug AND `id` <> :except',
            ['slug' => $slug, 'except' => $exceptId],
        ) > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findWithCounts(int $id): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT c.`id`, c.`name`, c.`slug`, c.`position`, c.`parent_id`, c.`is_active`,
                    c.`upload_permission`, c.`is_adult`, c.`created_at`,
                    (SELECT COUNT(*) FROM `torrents` t WHERE t.`category_id` = c.`id`) AS `torrent_count`,
                    (SELECT COUNT(*) FROM `torrent_attribute_groups` g
                      WHERE g.`category_id` = c.`id`) AS `group_count`
             FROM `torrent_categories` c
             WHERE c.`id` = :id
             LIMIT 1',
            ['id' => $id],
        );

        return $row === null ? null : $row;
    }

    /**
     * Catégories pouvant servir de parent (les autres, racines uniquement —
     * l'application ne gère qu'un niveau de profondeur).
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function parentsFor(int $exceptId = 0): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ],
            $this->connection->select(
                'SELECT `id`, `name` FROM `torrent_categories`
                 WHERE `id` <> :except AND `parent_id` IS NULL
                 ORDER BY `position`, `name`',
                ['except' => $exceptId],
            ),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveById(int $id): ?array
    {
        return $this->findBy(['id' => $id, 'is_active' => 1]);
    }

    /**
     * Construit l'arbre récursif parents → enfants (profondeur illimitée)
     * et reporte les compteurs des descendants sur leurs ancêtres.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function buildTree(array $rows): array
    {
        $byId = [];
        $childrenByParent = [];

        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;

            if ($row['parent_id'] !== null) {
                $childrenByParent[(int) $row['parent_id']][] = (int) $row['id'];
            }
        }

        $tree = [];

        foreach ($byId as $id => $category) {
            if ($category['parent_id'] !== null) {
                continue;
            }

            $category['torrent_count'] = (int) $category['torrent_count'];
            $category['children'] = $this->buildChildren($id, $byId, $childrenByParent);
            $category['torrent_count'] += $this->sumCounts($category['children']);

            $tree[] = $category;
        }

        return $tree;
    }

    /**
     * Construit les enfants directs d'un nœud, récursivement.
     *
     * @param array<int, array<string, mixed>> $byId
     * @param array<int, list<int>> $childrenByParent
     * @return array<int, array<string, mixed>>
     */
    private function buildChildren(int $parentId, array $byId, array $childrenByParent): array
    {
        $children = [];

        foreach ($childrenByParent[$parentId] ?? [] as $childId) {
            $child = $byId[$childId];
            $child['torrent_count'] = (int) $child['torrent_count'];
            $child['children'] = $this->buildChildren($childId, $byId, $childrenByParent);
            $child['torrent_count'] += $this->sumCounts($child['children']);

            $children[] = $child;
        }

        return $children;
    }

    /**
     * Somme récursive des compteurs d'un sous-arbre.
     *
     * @param array<int, array<string, mixed>> $nodes
     */
    private function sumCounts(array $nodes): int
    {
        $total = 0;

        foreach ($nodes as $node) {
            $total += (int) $node['torrent_count'];
        }

        return $total;
    }
}
