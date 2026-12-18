<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Remet à zéro la date d'examen des affiches du rattrapage TMDB.
 *
 * Le rattrapage cherchait l'affiche dans une clé que la fiche ne contient
 * pas : il n'en a jamais posé une seule, et il marquait chaque publication
 * comme « examinée » pendant sept jours. Ces marques ne disent rien de vrai ;
 * toutes les publications avec fiche mais sans image sont donc reprises.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Remet à zéro l’examen des affiches TMDB (marques posées à tort)';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('UPDATE `torrents` SET `tmdb_images_checked_at` = NULL WHERE `tmdb_images_checked_at` IS NOT NULL');
    }

    public function down(Connection $connection): void
    {
        // Rien à défaire : les anciennes marques étaient fausses.
    }
};
