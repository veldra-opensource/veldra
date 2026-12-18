<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date du dernier examen par le rattrapage TMDB.
 *
 * Le rattrapage reprenait toujours les dix publications les plus récentes
 * sans fiche. Un logiciel, un jeu ou un titre introuvable n'en aura jamais :
 * les mêmes dix revenaient à chaque passe et les plus anciennes n'étaient
 * jamais atteintes. Une publication examinée sans résultat attend désormais
 * avant d'être reprise.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Date du dernier examen TMDB des torrents (fiche et affiche)';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             ADD COLUMN `tmdb_checked_at` DATETIME DEFAULT NULL,
             ADD COLUMN `tmdb_images_checked_at` DATETIME DEFAULT NULL',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             DROP COLUMN `tmdb_checked_at`,
             DROP COLUMN `tmdb_images_checked_at`',
        );
    }
};
