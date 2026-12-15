<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Commentaires des demandes de contenu (à plat, sans réponses imbriquées).
 */
final class ContentRequestCommentRepository extends Repository
{
    protected string $table = 'content_request_comments';

    public function add(int $requestId, int $userId, string $content): int
    {
        $this->connection->execute(
            'INSERT INTO `content_request_comments` (`request_id`, `user_id`, `content`)
             VALUES (:r, :u, :c)',
            ['r' => $requestId, 'u' => $userId, 'c' => $content],
        );

        return $this->connection->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>> Du plus ancien au plus récent.
     */
    public function forRequest(int $requestId): array
    {
        return $this->connection->select(
            'SELECT c.`id`, c.`user_id`, c.`content`, c.`created_at`, u.`username`
             FROM `content_request_comments` c
             JOIN `users` u ON u.`id` = c.`user_id`
             WHERE c.`request_id` = :r
             ORDER BY c.`created_at`, c.`id`
             LIMIT 200',
            ['r' => $requestId],
        );
    }

    /**
     * Supprime un commentaire de la demande ; `$userId` limite à son auteur
     * (null pour la modération).
     */
    public function deleteFor(int $commentId, int $requestId, ?int $userId): bool
    {
        $sql = 'DELETE FROM `content_request_comments` WHERE `id` = :id AND `request_id` = :r';
        $bindings = ['id' => $commentId, 'r' => $requestId];

        if ($userId !== null) {
            $sql .= ' AND `user_id` = :u';
            $bindings['u'] = $userId;
        }

        return $this->connection->execute($sql, $bindings) > 0;
    }
}
