<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date du dernier examen des genres par le rattrapage TMDB.
 *
 * Même logique que pour la fiche et l'affiche : une publication dont les
 * genres TMDB ne correspondent à aucun genre du site ne doit pas revenir à
 * chaque passe et bloquer les suivantes.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date du dernier examen TMDB des genres des torrents';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` ADD COLUMN `tmdb_genres_checked_at` DATETIME DEFAULT NULL');
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP COLUMN `tmdb_genres_checked_at`');
    }
};
