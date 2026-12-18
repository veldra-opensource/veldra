<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Retrait des pochettes de la liste : la colonne de la tâche d'affiches et le
 * réglage des membres n'ont plus d'usage.
 *
 * La migration qui avait créé la colonne a été retirée du dépôt ; elle est
 * déjà passée en production, d'où le « IF EXISTS ».
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Retrait des pochettes : colonne tmdb_poster_checked_at et réglage display.list_covers';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN IF EXISTS `tmdb_poster_checked_at`');
        $connection->execute("DELETE FROM `user_preferences` WHERE `key` = 'display.list_covers'");
    }

    public function down(Connection $connection): void
    {
    }
};
