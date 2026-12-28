<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Réglage : prévenir aussi l'auteur quand son torrent n'a plus de seedeur.
 *
 * L'alerte « essaim éteint » ne visait que les membres qui avaient mis le
 * torrent en favori. L'auteur, qui détient le fichier, est le premier à pouvoir
 * relancer le partage : il est désormais prévenu, en une notification groupée.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Réglage : prévenir l\'auteur d\'un torrent sans seedeur';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, 0, :description)
             ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
            [
                'key' => 'swarm.alert_uploader',
                'value' => '1',
                'type' => 'boolean',
                'group' => 'swarm',
                'description' => 'Prévenir aussi l\'auteur d\'un torrent qui n\'a plus de seedeur',
            ],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DELETE FROM `settings` WHERE `key` = :key', ['key' => 'swarm.alert_uploader']);
    }
};
