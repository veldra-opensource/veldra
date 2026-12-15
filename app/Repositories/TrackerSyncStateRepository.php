<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * État de synchronisation des torrents avec le tracker.
 *
 * Un torrent dont l'enregistrement n'a pas été confirmé porte la date du
 * premier échec ; elle est effacée dès que le tracker confirme. Seuls les
 * torrents en ligne ou en attente comptent : un torrent rejeté ou retiré n'a
 * plus à être connu du tracker.
 */
final class TrackerSyncStateRepository extends Repository
{
    protected string $table = 'torrents';

    /**
     * Note l'échec, en gardant la date du premier : c'est elle qui dit depuis
     * quand le torrent est inannonçable.
     */
    public function markUnsynced(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents`
             SET `tracker_unsynced_since` = COALESCE(`tracker_unsynced_since`, NOW())
             WHERE `id` = :id',
            ['id' => $torrentId],
        );
    }

    public function markSynced(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `tracker_unsynced_since` = NULL
             WHERE `id` = :id AND `tracker_unsynced_since` IS NOT NULL',
            ['id' => $torrentId],
        );
    }

    /**
     * Torrents à reprendre, dans un ordre aléatoire : quelques torrents que le
     * tracker refuserait toujours (empreinte invalide) ne doivent pas bloquer
     * indéfiniment la tête de la file. L'ensemble filtré reste petit.
     *
     * @return list<array{id: int, info_hash: string, is_freeleech: bool, is_public: bool}>
     */
    public function unsynced(int $limit): array
    {
        $rows = $this->connection->select(
            "SELECT `id`, `info_hash`, `is_freeleech`, `is_public`
             FROM `torrents`
             WHERE `tracker_unsynced_since` IS NOT NULL
               AND `status` IN ('active', 'pending')
             ORDER BY RAND()
             LIMIT " . max(1, $limit),
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'info_hash' => (string) $row['info_hash'],
            'is_freeleech' => (bool) $row['is_freeleech'],
            'is_public' => (bool) $row['is_public'],
        ], $rows);
    }

    public function countUnsynced(): int
    {
        return (int) $this->connection->scalar(
            "SELECT COUNT(*) FROM `torrents`
             WHERE `tracker_unsynced_since` IS NOT NULL
               AND `status` IN ('active', 'pending')",
        );
    }

    /**
     * Date du premier échec non résolu, ou null si le tracker a confirmé.
     */
    public function unsyncedSince(int $torrentId): ?string
    {
        $value = $this->connection->scalar(
            'SELECT `tracker_unsynced_since` FROM `torrents` WHERE `id` = :id',
            ['id' => $torrentId],
        );

        return $value === null || $value === false ? null : (string) $value;
    }

    /**
     * Publications en attente de validation : le tracker doit toutes les
     * connaître, leur auteur ne peut sinon pas annoncer pour prouver son seed.
     *
     * @return list<array{id: int, info_hash: string, is_freeleech: bool, is_public: bool}>
     */
    public function pendingForReconcile(int $limit): array
    {
        return $this->fetchForReconcile("`status` = 'pending'", [], 'ORDER BY `id`', $limit);
    }

    /**
     * Torrents en ligne après un identifiant, pour parcourir le catalogue par
     * lots d'une passe à l'autre.
     *
     * @return list<array{id: int, info_hash: string, is_freeleech: bool, is_public: bool}>
     */
    public function activeAfter(int $afterId, int $limit): array
    {
        return $this->fetchForReconcile("`status` = 'active' AND `id` > :after", ['after' => $afterId], 'ORDER BY `id`', $limit);
    }

    /**
     * @param array<string, mixed> $bindings
     * @return list<array{id: int, info_hash: string, is_freeleech: bool, is_public: bool}>
     */
    private function fetchForReconcile(string $where, array $bindings, string $order, int $limit): array
    {
        $rows = $this->connection->select(
            'SELECT `id`, `info_hash`, `is_freeleech`, `is_public` FROM `torrents`
             WHERE ' . $where . ' ' . $order . ' LIMIT ' . max(1, $limit),
            $bindings,
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'info_hash' => (string) $row['info_hash'],
            'is_freeleech' => (bool) $row['is_freeleech'],
            'is_public' => (bool) $row['is_public'],
        ], $rows);
    }
}
