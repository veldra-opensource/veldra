<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date de reprise d'un torrent venu de l'ancien site.
 *
 * La reprise rend au torrent sa date d'origine dans `created_at` ; le délai de
 * seed avant refus automatique doit pourtant partir du jour de la reprise.
 * NULL pour tout torrent publié normalement : `created_at` fait alors foi.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date de reprise pour le délai de seed des torrents migrés';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents` ADD COLUMN `migration_seed_started_at` DATETIME NULL'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `migration_seed_started_at`');
    }
};
