<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Nature de la fiche TMDB associée à un torrent : film ou série.
 *
 * TMDB n'expose pas d'adresse commune aux deux : un identifiant seul ne suffit
 * pas à construire un lien, il faut savoir s'il s'agit de `/movie/<id>` ou de
 * `/tv/<id>`. Sans cette colonne, un lien affiché sur la fiche renverrait une
 * fois sur deux vers une œuvre sans rapport — exactement ce qu'un membre
 * cherche à vérifier en cliquant.
 *
 * Nullable : les publications antérieures n'ont pas l'information. La fiche
 * retombe alors sur la catégorie pour deviner, et n'affiche rien si elle ne
 * peut pas trancher.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Nature de la fiche TMDB (film ou série) sur les torrents';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `torrents`
             ADD `tmdb_type` VARCHAR(5) NULL DEFAULT NULL AFTER `tmdb_id`'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `torrents` DROP `tmdb_type`');
    }
};
