<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Lien entre un torrent déposé et la demande de contenu à laquelle il répond.
 *
 * Le lien est posé à l'envoi ; la demande n'est remplie (et la prime versée)
 * que lorsque le torrent passe en ligne, jamais avant.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Demande de contenu visée par un torrent à l\'envoi';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             ADD COLUMN `request_id` INT UNSIGNED DEFAULT NULL,
             ADD KEY `idx_torrents_request` (`request_id`),
             ADD CONSTRAINT `fk_torrents_request`
                 FOREIGN KEY (`request_id`) REFERENCES `content_requests` (`id`) ON DELETE SET NULL',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP FOREIGN KEY `fk_torrents_request`');
        $connection->execute('ALTER TABLE `torrents` DROP KEY `idx_torrents_request`, DROP COLUMN `request_id`');
    }
};
