<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string
    {
        return 'Délègue le suivi de migration par compte';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE deferred_migration_helpers (
                member_id INT UNSIGNED NOT NULL,
                helper_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (member_id, helper_id),
                FOREIGN KEY (member_id) REFERENCES users (id) ON DELETE CASCADE,
                FOREIGN KEY (helper_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE deferred_migration_helpers');
    }
};
