<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories\Legacy;

use AtlasTorrent\Core\Database\Connection;

/**
 * Lecture des fiches de l'ancien site (Les Rescapés de YGG).
 *
 * Reçoit sa propre connexion (`database.connections.legacy`), jamais celle de
 * atlas_web : les deux bases ne se mélangent pas. Rien n'est écrit ici, et un
 * compte en lecture seule sur `torrents` et `migration_torrents_disponibles`
 * suffit.
 *
 * Seuls les torrents listés dans `migration_torrents_disponibles` sont repris :
 * ceux dont le fichier .torrent a été gardé.
 */
final class LegacyTorrentRepository
{
    private const COLUMNS = 't.`id`, t.`name`, t.`info_hash`, t.`category`, t.`sub_category`,
        t.`file_size`, t.`uploaded_at`, t.`seeders`, t.`leechers`, t.`completed`, t.`file`, t.`nfo`,
        t.`description`, t.`image_path`, t.`audio_language`, t.`video_quality`, t.`episode`';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Une fiche reprenable. L'appelant ne l'obtient que pour un identifiant tiré
     * du registre, donc rattaché au membre connecté.
     *
     * @return array<string, mixed>|null
     */
    public function findTorrent(int $id): ?array
    {
        return $this->connection->selectOne(
            'SELECT ' . self::COLUMNS . ' FROM `torrents` t
             WHERE t.`id` = :id AND t.`id` IN (SELECT `torrent_id` FROM `migration_torrents_disponibles`)',
            ['id' => $id],
        );
    }
}
