<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Votes « moi aussi » des demandes de contenu.
 *
 * Un membre ne vote qu'une fois par demande (clé primaire). Le compteur
 * `vote_count` de la demande est recalculé dans la même transaction.
 */
final class ContentRequestVoteRepository extends Repository
{
    protected string $table = 'content_request_votes';

    public function has(int $requestId, int $userId): bool
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `content_request_votes` WHERE `request_id` = :r AND `user_id` = :u',
            ['r' => $requestId, 'u' => $userId],
        ) > 0;
    }

    public function add(int $requestId, int $userId): bool
    {
        return $this->connection->execute(
            'INSERT IGNORE INTO `content_request_votes` (`request_id`, `user_id`) VALUES (:r, :u)',
            ['r' => $requestId, 'u' => $userId],
        ) > 0;
    }

    public function remove(int $requestId, int $userId): bool
    {
        return $this->connection->execute(
            'DELETE FROM `content_request_votes` WHERE `request_id` = :r AND `user_id` = :u',
            ['r' => $requestId, 'u' => $userId],
        ) > 0;
    }

    /** Recalcule le compteur de la demande et le renvoie. */
    public function refreshCount(int $requestId): int
    {
        $this->connection->execute(
            'UPDATE `content_requests` r
             SET r.`vote_count` = (SELECT COUNT(*) FROM `content_request_votes` WHERE `request_id` = :r1)
             WHERE r.`id` = :r2',
            ['r1' => $requestId, 'r2' => $requestId],
        );

        return (int) $this->connection->scalar(
            'SELECT `vote_count` FROM `content_requests` WHERE `id` = :id',
            ['id' => $requestId],
        );
    }
}
