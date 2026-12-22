<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Remet à l'examen les publications restées sans fiche TMDB.
 *
 * Le nombre en tête (28 Days Later) était retiré de la requête, « & » et « and »
 * ou « SpiderMan » et « Spider-Man » ne se reconnaissaient pas : ces publications
 * ont été examinées « sans résultat » à tort, et ne seraient retentées que
 * 30 jours plus tard. Une fois la requête corrigée, la tâche de rattrapage
 * les reprend d'elle-même, par petits lots.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Retenter la fiche TMDB des publications en ligne sans fiche';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            "UPDATE `torrents` SET `tmdb_checked_at` = NULL
             WHERE `status` = 'active' AND `tmdb_id` IS NULL AND `tmdb_checked_at` IS NOT NULL"
        );
    }

    public function down(Connection $connection): void
    {
        // Une remise à zéro d'une date d'examen ne se défait pas : rien à annuler.
    }
};
