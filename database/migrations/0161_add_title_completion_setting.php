<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Interrupteur de la complétion automatique des titres.
 *
 * La tâche de normalisation peut ajouter au titre la langue et la source que la
 * fiche connaît déjà. Cet interrupteur l'arrête sans déploiement, sans toucher
 * au simple rangement des titres (`torrent.title_normalization`).
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Interrupteur : compléter les titres avec la langue et la source de la fiche';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, :public, :description)
             ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)',
            [
                'key' => 'torrent.title_completion',
                'value' => '1',
                'type' => 'boolean',
                'group' => 'torrent',
                'public' => 0,
                'description' => 'Compléter automatiquement les titres avec la langue et la source de la fiche',
            ],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.title_completion'");
    }
};
