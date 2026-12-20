<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Date du rappel envoyé avant l'échéance d'un Hit & Run.
 *
 * Sans cette trace, la tâche d'évaluation renverrait le rappel à chaque passe.
 * Un sursis remet la colonne à NULL : la nouvelle échéance a son propre rappel.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Rappel avant échéance des Hit & Run (colonne reminded_at)';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `hit_and_runs`
             ADD COLUMN `reminded_at` DATETIME NULL AFTER `grace_extended_at`'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `hit_and_runs` DROP COLUMN `reminded_at`');
    }
};
