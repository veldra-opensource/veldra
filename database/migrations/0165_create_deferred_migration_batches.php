<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string
    {
        return 'Enregistre les lots de reprise différée par compte';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE deferred_migration_batches (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                state LONGTEXT NOT NULL,
                FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE deferred_migration_batches');
    }
};
