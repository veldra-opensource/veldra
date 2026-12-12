<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string
    {
        return 'Dépôts en attente de seed pour les comptes autorisés à publier directement';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('ALTER TABLE torrents ADD publish_after_seed TINYINT(1) NOT NULL DEFAULT 0,
            ADD INDEX idx_publish_after_seed (publish_after_seed, status, id)');
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE torrents DROP INDEX idx_publish_after_seed, DROP COLUMN publish_after_seed');
    }
};
