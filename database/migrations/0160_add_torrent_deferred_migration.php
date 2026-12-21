<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Reprise différée : une fiche que le membre complète quand il le souhaite
 * n'est pas soumise au refus automatique faute de seed (son délai ne court
 * pas tant que le membre n'a pas fini la reprise).
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Exemption du délai de seed pour les reprises différées';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents` ADD COLUMN `deferred_migration` TINYINT(1) NOT NULL DEFAULT 0'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `deferred_migration`');
    }
};
