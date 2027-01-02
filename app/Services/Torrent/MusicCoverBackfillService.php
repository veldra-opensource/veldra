<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use Throwable;

/**
 * Pose la pochette des torrents de musique qui n'ont aucune image.
 *
 * Même idée que `TmdbPosterBackfillService` pour les films : la pochette est
 * ajoutée comme première image, seulement quand l'album est reconnu avec
 * certitude (`MusicCoverMatcher`). Un torrent qui a déjà une image, celle de
 * l'auteur par exemple, n'est jamais touché.
 */
final class MusicCoverBackfillService
{
    public function __construct(
        private readonly TorrentScreenshotRepository $screenshots,
        private readonly MusicCoverFinder $finder,
        private readonly TorrentScreenshotService $service,
        private readonly SuggestionImageFetcher $images,
    ) {
    }

    /**
     * Traite un lot et renvoie le nombre de pochettes posées.
     */
    public function run(int $batch = 5): int
    {
        $posees = 0;

        foreach ($this->screenshots->musicWithoutImage($batch) as $ligne) {
            $trouve = $this->finder->find((string) $ligne['title']);

            // iTunes injoignable ou qui limite ses appels : on s'arrête sans
            // rien marquer, la passe suivante reprendra les mêmes torrents.
            if ($trouve['status'] === MusicCoverFinder::UNAVAILABLE) {
                break;
            }

            if ($trouve['status'] === MusicCoverFinder::FOUND && $this->poser((int) $ligne['id'], (string) $trouve['url'])) {
                $posees++;
            }

            // Posée ou non, le torrent est marqué : un album introuvable ne
            // doit pas bloquer les passes suivantes, il reviendra plus tard.
            $this->screenshots->markCoverChecked((int) $ligne['id']);
        }

        return $posees;
    }

    private function poser(int $torrentId, string $url): bool
    {
        try {
            $image = $this->images->download($url);

            if ($image === null) {
                return false;
            }

            $this->service->appendPoster($torrentId, $image['bytes']);
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
