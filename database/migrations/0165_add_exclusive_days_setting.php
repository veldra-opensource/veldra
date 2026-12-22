<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Durée d'une exclusivité, en jours.
 *
 * Passé ce délai depuis la mise en ligne, le torrent perd son marquage
 * « exclusif » (tâche `exclusive-expiry`). 0 désactive l'échéance.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Réglage : durée d\'une exclusivité en jours (21 par défaut, 0 = illimitée)';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, :public, :description)
             ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
            [
                'key' => 'torrent.exclusive_days',
                'value' => '21',
                'type' => 'integer',
                'group' => 'torrent',
                'public' => 0,
                'description' => 'Durée d\'une exclusivité en jours, depuis la mise en ligne (0 = illimitée)',
            ],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.exclusive_days'");
    }
};
