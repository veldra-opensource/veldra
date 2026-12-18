<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Captures d'écran des torrents.
 *
 * Le nom disque est aléatoire (32 hex + .webp) et ne reflète jamais le
 * contenu. La première image sert de miniature de survol.
 */
final class TorrentScreenshotRepository extends Repository
{
    protected string $table = 'torrent_screenshots';

    /**
     * Captures d'un torrent, dans l'ordre d'origine.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForTorrent(int $torrentId): array
    {
        return $this->connection->select(
            'SELECT `filename`, `width`, `height`
             FROM `torrent_screenshots`
             WHERE `torrent_id` = :torrent_id
             ORDER BY `position`',
            ['torrent_id' => $torrentId],
        );
    }

    /**
     * Rattache une capture déjà encodée à un torrent.
     *
     * La première position sert de miniature sur les cartes du catalogue :
     * l'ordre d'envoi est donc l'ordre d'affichage, et le premier fichier
     * choisi est celui qu'on verra au survol.
     *
     * @param array{filename: string, width: int, height: int} $image
     */
    public function attach(int $torrentId, array $image, int $position): void
    {
        $this->connection->execute(
            'INSERT INTO `torrent_screenshots` (`torrent_id`, `filename`, `width`, `height`, `position`)
             VALUES (:torrent_id, :filename, :width, :height, :position)',
            [
                'torrent_id' => $torrentId,
                'filename' => $image['filename'],
                'width' => $image['width'],
                'height' => $image['height'],
                'position' => $position,
            ],
        );
    }

    /**
     * Position à donner à une capture ajoutée après les existantes.
     */
    public function nextPosition(int $torrentId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COALESCE(MAX(`position`) + 1, 0) FROM `torrent_screenshots` WHERE `torrent_id` = :torrent_id',
            ['torrent_id' => $torrentId],
        );
    }

    /**
     * Détache une capture de son torrent.
     *
     * @return bool true si la capture appartenait bien à ce torrent.
     */
    public function detach(int $torrentId, string $filename): bool
    {
        return $this->connection->execute(
            'DELETE FROM `torrent_screenshots` WHERE `torrent_id` = :torrent_id AND `filename` = :filename',
            ['torrent_id' => $torrentId, 'filename' => $filename],
        ) > 0;
    }
}
