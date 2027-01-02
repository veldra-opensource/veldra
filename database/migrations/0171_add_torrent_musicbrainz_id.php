<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Identifiant MusicBrainz (groupe de sorties, soit l'album) associé à un torrent.
 *
 * Pour la musique, il joue le rôle que l'identifiant TMDB joue pour les films :
 * la fiche peut renvoyer vers la page de l'album, où l'on vérifie d'un clic
 * que la correspondance est la bonne. UUID de 36 caractères, nullable : les
 * publications antérieures n'en ont pas, et rien ne s'affiche alors.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Identifiant MusicBrainz (album) sur les torrents';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             ADD `musicbrainz_id` CHAR(36) NULL DEFAULT NULL AFTER `tvdb_id`'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP `musicbrainz_id`');
    }
};
