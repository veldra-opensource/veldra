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
     * Torrents à fiche TMDB qui n'ont aucune image en hauteur (l'affiche).
     *
     * Une capture en largeur ne compte pas : c'est l'affiche que la pochette
     * de la liste affiche. Un torrent déjà essayé revient après `$retryDays`.
     *
     * @return list<array{id: int, title: string, tmdb_id: int, tmdb_type: ?string}>
     */
    public function withoutPoster(int $limit, int $retryDays = 7): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`, t.`tmdb_id`, t.`tmdb_type`
             FROM `torrents` t
             WHERE t.`status` = 'active'
               AND t.`tmdb_id` IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM `torrent_screenshots` s
                               WHERE s.`torrent_id` = t.`id` AND s.`height` > s.`width`)
               AND (t.`tmdb_poster_checked_at` IS NULL
                    OR t.`tmdb_poster_checked_at` < NOW() - INTERVAL " . max(1, $retryDays) . " DAY)
             ORDER BY (t.`tmdb_poster_checked_at` IS NULL) DESC, t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    /**
     * Torrents de musique en ligne qui n'ont aucune image.
     *
     * Contrairement aux films, toute image compte : une pochette est carrée, et
     * celle d'un auteur ne doit pas être doublée. Un torrent déjà essayé revient
     * après `$retryDays`.
     *
     * @return list<array{id: int, title: string}>
     */
    public function musicWithoutImage(int $limit, int $retryDays = 14): array
    {
        return $this->connection->select(
            "SELECT t.`id`, t.`title`
             FROM `torrents` t
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             LEFT JOIN `torrent_categories` p ON p.`id` = c.`parent_id`
             WHERE t.`status` = 'active'
               AND (c.`slug` = 'musique' OR p.`slug` = 'musique')
               AND NOT EXISTS (SELECT 1 FROM `torrent_screenshots` s WHERE s.`torrent_id` = t.`id`)
               AND (t.`cover_checked_at` IS NULL
                    OR t.`cover_checked_at` < NOW() - INTERVAL " . max(1, $retryDays) . " DAY)
             ORDER BY (t.`cover_checked_at` IS NULL) DESC, t.`id` DESC
             LIMIT " . max(1, $limit),
        );
    }

    public function markCoverChecked(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `cover_checked_at` = NOW() WHERE `id` = :id',
            ['id' => $torrentId],
        );
    }

    public function markPosterChecked(int $torrentId): void
    {
        $this->connection->execute(
            'UPDATE `torrents` SET `tmdb_poster_checked_at` = NOW() WHERE `id` = :id',
            ['id' => $torrentId],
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
