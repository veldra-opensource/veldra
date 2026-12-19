<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Relance la recherche TMDB des titres que le nettoyage du nom abîmait.
 *
 * « Ralph.2.0.2018… » était cherché sous « Ralph » (le « 2.0 » passait pour des
 * canaux audio) et « 9.1.1.S10E01… » sous « H » (reste de « H.264 ») : introuvables,
 * ils ont été mis de côté pour 30 jours. Seuls ces deux motifs sont relancés,
 * pour ne pas redemander à TMDB des centaines de logiciels et de jeux.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Relance la recherche TMDB des titres « X.2.0.année » et « 9.1.1.S10E01 »';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            "UPDATE `torrents` SET `tmdb_checked_at` = NULL
             WHERE `tmdb_id` IS NULL AND `tmdb_checked_at` IS NOT NULL
               AND (`title` REGEXP '^[0-9]+([._ -][0-9]+)*[._ -][sS][0-9]+'
                    OR `title` REGEXP '[._ -][0-9][.][0-9][._ -](19|20)[0-9][0-9]([._ -]|$)')",
        );
    }

    public function down(Connection $connection): void
    {
    }
};
