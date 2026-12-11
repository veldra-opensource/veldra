<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Prochaines sorties annoncées par une team.
 *
 * Une annonce est publique — c'est son objet — mais n'appartient qu'à sa
 * team : elle promet un travail que ses membres sont seuls à pouvoir tenir.
 *
 * Elle s'efface d'elle-même : reliée au torrent le jour de sa publication,
 * ou retirée passé son délai. Sans cela, la liste se remplirait de promesses
 * vieilles de six mois, et une annonce périmée vaut moins que pas d'annonce.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Prochaines sorties annoncées par une team';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS `team_upcoming` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `team_id` INT UNSIGNED NOT NULL,
                `title` VARCHAR(190) NOT NULL,
                `note` VARCHAR(500) NULL,
                `planned_for` DATE NULL,
                `created_by` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_team_upcoming_team` (`team_id`, `planned_for`, `created_at`),
                CONSTRAINT `fk_team_upcoming_team`
                    FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_team_upcoming_author`
                    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS `team_upcoming`');
    }
};
