<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date de la dernière demande de correction adressée à l'auteur.
 *
 * Une publication reste en attente pendant que son auteur corrige : sans
 * cette date, la file ne distingue pas celles qui attendent le staff de
 * celles qui attendent l'auteur. NULL tant qu'aucune correction n'a été demandée.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date de demande de correction sur les publications en attente';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents` ADD COLUMN `correction_requested_at` DATETIME NULL'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `correction_requested_at`');
    }
};
