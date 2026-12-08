<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use Throwable;

/**
 * Rattrape les publications parties sans fiche TMDB.
 *
 * Tant que la comparaison des titres ne neutralisait pas les accents, aucun
 * titre français accentué n'était reconnu : ces publications sont en ligne
 * sans résumé ni affiche, et republier n'est pas une option pour leurs
 * auteurs. Cette passe les reprend, par petits lots.
 *
 * Trois règles de prudence :
 *   - une description écrite par quelqu'un n'est jamais touchée, seule celle
 *     que l'outil d'envoi a générée reçoit le résumé ;
 *   - les affiches ne sont ajoutées qu'aux publications qui n'ont aucune
 *     image, pour ne pas noyer des captures choisies ;
 *   - un échec sur une publication n'interrompt pas le lot.
 */
final class TmdbBackfillService
{
    /** Marqueur des descriptions produites par l'outil d'envoi, donc remplaçables. */
    private const AUTO_MARKER = 'Publication importée automatiquement';

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly TmdbLookupService $tmdb,
        private readonly TorrentScreenshotService $screenshots,
        private readonly SuggestionImageFetcher $images,
        private readonly Markdown $markdown,
    ) {
    }

    /**
     * Traite un lot. Renvoie le compte de ce qui a été fait.
     *
     * @return array{examinees: int, completees: int, affiches: int, natures: int}
     */
    public function run(int $batch = 10): array
    {
        $lignes = $this->torrents->activeWithoutTmdb($batch);
        $completees = 0;
        $affiches = 0;

        foreach ($lignes as $ligne) {
            try {
                $fiche = $this->tmdb->lookup(0, (string) $ligne['title'], null);
            } catch (Throwable) {
                continue;
            }

            if (($fiche['status'] ?? '') !== TmdbLookupService::APPLIED) {
                continue;
            }

            $description = null;
            $rendue = null;

            if (str_contains((string) $ligne['description'], self::AUTO_MARKER)) {
                $resume = trim($this->tmdb->description($fiche));

                if ($resume !== '' && !str_contains((string) $ligne['description'], $resume)) {
                    $description = $resume . "\n\n" . (string) $ligne['description'];
                    $rendue = $this->markdown->render($description);
                }
            }

            $this->torrents->completeFromTmdb(
                (int) $ligne['id'],
                isset($fiche['id']) ? (int) $fiche['id'] : null,
                isset($fiche['imdb_id']) && $fiche['imdb_id'] !== '' ? (string) $fiche['imdb_id'] : null,
                $description,
                $rendue,
                $this->kind($fiche),
            );
            $completees++;
            $affiches += $this->attachImages((int) $ligne['id'], $fiche['images'] ?? []);
        }

        return [
            'examinees' => count($lignes),
            'completees' => $completees,
            'affiches' => $affiches,
            // Un appel par publication, contre plusieurs pour une fiche
            // complète : la nature se rattrape par lots plus larges.
            'natures' => $this->types($batch * 4),
        ];
    }

    /**
     * Retrouve la nature (film ou série) des publications d'avant la colonne.
     *
     * Leur identifiant TMDB est déjà en base : on ne l'écrase pas, et on
     * n'écrit la nature que si la recherche retombe exactement sur le même
     * identifiant. En cas de doute, la ligne est laissée telle quelle et la
     * fiche n'affichera simplement pas de lien.
     */
    private function types(int $batch): int
    {
        $ecrites = 0;

        foreach ($this->torrents->activeWithTmdbWithoutType($batch) as $ligne) {
            $attendu = (int) $ligne['tmdb_id'];
            $nature = null;

            try {
                // L'identifiant IMDb, quand il est là, désigne une œuvre et
                // une seule : il tranche sans dépendre de la façon dont la
                // release a été nommée.
                $trouve = $this->tmdb->byImdb(trim((string) ($ligne['imdb_id'] ?? '')));

                if ($trouve !== null && $trouve['id'] === $attendu) {
                    $nature = $trouve['type'];
                } elseif ($trouve === null) {
                    $fiche = $this->tmdb->lookup(0, (string) $ligne['title'], null);

                    if (($fiche['status'] ?? '') === TmdbLookupService::APPLIED
                        && (int) ($fiche['id'] ?? 0) === $attendu) {
                        $nature = $this->kind($fiche);
                    }
                }
            } catch (Throwable) {
                continue;
            }

            if ($nature === null) {
                continue;
            }

            $this->torrents->setTmdbType((int) $ligne['id'], $nature);
            $ecrites++;
        }

        return $ecrites;
    }

    /** @param array<string, mixed> $fiche */
    private function kind(array $fiche): ?string
    {
        $type = $fiche['type'] ?? null;

        return $type === 'movie' || $type === 'tv' ? $type : null;
    }

    /** @param array<int, string> $urls */
    private function attachImages(int $torrentId, array $urls): int
    {
        if ($urls === [] || $this->screenshots->listFor($torrentId) !== []) {
            return 0;
        }

        $octets = [];

        foreach ($urls as $url) {
            $image = $this->images->download((string) $url);

            if ($image !== null) {
                $octets[] = $image['bytes'];
            }
        }

        return $octets === [] ? 0 : $this->screenshots->appendImages($torrentId, $octets);
    }
}
