<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\AnnouncementRepository;
use AtlasTorrent\Repositories\ContentRequestRepository;
use AtlasTorrent\Repositories\ForumTopicRepository;
use AtlasTorrent\Repositories\TorrentRepository;

/**
 * Dit si le contenu visé par une notification existe encore.
 *
 * Une notification garde son lien pour toujours, mais le contenu peut être
 * supprimé ou retiré entre-temps. Sans ce contrôle, le clic menait à une 404.
 * Seuls les liens vers un contenu identifié (torrent, demande, sujet de forum,
 * annonce) sont vérifiés : tout autre lien (page fixe, réglages…) est supposé
 * valable, pour ne jamais bloquer une notification sur un doute.
 */
final class NotificationTargetChecker
{
    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly ContentRequestRepository $requests,
        private readonly ForumTopicRepository $topics,
        private readonly AnnouncementRepository $announcements,
    ) {
    }

    public function isGone(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path) || preg_match('#^/(torrents|demandes|forum/sujets|annonces)/(\d+)/?$#', $path, $match) !== 1) {
            return false;
        }

        $id = (int) $match[2];

        return match ($match[1]) {
            // Le masquage du contenu adulte est un réglage du membre : il ne
            // rend pas le contenu « supprimé », on ne le teste donc pas ici.
            'torrents' => $this->torrents->findActiveById($id) === null,
            'demandes' => $this->requests->detail($id) === null,
            'forum/sujets' => $this->topics->findById($id) === null,
            default => $this->announcements->find($id) === null,
        };
    }
}
