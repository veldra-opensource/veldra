<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Relance la recherche TMDB des titres dont le codec s'écrit « H.264 » / « H.265 ».
 *
 * Le nettoyage ne retirait que « H264 » : il restait un « H » dans la requête
 * (« Chicago Fire H »), TMDB ne trouvait rien et la publication était mise de
 * côté pour 30 jours. Seul ce motif est relancé.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Relance la recherche TMDB des titres au codec « H.264 » / « H.265 »';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            "UPDATE `torrents` SET `tmdb_checked_at` = NULL
             WHERE `tmdb_id` IS NULL AND `tmdb_checked_at` IS NOT NULL
               AND `title` REGEXP '[._ -][hH][.]26[45]([._ -]|$)'",
        );
    }

    public function down(Connection $connection): void
    {
    }
};
