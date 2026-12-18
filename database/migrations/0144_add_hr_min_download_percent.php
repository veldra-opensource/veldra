<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Seuil de téléchargement réel en deçà duquel un Hit & Run est annulé.
 *
 * Réglable dans l'administration ; 0 désactive le seuil.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Hit & Run : part minimale téléchargée pour que l\'obligation soit due';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, :public, :description)
             ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
            [
                'key' => 'torrent.hr_min_download_percent',
                'value' => '5',
                'type' => 'integer',
                'group' => 'torrent',
                'public' => 0,
                'description' => 'Hit & Run : part du torrent (en %) réellement téléchargée, selon le tracker, pour que l’obligation de seed soit due à l’échéance (0 = désactivé)',
            ],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.hr_min_download_percent'");
    }
};
