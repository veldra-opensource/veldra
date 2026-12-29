<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Réglage : plafond du freeleech automatique de sauvetage.
 *
 * Avec deux seedeurs comme seuil, presque tout le catalogue d'un tracker jeune
 * passait en freeleech d'un coup. Seuls les torrents les plus en danger, dans la
 * limite de ce pourcentage du catalogue, gardent désormais la prime.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Réglage : plafond du freeleech automatique de sauvetage';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, 1, :description)
             ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
            [
                'key' => 'swarm.rescue_max_percent',
                'value' => '5',
                'type' => 'integer',
                'group' => 'swarm',
                'description' => 'Part maximale du catalogue en freeleech automatique de sauvetage, en pourcentage (0 = sans plafond)',
            ],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DELETE FROM `settings` WHERE `key` = :key', ['key' => 'swarm.rescue_max_percent']);
    }
};
