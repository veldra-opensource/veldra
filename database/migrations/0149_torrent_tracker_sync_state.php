<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Marque les torrents que le tracker n'a pas confirmés.
 *
 * L'enregistrement au tracker se faisait en un seul essai : un échec (tracker
 * redémarré, clé d'API refusée, délai dépassé) laissait le torrent inconnu du
 * tracker, sans trace ni reprise, et toutes ses annonces étaient refusées. La
 * date du premier échec permet à la tâche planifiée de reprendre ces torrents
 * et au staff de voir depuis quand ils attendent.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'État de synchronisation des torrents avec le tracker';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             ADD COLUMN `tracker_unsynced_since` DATETIME DEFAULT NULL,
             ADD KEY `idx_torrents_tracker_unsynced` (`tracker_unsynced_since`)',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             DROP KEY `idx_torrents_tracker_unsynced`,
             DROP COLUMN `tracker_unsynced_since`',
        );
    }
};
