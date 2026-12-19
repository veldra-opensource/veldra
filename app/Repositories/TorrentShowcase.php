<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

/**
 * Vitrines : dernières sorties, exclusivités, recommandations, flux RSS.
 *
 * Consommé par `TorrentRepository`, qui fournit les clauses partagées
 * (`searchClause()`, `listSelect()`, `listQuery()`…) et la connexion.
 */
trait TorrentShowcase
{
    private const SEEDED = ' AND (t.`seeders` + t.`public_seeders`) > 0';

    /**
     * Dernières mises en ligne, toutes catégories confondues.
     *
     * @param list<int> $favoriteIds
     * @param list<int> $hiddenCategoryIds Catégories à écarter, sous-catégories comprises.
     * @return array<int, array<string, mixed>>
     */
    public function latest(
        int $limit,
        array $favoriteIds = [],
        int $userId = 0,
        bool $hideAdult = false,
        bool $seededOnly = false,
        array $hiddenCategoryIds = [],
    ): array {
        [$exclusion, $params] = $this->categoryExclusion($hiddenCategoryIds);
        $where = "t.`status` = 'active'" . ($seededOnly ? self::SEEDED : '') . $exclusion;

        return $this->listQuery($where, $params, $limit, $favoriteIds, $userId, $hideAdult);
    }

    /**
     * Clause écartant des catégories, pour les vitrines de l'accueil.
     *
     * @param list<int> $ids Catégories déjà étendues à leurs sous-catégories.
     * @return array{0: string, 1: array<string, int>}
     */
    private function categoryExclusion(array $ids): array
    {
        if ($ids === []) {
            return ['', []];
        }

        $noms = [];
        $params = [];

        foreach (array_values($ids) as $i => $id) {
            $params['hcat' . $i] = (int) $id;
            $noms[] = ':hcat' . $i;
        }

        return [' AND t.`category_id` NOT IN (' . implode(',', $noms) . ')', $params];
    }
    /**
     * Exclusivités du site, de la plus récente à la plus ancienne.
     *
     * @param list<int> $favoriteIds
     * @return array<int, array<string, mixed>>
     */
    public function exclusives(
        int $limit,
        array $favoriteIds = [],
        int $userId = 0,
        bool $hideAdult = false,
        bool $seededOnly = false,
        array $hiddenCategoryIds = [],
    ): array {
        [$exclusion, $params] = $this->categoryExclusion($hiddenCategoryIds);

        return $this->listQuery(
            "t.`status` = 'active' AND t.`is_exclusive` = 1" . ($seededOnly ? self::SEEDED : '') . $exclusion,
            $params,
            $limit,
            $favoriteIds,
            $userId,
            $hideAdult,
        );
    }
    /**
     * Dernières publications actives d'un membre, pour son profil.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestByUploader(int $userId, int $limit): array
    {
        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`size_bytes`, t.`created_at`, t.`is_exclusive`,
                    c.`name` AS `category_name`,
                    tm.`name` AS `team_name`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             LEFT JOIN `teams` tm ON tm.`id` = t.`team_id`
             WHERE t.`uploader_id` = :user_id AND t.`status` = \'active\'
             ORDER BY t.`created_at` DESC, t.`id` DESC
             LIMIT ' . max(1, $limit),
            ['user_id' => $userId],
        );
    }
    /**
     * Suggestions pour un membre, tirées de ses goûts déclarés.
     *
     * Les catégories de ses favoris décident de ce qu'on lui propose ; ce qu'il
     * a déjà mis en favori en est écarté, puisque le lui reproposer n'apprend
     * rien. Sans favori, on retombe sur les dernières mises en ligne — mieux
     * vaut une suggestion générique qu'un panneau vide.
     *
     * @param list<int> $favoriteIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function recommendedFor(int $userId, array $favoriteIds, int $limit, bool $hideAdult = false): array
    {
        if ($favoriteIds === []) {
            return $this->latest($limit, [], $userId, $hideAdult);
        }

        // Deux jeux de placeholders pour la même liste : la préparation est
        // native, et PDO refuse qu'un nom serve deux fois dans une requête.
        $exclus = [];
        $sources = [];
        $params = [];

        foreach (array_values($favoriteIds) as $i => $id) {
            $params['exclu' . $i] = (int) $id;
            $params['source' . $i] = (int) $id;
            $exclus[] = ':exclu' . $i;
            $sources[] = ':source' . $i;
        }

        $condition = "t.`status` = 'active'
             AND t.`id` NOT IN (" . implode(',', $exclus) . ")
             AND t.`category_id` IN (
                 SELECT `category_id` FROM `torrents` WHERE `id` IN (" . implode(',', $sources) . ")
             )";

        $suggestions = $this->listQuery($condition, $params, $limit, $favoriteIds, $userId, $hideAdult);

        // Un membre dont les favoris couvrent déjà toute une catégorie ne doit
        // pas se retrouver devant un panneau vide.
        if ($suggestions === []) {
            return $this->latest($limit, $favoriteIds, $userId, $hideAdult);
        }

        return $suggestions;
    }
    /**
     * Dernières mises en ligne, pour le flux RSS.
     *
     * Filtres facultatifs : catégorie, recherche, exclusivités — de quoi
     * s'abonner à une tranche du catalogue plutôt qu'à tout.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forFeed(
        int $limit,
        int $userId,
        bool $hideAdult,
        string $categorySlug = '',
        string $search = '',
        bool $exclusiveOnly = false,
    ): array {
        $conditions = ["t.`status` = 'active'"];
        $params = [];

        if ($categorySlug !== '') {
            $conditions[] = 'c.`slug` = :slug';
            $params['slug'] = $categorySlug;
        }

        if ($search !== '') {
            [
                'where' => $searchWhere,
                'bindings' => $searchBindings,
            ] = $this->searchClause($search, 't.');
            $conditions[] = $searchWhere;
            $params += $searchBindings;
        }

        if ($exclusiveOnly) {
            $conditions[] = 't.`is_exclusive` = 1';
        }

        return $this->listQuery(
            implode(' AND ', $conditions),
            $params,
            max(1, $limit),
            [],
            $userId,
            $hideAdult,
        );
    }
    public function activeIds(): array
    {
        $rows = $this->connection->select(
            "SELECT `id` FROM `torrents` WHERE `status` = 'active' ORDER BY `id`",
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
