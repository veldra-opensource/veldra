<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\TrackerClient;

/**
 * Recopie les compteurs seeders/leechers du tracker sur les torrents en ligne.
 *
 * L'accueil masque les torrents sans seeder d'après cette copie : sans ce
 * passage, un torrent remis en seed n'y reviendrait jamais.
 */
final class TorrentSwarmTask implements Task
{
    private const TAILLE_REQUETE = 150;

    public function __construct(
        private readonly TrackerClient $tracker,
        private readonly TorrentRepository $torrents,
    ) {
    }

    public function name(): string
    {
        return 'torrent-swarm';
    }

    public function interval(): int
    {
        return 10;
    }

    public function run(): string
    {
        if (!$this->tracker->isConfigured()) {
            return 'Tracker non configuré, ignoré.';
        }

        $count = 0;

        foreach (array_chunk($this->torrents->activeIds(), self::TAILLE_REQUETE) as $ids) {
            $stats = $this->tracker->torrentStats($ids);

            // Tracker muet : mieux vaut des compteurs anciens que des zéros.
            if ($stats === []) {
                continue;
            }

            foreach ($stats as $id => $stat) {
                $this->torrents->updateTrackerStats($id, $stat['seeders'], $stat['leechers'], $stat['completed']);
                ++$count;
            }
        }

        return sprintf('%d torrent(s) mis à jour.', $count);
    }
}
