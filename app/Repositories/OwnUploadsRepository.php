<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Connection;

/**
 * « Mes envois » : les torrents d'un membre, tous états, avec recherche et
 * filtre « sans seedeur ».
 *
 * Réservé à l'auteur : la liste montre aussi ce qui est en attente ou refusé,
 * que les autres ne voient pas.
 */
final class OwnUploadsRepository
{
    /** Au-delà, une recherche n'est plus une recherche de titre. */
    private const MAX_WORDS = 8;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function count(int $userId, string $search = '', bool $withoutSeeders = false): int
    {
        [$where, $bindings] = $this->filter($userId, $search, $withoutSeeders);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `torrents` t WHERE ' . $where,
            $bindings,
        );
    }

    /**
     * Du plus récent au plus ancien.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(int $userId, int $limit, int $offset, string $search = '', bool $withoutSeeders = false): array
    {
        [$where, $bindings] = $this->filter($userId, $search, $withoutSeeders);

        return $this->connection->select(
            'SELECT t.`id`, t.`title`, t.`status`, t.`size_bytes`, t.`created_at`,
                    (t.`seeders` + t.`public_seeders`) AS `seeders`,
                    c.`name` AS `category_name`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE ' . $where . '
             ORDER BY t.`created_at` DESC, t.`id` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );
    }

    /**
     * Les mots de la recherche doivent tous figurer dans le titre, séparateurs
     * ignorés : « c'est la famille » retrouve « C.Est.La.Famille.S08E01 ». Un
     * LIKE par mot plutôt que la phrase entière, que les points des noms de
     * release empêcheraient de retrouver.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function filter(int $userId, string $search, bool $withoutSeeders): array
    {
        $where = ['t.`uploader_id` = :user_id'];
        $bindings = ['user_id' => $userId];

        foreach ($this->words($search) as $i => $word) {
            $where[] = 't.`title` LIKE :word' . $i;
            $bindings['word' . $i] = '%' . addcslashes($word, '\\%_') . '%';
        }

        if ($withoutSeeders) {
            $where[] = "t.`status` = 'active' AND (t.`seeders` + t.`public_seeders`) = 0";
        }

        return [implode(' AND ', $where), $bindings];
    }

    /**
     * Les lettres isolées (le « c » de « c'est ») sont écartées : elles sont
     * dans presque tous les titres et ne départagent rien. Une recherche qui
     * n'en contient que garde les siennes.
     *
     * @return list<string>
     */
    private function words(string $search): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $longs = array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 2));

        return array_slice($longs !== [] ? $longs : array_values($words), 0, self::MAX_WORDS);
    }
}
