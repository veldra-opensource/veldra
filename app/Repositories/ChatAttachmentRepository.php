<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Images attachées aux messages du chat global.
 */
final class ChatAttachmentRepository extends Repository
{
    protected string $table = 'chat_attachments';

    /**
     * @param array{filename: string, width: int, height: int} $image
     */
    public function add(int $messageId, array $image): void
    {
        $this->insert([
            'message_id' => $messageId,
            'filename' => $image['filename'],
            'width' => $image['width'],
            'height' => $image['height'],
        ]);
    }

    /**
     * Image de chaque message demandé, indexée par identifiant de message.
     *
     * @param array<int, int> $messageIds
     * @return array<int, array{filename: string, width: int, height: int}>
     */
    public function forMessages(array $messageIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $marqueurs = [];
        $params = [];

        foreach ($ids as $i => $id) {
            $marqueurs[] = ':id' . $i;
            $params['id' . $i] = $id;
        }

        $lignes = $this->connection->select(
            'SELECT `message_id`, `filename`, `width`, `height` FROM `chat_attachments`
             WHERE `message_id` IN (' . implode(', ', $marqueurs) . ')',
            $params,
        );

        $parMessage = [];

        foreach ($lignes as $l) {
            $parMessage[(int) $l['message_id']] = [
                'filename' => (string) $l['filename'],
                'width' => (int) $l['width'],
                'height' => (int) $l['height'],
            ];
        }

        return $parMessage;
    }

    public function hasFile(string $filename): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `chat_attachments` WHERE `filename` = :f',
            ['f' => $filename],
        ) > 0;
    }

    /**
     * Fichier de l'image d'un message (null s'il n'en a pas).
     */
    public function filenameOf(int $messageId): ?string
    {
        $nom = $this->connection->scalar(
            'SELECT `filename` FROM `chat_attachments` WHERE `message_id` = :m',
            ['m' => $messageId],
        );

        return $nom === null || $nom === false ? null : (string) $nom;
    }

    /**
     * Fichiers des images dont le message dépasse la rétention.
     *
     * @return array<int, string>
     */
    public function filenamesOlderThan(int $days): array
    {
        $lignes = $this->connection->select(
            'SELECT a.`filename` FROM `chat_attachments` a
             JOIN `chat_messages` m ON m.`id` = a.`message_id`
             WHERE m.`created_at` < DATE_SUB(NOW(), INTERVAL :days DAY)',
            ['days' => $days],
        );

        return array_map(static fn (array $l): string => (string) $l['filename'], $lignes);
    }
}
