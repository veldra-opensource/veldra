<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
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
        private readonly TorrentAttributeRepository $attributes,
        private readonly TmdbGenreMapper $genreMapper,
    ) {
    }

    /**
     * Traite un lot. Renvoie le compte de ce qui a été fait.
     *
     * @return array{examinees: int, completees: int, affiches: int, natures: int, affiches_rattrapees: int, genres: int}
     */
    public function run(int $batch = 10): array
    {
        // Les passes peu coûteuses d'abord : retrouver une fiche par son
        // identifiant tient en un ou deux appels TMDB, alors qu'une recherche
        // par titre en consomme une dizaine. Faite en dernier, elle épuise le
        // plafond d'appels par minute et privait les autres de tout résultat.
        $affichesRattrapees = $this->images($batch);
        $genres = $this->genres($batch);
        $natures = $this->types($batch * 4);

        $lignes = $this->torrents->activeWithoutTmdb($batch);
        $completees = 0;
        $affiches = 0;

        foreach ($lignes as $ligne) {
            $resultat = $this->completeOne($ligne);

            // TMDB injoignable ou plafond atteint : les suivantes échoueraient
            // de même, inutile de gaspiller le reste du lot.
            if ($resultat['stop']) {
                break;
            }

            $completees += $resultat['completee'] ? 1 : 0;
            $affiches += $resultat['affiches'];
        }

        return [
            'examinees' => count($lignes),
            'completees' => $completees,
            'affiches' => $affiches,
            // Un appel par publication, contre plusieurs pour une fiche
            // complète : la nature se rattrape par lots plus larges.
            'natures' => $natures,
            'affiches_rattrapees' => $affichesRattrapees,
            'genres' => $genres,
        ];
    }

    /**
     * Cherche la fiche d'une publication par son titre et la complète.
     *
     * Sert au rattrapage par lots comme à l'envoi : l'affiche est ainsi posée
     * dès la publication, sans attendre la prochaine passe.
     *
     * @param array<string, mixed> $ligne id, title, description
     * @return array{stop: bool, completee: bool, affiches: int}
     */
    public function completeOne(array $ligne): array
    {
        try {
            $fiche = $this->tmdb->lookup(0, (string) $ligne['title'], null);
        } catch (Throwable) {
            return ['stop' => false, 'completee' => false, 'affiches' => 0];
        }

        $statut = $fiche['status'] ?? '';

        if (in_array($statut, [TmdbLookupService::UNAVAILABLE, TmdbLookupService::QUOTA], true)) {
            return ['stop' => true, 'completee' => false, 'affiches' => 0];
        }

        if ($statut !== TmdbLookupService::APPLIED) {
            // Introuvable ou hors sujet (logiciel, jeu…) : on la met de
            // côté. Une panne ou un quota se retentent aussitôt.
            if (in_array($statut, [TmdbLookupService::NOT_FOUND, TmdbLookupService::NOT_APPLICABLE], true)) {
                $this->torrents->markTmdbChecked((int) $ligne['id']);
            }

            return ['stop' => false, 'completee' => false, 'affiches' => 0];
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

        return [
            'stop' => false,
            'completee' => true,
            'affiches' => $this->attachImages((int) $ligne['id'], TmdbLookupService::imageUrls($fiche)),
        ];
    }

    /**
     * Fiche et affiche d'une publication qui vient d'être envoyée.
     *
     * Sans effet si elle a déjà une fiche. Ne lève jamais : un TMDB qui ne
     * répond pas ne doit pas faire échouer un envoi, le rattrapage reprendra.
     */
    public function completeNew(int $torrentId): void
    {
        try {
            $ligne = $this->torrents->withoutTmdbById($torrentId);

            if ($ligne !== null) {
                $this->completeOne($ligne);
            }
        } catch (Throwable) {
            // Le rattrapage planifié s'en chargera.
        }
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

    /**
     * Ajoute l'affiche aux publications qui ont une fiche mais aucune image.
     *
     * La fiche est redemandée par son identifiant, jamais par le titre : il
     * est déjà en base, l'œuvre est donc certaine, et aucune recherche ne
     * peut se tromper de film. Une publication dont l'affiche ne descend pas
     * sera simplement reprise au tour suivant.
     */
    private function images(int $batch): int
    {
        $ajoutees = 0;

        foreach ($this->torrents->activeWithTmdbWithoutImage($batch) as $ligne) {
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

            if (($fiche['status'] ?? '') !== TmdbLookupService::APPLIED) {
                if (($fiche['status'] ?? '') === TmdbLookupService::NOT_FOUND) {
                    $this->torrents->markTmdbChecked((int) $ligne['id'], 'images');
                }

                continue;
            }

            $nouvelles = $this->attachImages((int) $ligne['id'], TmdbLookupService::imageUrls($fiche));

            if ($nouvelles === 0) {
                // Affiche absente ou qui ne descend pas : on laisse passer les suivantes.
                $this->torrents->markTmdbChecked((int) $ligne['id'], 'images');
            }

            $ajoutees += $nouvelles;
        }

        return $ajoutees;
    }

    /**
     * Pose les genres TMDB sur les publications qui ont une fiche et aucun genre.
     *
     * Les valeurs déjà portées par la publication sont conservées : seul le
     * groupe « genre » est complété, et seulement s'il est vide.
     */
    private function genres(int $batch): int
    {
        $posees = 0;

        foreach ($this->torrents->activeWithTmdbWithoutGenre($batch) as $ligne) {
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

            if (($fiche['status'] ?? '') !== TmdbLookupService::APPLIED) {
                if (($fiche['status'] ?? '') === TmdbLookupService::NOT_FOUND) {
                    $this->torrents->markTmdbChecked((int) $ligne['id'], 'genres');
                }

                continue;
            }

            $groupe = null;

            foreach ($this->attributes->groupsForCategory((int) $ligne['category_id']) as $candidat) {
                if ($candidat['slug'] === 'genre') {
                    $groupe = $candidat;
                    break;
                }
            }

            $retenus = $groupe === null ? [] : $this->genreMapper->valueIds($groupe, $fiche['genres'] ?? []);

            if ($retenus !== []) {
                $this->attributes->attach(
                    (int) $ligne['id'],
                    array_values(array_unique([...$this->attributes->idsForTorrent((int) $ligne['id']), ...$retenus])),
                );
                $posees++;
            }

            // Posés ou sans correspondance : dans les deux cas, inutile d'y revenir tout de suite.
            $this->torrents->markTmdbChecked((int) $ligne['id'], 'genres');
        }

        return $posees;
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
            try {
                $image = $this->images->download((string) $url);
            } catch (Throwable) {
                continue;
            }

            if ($image !== null) {
                $octets[] = $image['bytes'];
            }
        }

        if ($octets === []) {
            return 0;
        }

        try {
            // Une image qui résiste à la conversion ne doit pas emporter le
            // lot : les publications suivantes attendent leur tour, et celle
            // qui a échoué sera reprise au passage d'après.
            return $this->screenshots->appendImages($torrentId, $octets);
        } catch (Throwable) {
            return 0;
        }
    }
}
