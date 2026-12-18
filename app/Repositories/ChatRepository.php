<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Salons et messages du chat global des membres.
 */
final class ChatRepository extends Repository
{
    protected string $table = 'chat_messages';

    private const MESSAGE_COLUMNS = 'm.`id`, m.`user_id`, m.`content`, m.`created_at`, u.`username`,
        r.`is_staff`, r.`display_name` AS `role_name`';

    /** Le rôle principal de l'auteur distingue les messages du staff. */
    private const MESSAGE_JOINS = 'JOIN `users` u ON u.`id` = m.`user_id`
        LEFT JOIN `roles` r ON r.`id` = u.`primary_role_id`';

    /**
     * Identifiant du dernier message, tous salons confondus (0 si aucun).
     */
    public function latestId(): int
    {
        return (int) $this->connection->scalar('SELECT COALESCE(MAX(`id`), 0) FROM `chat_messages`');
    }

    /**
     * Messages d'autres membres postérieurs à un identifiant, tous salons
     * confondus : leur nombre et le plus récent.
     *
     * @return array{count: int, last: array<string, mixed>|null}
     */
    public function othersAfter(int $userId, int $afterId): array
    {
        $parametres = ['user' => $userId, 'after' => $afterId];

        return [
            'count' => (int) $this->connection->scalar(
                'SELECT COUNT(*) FROM `chat_messages` WHERE `id` > :after AND `user_id` <> :user',
                $parametres,
            ),
            'last' => $this->connection->selectOne(
                'SELECT m.`content`, u.`username`
                 FROM `chat_messages` m
                 JOIN `users` u ON u.`id` = m.`user_id`
                 WHERE m.`id` > :after AND m.`user_id` <> :user
                 ORDER BY m.`id` DESC
                 LIMIT 1',
                $parametres,
            ),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function channels(): array
    {
        return $this->connection->select(
            'SELECT `id`, `slug`, `name` FROM `chat_channels` ORDER BY `position`, `id`'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function channelBySlug(string $slug): ?array
    {
        return $this->connection->selectOne(
            'SELECT `id`, `slug`, `name` FROM `chat_channels` WHERE `slug` = :slug LIMIT 1',
            ['slug' => $slug],
        );
    }

    /**
     * Derniers messages d'un salon, du plus ancien au plus récent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latest(int $channelId, int $limit): array
    {
        $lignes = $this->connection->select(
            'SELECT ' . self::MESSAGE_COLUMNS . '
             FROM `chat_messages` m
             ' . self::MESSAGE_JOINS . '
             WHERE m.`channel_id` = :channel
             ORDER BY m.`id` DESC
             LIMIT ' . max(1, $limit),
            ['channel' => $channelId],
        );

        return array_reverse($lignes);
    }

    /**
     * Messages d'un salon postérieurs à un identifiant.
     *
     * @return array<int, array<string, mixed>>
     */
    public function after(int $channelId, int $afterId, int $limit): array
    {
        return $this->connection->select(
            'SELECT ' . self::MESSAGE_COLUMNS . '
             FROM `chat_messages` m
             ' . self::MESSAGE_JOINS . '
             WHERE m.`channel_id` = :channel AND m.`id` > :after
             ORDER BY m.`id` ASC
             LIMIT ' . max(1, $limit),
            ['channel' => $channelId, 'after' => $afterId],
        );
    }

    /**
     * Messages d'un salon antérieurs à un identifiant (remontée de l'historique),
     * du plus ancien au plus récent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function before(int $channelId, int $beforeId, int $limit): array
    {
        $lignes = $this->connection->select(
            'SELECT ' . self::MESSAGE_COLUMNS . '
             FROM `chat_messages` m
             ' . self::MESSAGE_JOINS . '
             WHERE m.`channel_id` = :channel AND m.`id` < :before
             ORDER BY m.`id` DESC
             LIMIT ' . max(1, $limit),
            ['channel' => $channelId, 'before' => $beforeId],
        );

        return array_reverse($lignes);
    }

    /**
     * Identifiants encore présents parmi ceux fournis : le client retire de
     * l'écran ceux qui ont été supprimés entre-temps.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    public function existing(int $channelId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $marqueurs = [];
        $params = ['channel' => $channelId];

        foreach ($ids as $i => $id) {
            $marqueurs[] = ':id' . $i;
            $params['id' . $i] = $id;
        }

        $lignes = $this->connection->select(
            'SELECT `id` FROM `chat_messages`
             WHERE `channel_id` = :channel AND `id` IN (' . implode(', ', $marqueurs) . ')',
            $params,
        );

        return array_map(static fn (array $l): int => (int) $l['id'], $lignes);
    }

    public function post(int $channelId, int $userId, string $content): int
    {
        return $this->insert([
            'channel_id' => $channelId,
            'user_id' => $userId,
            'content' => $content,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMessage(int $id): ?array
    {
        return $this->connection->selectOne(
            'SELECT m.`id`, m.`channel_id`, m.`user_id`, m.`content`, c.`name` AS `channel_name`
             FROM `chat_messages` m
             JOIN `chat_channels` c ON c.`id` = m.`channel_id`
             WHERE m.`id` = :id LIMIT 1',
            ['id' => $id],
        );
    }

    public function deleteMessage(int $id): void
    {
        $this->connection->execute('DELETE FROM `chat_messages` WHERE `id` = :id', ['id' => $id]);
    }

    /**
     * @return int Nombre de messages supprimés.
     */
    public function purgeOlderThan(int $days): int
    {
        return $this->connection->execute(
            'DELETE FROM `chat_messages` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL :days DAY)',
            ['days' => $days],
        );
    }
}
