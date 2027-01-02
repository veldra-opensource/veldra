<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date du dernier essai de pose d'une pochette sur un torrent de musique.
 *
 * Sans elle, un album introuvable chez iTunes serait redemandé à chaque passe
 * de la tâche, au détriment de ceux qui suivent. Même rôle que
 * `tmdb_poster_checked_at` pour les films.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date du dernier essai de pose de la pochette d’un torrent de musique';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` ADD COLUMN IF NOT EXISTS `cover_checked_at` DATETIME DEFAULT NULL');
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `cover_checked_at`');
    }
};
