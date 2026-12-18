<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date du dernier essai de pose de l'affiche TMDB sur un torrent.
 *
 * La pochette de la liste n'affiche que l'affiche du film, jamais une
 * capture : un torrent qui a déjà des captures n'était plus revisité. Cette
 * date évite qu'un film sans affiche chez TMDB bloque les passes suivantes.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date du dernier essai de pose de l’affiche TMDB des torrents';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` ADD COLUMN IF NOT EXISTS `tmdb_poster_checked_at` DATETIME DEFAULT NULL');
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `tmdb_poster_checked_at`');
    }
};
