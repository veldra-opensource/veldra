<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Réglages des paliers quotidiens des points de seed.
 *
 * Le gain de seed croît avec le nombre de torrents partagés. Ces réglages
 * amortissent la part gagnée au-delà d'un seuil par jour, sans déploiement.
 */
return new class implements Migration {
    private const SETTINGS = [
        ['bonus.daily_tiers_enabled', '1', 'boolean', 'Paliers quotidiens des points de seed activés'],
        ['bonus.daily_full_limit', '2000', 'integer', 'Points de seed par jour comptés au taux plein'],
        ['bonus.daily_half_limit', '5000', 'integer', 'Points de seed par jour au-delà desquels le taux tombe au dernier palier'],
        ['bonus.daily_half_percent', '50', 'integer', 'Part (en %) des points comptée entre les deux seuils quotidiens'],
        ['bonus.daily_over_percent', '10', 'integer', 'Part (en %) des points comptée au-delà du second seuil quotidien'],
    ];

    public function description(): string
    {
        return 'Réglages : paliers dégressifs quotidiens des points de seed';
    }

    public function up(Connection $connection): void
    {
        foreach (self::SETTINGS as [$key, $value, $type, $description]) {
            $connection->execute(
                'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
                 VALUES (:key, :value, :type, :group, :public, :description)
                 ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
                [
                    'key' => $key,
                    'value' => $value,
                    'type' => $type,
                    'group' => 'bonus',
                    'public' => 0,
                    'description' => $description,
                ],
            );
        }
    }

    public function down(Connection $connection): void
    {
        foreach (self::SETTINGS as [$key]) {
            $connection->execute('DELETE FROM `settings` WHERE `key` = :key', ['key' => $key]);
        }
    }
};
