<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Demandes de contenu : fiche TMDB, qualité souhaitée, anonymat, remplissage réel.
 *
 * `sheet` garde un instantané de la fiche TMDB lue à la création (JSON) : la
 * page d'une demande ne rappelle donc jamais TMDB. `filled_by` dit qui a
 * rempli la demande, pour le versement d'une éventuelle prime.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Fiche TMDB, qualité, anonymat et remplisseur des demandes de contenu';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `content_requests`
             ADD COLUMN `tmdb_id` INT UNSIGNED DEFAULT NULL AFTER `reference_url`,
             ADD COLUMN `tmdb_type` VARCHAR(8) DEFAULT NULL AFTER `tmdb_id`,
             ADD COLUMN `resolution` VARCHAR(16) DEFAULT NULL AFTER `tmdb_type`,
             ADD COLUMN `anonymous` TINYINT(1) NOT NULL DEFAULT 0 AFTER `resolution`,
             ADD COLUMN `sheet` MEDIUMTEXT DEFAULT NULL AFTER `anonymous`,
             ADD COLUMN `filled_by` INT UNSIGNED DEFAULT NULL AFTER `filled_at`,
             ADD KEY `content_requests_tmdb_idx` (`tmdb_type`, `tmdb_id`)'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `content_requests`
             DROP KEY `content_requests_tmdb_idx`,
             DROP COLUMN `filled_by`,
             DROP COLUMN `sheet`,
             DROP COLUMN `anonymous`,
             DROP COLUMN `resolution`,
             DROP COLUMN `tmdb_type`,
             DROP COLUMN `tmdb_id`'
        );
    }
};
