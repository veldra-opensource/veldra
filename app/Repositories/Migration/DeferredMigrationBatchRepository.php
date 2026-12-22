<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories\Migration;

use AtlasTorrent\Core\Database\Connection;
use RuntimeException;

final class DeferredMigrationBatchRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function canHelp(int $memberId, int $helperId): bool
    {
        return (int) $this->connection->scalar(
            'SELECT 1 FROM deferred_migration_helpers WHERE member_id = :member AND helper_id = :helper',
            ['member' => $memberId, 'helper' => $helperId],
        ) === 1;
    }

    public function grantHelp(int $memberId, int $helperId): void
    {
        $this->connection->execute(
            'INSERT INTO deferred_migration_helpers (member_id, helper_id) VALUES (:member, :helper)
             ON DUPLICATE KEY UPDATE helper_id = VALUES(helper_id)',
            ['member' => $memberId, 'helper' => $helperId],
        );
    }

    public function revokeHelp(int $memberId, int $helperId): void
    {
        $this->connection->execute(
            'DELETE FROM deferred_migration_helpers WHERE member_id = :member AND helper_id = :helper',
            ['member' => $memberId, 'helper' => $helperId],
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId): ?array
    {
        $state = $this->connection->scalar(
            'SELECT state FROM deferred_migration_batches WHERE user_id = :user_id',
            ['user_id' => $userId],
        );

        return is_string($state) ? json_decode($state, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** @param array<string, mixed> $state */
    public function save(int $userId, array $state): void
    {
        $this->connection->execute(
            'INSERT INTO deferred_migration_batches (user_id, state) VALUES (:user_id, :state)
             ON DUPLICATE KEY UPDATE state = VALUES(state)',
            ['user_id' => $userId, 'state' => json_encode($state, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Serialize work for a member without holding a site database transaction
     * across tracker calls and writes to the remote migration registry.
     */
    public function exclusively(int $userId, callable $work): mixed
    {
        $lock = 'veldra:deferred-migration:' . $userId;
        if ((int) $this->connection->scalar('SELECT GET_LOCK(:name, 10)', ['name' => $lock]) !== 1) {
            throw new RuntimeException('Une reprise est déjà en cours pour ce compte.');
        }

        try {
            return $work();
        } finally {
            $this->connection->scalar('SELECT RELEASE_LOCK(:name)', ['name' => $lock]);
        }
    }
}
