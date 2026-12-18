<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use Throwable;

/**
 * Pose l'affiche TMDB des torrents qui n'ont que des captures.
 *
 * La pochette de la liste n'affiche que l'affiche du film : une capture du
 * film en largeur ne ferait pas une pochette. Le rattrapage des images ne
 * touchant que les torrents sans aucune image, celui-ci complète les autres.
 * La fiche est redemandée par son identifiant, jamais par le titre : l'œuvre
 * est déjà connue, aucune recherche ne peut se tromper de film.
 */
final class TmdbPosterBackfillService
{
    public function __construct(
        private readonly TorrentScreenshotRepository $screenshots,
        private readonly TmdbLookupService $tmdb,
        private readonly TorrentScreenshotService $service,
        private readonly SuggestionImageFetcher $images,
    ) {
    }

    /**
     * Traite un lot et renvoie le nombre d'affiches posées.
     */
    public function run(int $batch = 10): int
    {
        $posees = 0;

        foreach ($this->screenshots->withoutPoster($batch) as $ligne) {
            $type = $ligne['tmdb_type'] ?? null;

            try {
                $fiche = $this->tmdb->lookup(
                    0,
                    (string) $ligne['title'],
                    $type === 'movie' || $type === 'tv' ? $type : null,
                    (int) $ligne['tmdb_id'],
                );
            } catch (Throwable) {
                continue;
            }

            $statut = $fiche['status'] ?? '';

            // TMDB injoignable ou plafond atteint : les suivants échoueraient
            // de même, et rien n'est marqué, ils seront repris aussitôt.
            if ($statut === TmdbLookupService::UNAVAILABLE || $statut === TmdbLookupService::QUOTA) {
                break;
            }

            if ($this->poser((int) $ligne['id'], $statut === TmdbLookupService::APPLIED ? (string) ($fiche['poster'] ?? '') : '')) {
                $posees++;
            } else {
                // Pas d'affiche chez TMDB, ou elle ne descend pas : on laisse
                // passer les suivants, celui-ci reviendra dans quelques jours.
                $this->screenshots->markPosterChecked((int) $ligne['id']);
            }
        }

        return $posees;
    }

    private function poser(int $torrentId, string $url): bool
    {
        if ($url === '') {
            return false;
        }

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
