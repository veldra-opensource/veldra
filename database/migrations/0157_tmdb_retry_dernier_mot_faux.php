<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Relance la recherche TMDB des torrents restés sans fiche et portant une année.
 *
 * La recherche accepte désormais un film de la bonne année dont le titre ne
 * diffère que par le dernier mot (« Dumb and Dumber De » pour « … To ») : les
 * torrents déjà écartés pour ce motif doivent être réessayés. Sans année dans
 * le nom, ce rapprochement ne s'applique pas, ils restent donc tels quels.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Relance la recherche TMDB des torrents sans fiche dont le nom porte une année';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            "UPDATE `torrents` SET `tmdb_checked_at` = NULL
             WHERE `tmdb_id` IS NULL AND `tmdb_checked_at` IS NOT NULL
               AND `title` REGEXP '[._ -](19|20)[0-9][0-9]([._ -]|$)'",
        );
    }

    public function down(Connection $connection): void
    {
    }
};
