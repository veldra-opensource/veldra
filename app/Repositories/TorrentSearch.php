<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Support\TitleWords;

/**
 * Lecture et recherche du catalogue : fiche, titres, recherche globale, résumés et NFO.
 *
 * Consommé par `TorrentRepository`, qui fournit les clauses partagées
 * (`searchClause()`, `listSelect()`, `listQuery()`…) et la connexion.
 */
trait TorrentSearch
{
    /**
     * Torrent actif complet, avec sa catégorie, son uploader et sa team.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveById(int $id, bool $hideAdult = false): ?array
    {
        return $this->findWithStatus($id, 'active', $hideAdult);
    }

    /**
     * Torrent en attente de validation, pour la fiche de modération.
     *
     * @return array<string, mixed>|null
     */
    public function findPendingById(int $id): ?array
    {
        return $this->findWithStatus($id, 'pending', false);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findWithStatus(int $id, string $status, bool $hideAdult): ?array
    {
        $where = 't.`id` = :id AND t.`status` = :status';

        if ($hideAdult) {
            $where .= ' AND ' . implode(' ', $this->adultClause(true));
        }

        return $this->connection->selectOne(
            'SELECT t.*, c.`name` AS `category_name`, c.`slug` AS `category_slug`,
                    cp.`name` AS `category_parent_name`, cp.`slug` AS `category_parent_slug`,
                    u.`username` AS `uploader_name`,
                    tm.`name` AS `team_name`, tm.`slug` AS `team_slug`, tm.`color` AS `team_color`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             LEFT JOIN `torrent_categories` cp ON cp.`id` = c.`parent_id`
             JOIN `users` u ON u.`id` = t.`uploader_id`
             LEFT JOIN `teams` tm ON tm.`id` = t.`team_id`
             WHERE ' . $where . '
             LIMIT 1',
            ['id' => $id, 'status' => $status],
        );
    }
    /**
     * Recherche par titre exacte, pour résoudre un nom saisi à la main (le
     * diagnostic d'essaim fonctionne ainsi sans JavaScript).
     */
    public function findActiveByExactTitle(string $title): ?array
    {
        return $this->connection->selectOne(
            'SELECT `id` FROM `torrents`
             WHERE `title` = :t AND `status` = \'active\'
             ORDER BY `id` ASC
             LIMIT 1',
            ['t' => $title],
        );
    }
    /**
     * Suggestions de titre pour l'autocomplétion du staff.
     *
     * @return list<array{id: int, title: string}>
     */
    public function searchActiveByTitle(string $pattern, int $limit): array
    {
        [$mots, $bindings] = TitleWords::conditions('t.`title`', $pattern);

        if ($mots === []) {
            return [];
        }

        return $this->connection->select(
            'SELECT t.`id`, t.`title`
             FROM `torrents` t
             WHERE ' . implode(' AND ', $mots) . ' AND t.`status` = \'active\'
             ORDER BY t.`created_at` DESC
             LIMIT ' . max(1, $limit),
            $bindings,
        );
    }
    /**
     * Titres proposés à la frappe, dans la barre de recherche.
     *
     * Le `LIKE` est préféré au moteur plein texte : à deux ou trois lettres,
     * un mot n'est pas encore un mot, et FULLTEXT ne retrouverait rien. Chaque
     * mot est cherché à part (TitleWords) : « c'est la famille » doit retrouver
     * « C.Est.La.Famille ». La liste est courte
     * et bornée, et le masquage adulte du demandeur vaut ici comme partout
     * ailleurs.
     *
     * @return list<array{id: int, title: string, category_name: string}>
     */
    public function suggestTitles(string $pattern, int $limit, bool $hideAdult = false): array
    {
        [$mots, $bindings] = TitleWords::conditions('t.`title`', $pattern);

        if ($mots === []) {
            return [];
        }

        $where = ["t.`status` = 'active'", ...$mots];

        if ($hideAdult) {
            $where = [...$where, ...$this->adultClause(true)];
        }

        return $this->connection->select(
            'SELECT t.`id`, t.`title`, c.`name` AS `category_name`
             FROM `torrents` t
             INNER JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY t.`created_at` DESC
             LIMIT ' . max(1, $limit),
            $bindings,
        );
    }

    /**
     * Recherche du catalogue pour la recherche globale.
     *
     * Bornée à une poignée de résultats : la recherche globale sert à
     * retrouver, la page torrents sert à tout voir. Même moteur que le
     * catalogue (FULLTEXT, repli LIKE), tri par pertinence puis date.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchGlobal(string $query, int $limit, bool $hideAdult = false): array
    {
        [
            'where' => $searchWhere,
            'bindings' => $searchBindings,
            'order' => $searchOrder,
            'orderBindings' => $searchOrderBindings,
        ] = $this->searchClause($query, 't.');

        $where = ["t.`status` = 'active'", $searchWhere];

        if ($hideAdult) {
            $where = [...$where, ...$this->adultClause(true)];
        }

        return $this->connection->select(
            $this->listSelect('1')
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . ($searchOrder === '' ? '' : $searchOrder . ', ')
            . 'COALESCE(t.`published_at`, t.`created_at`) DESC, t.`id` DESC'
            . ' LIMIT ' . max(1, $limit),
            $searchBindings + $searchOrderBindings,
        );
    }
    /**
     * Fiches légères (titre, catégorie) pour une liste d'identifiants.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, title: string, category_name: string, category_slug: string}>
     */
    public function summariesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id): bool => is_int($id) && $id > 0)));

        if ($ids === []) {
            return [];
        }

        $params = [];
        $placeholders = [];

        foreach ($ids as $i => $id) {
            $params[':id' . $i] = $id;
            $placeholders[] = ':id' . $i;
        }

        $rows = $this->connection->select(
            'SELECT t.`id`, t.`title`, c.`name` AS `category_name`, c.`slug` AS `category_slug`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE t.`id` IN (' . implode(',', $placeholders) . ')',
            $params,
        );

        $summaries = [];

        foreach ($rows as $row) {
            $summaries[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'category_name' => (string) $row['category_name'],
                'category_slug' => (string) $row['category_slug'],
            ];
        }

        return $summaries;
    }
    /**
     * Fiche technique d'un torrent actif, pour la consultation au survol.
     *
     * @return array{nfo: string, nfo_source: string|null}|null
     */
    public function nfoOf(int $torrentId, bool $hideAdult = false, string $status = 'active'): ?array
    {
        $where = '`id` = :id AND `status` = :status AND `nfo` IS NOT NULL';

        if ($hideAdult) {
            $where .= ' AND ' . implode(' ', $this->adultClause(true, '`torrents`'));
        }

        $row = $this->connection->selectOne(
            'SELECT `nfo`, `nfo_source` FROM `torrents` WHERE ' . $where,
            ['id' => $torrentId, 'status' => $status],
        );

        return $row === null ? null : [
            'nfo' => (string) $row['nfo'],
            'nfo_source' => $row['nfo_source'] === null ? null : (string) $row['nfo_source'],
        ];
    }
}
