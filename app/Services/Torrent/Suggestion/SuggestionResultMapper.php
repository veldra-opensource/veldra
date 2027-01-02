<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent\Suggestion;

/**
 * Traduit les réponses brutes des API externes (TMDB, iTunes, TVMaze,
 * Open Library) en correspondances au format commun.
 */
final class SuggestionResultMapper
{
    public function __construct(private readonly SuggestionFactory $factory)
    {
    }

    /**
     * Liste de résultats d'une réponse externe (vide si absente ou invalide).
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function results(?array $response, string $key): array
    {
        return $this->factory->results($response, $key);
    }

    /**
     * TMDB : films et séries partagent la même forme de résultat.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapTmdb(?array $response, string $kind, int $limit): array
    {
        $out = [];

        foreach ($this->factory->results($response, 'results') as $row) {
            $title = trim((string) ($row['title'] ?? $row['name'] ?? ''));

            if ($title === '') {
                continue;
            }

            $date = (string) ($row['release_date'] ?? $row['first_air_date'] ?? '');
            $year = $this->factory->yearOf($date);

            $out[] = $this->factory->make(
                $kind,
                $title,
                $year,
                $this->factory->shorten((string) ($row['overview'] ?? '')),
                'tmdb',
                genres: $this->factory->genresOf($row['genre_ids'] ?? []),
                poster: $this->factory->imagePath($row['poster_path'] ?? null, 'w500'),
                backdrop: $this->factory->imagePath($row['backdrop_path'] ?? null, 'w780'),
                tmdbId: isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null,
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * iTunes : la forme du résultat diffère entre musique (artiste + album) et
     * film (synopsis), mais reste du même corpus.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapItunes(?array $response, string $kind, int $limit): array
    {
        $out = [];

        foreach ($this->factory->results($response, 'results') as $row) {
            $title = trim((string) ($row['trackName'] ?? ''));

            if ($title === '') {
                continue;
            }

            $parts = array_values(array_filter([
                (string) ($row['artistName'] ?? ''),
                (string) ($row['collectionName'] ?? ''),
            ]));

            $out[] = $this->factory->make(
                $kind,
                $title,
                $this->factory->yearOf((string) ($row['releaseDate'] ?? '')),
                $kind === 'movie' ? $this->factory->shorten((string) ($row['longDescription'] ?? '')) : '',
                'itunes',
                implode(' — ', $parts),
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * iTunes, recherche d'albums : le titre est l'album, le sous-titre l'artiste,
     * et la pochette vient avec le résultat.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapItunesAlbums(?array $response, int $limit): array
    {
        $out = [];

        foreach ($this->factory->results($response, 'results') as $row) {
            $title = trim((string) ($row['collectionName'] ?? ''));

            if ($title === '') {
                continue;
            }

            $out[] = $this->factory->make(
                'music',
                $title,
                $this->factory->yearOf((string) ($row['releaseDate'] ?? '')),
                '',
                'itunes',
                trim((string) ($row['artistName'] ?? '')),
                poster: $this->factory->itunesArtwork($row['artworkUrl100'] ?? null),
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * MusicBrainz : un résultat est un album (groupe de sorties), avec son
     * identifiant — celui qui permet de renvoyer vers sa page depuis la fiche.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapMusicBrainz(?array $response, int $limit): array
    {
        $out = [];

        foreach ($this->factory->results($response, 'release-groups') as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            $id = strtolower(trim((string) ($row['id'] ?? '')));

            if ($title === '' || !SuggestionFactory::isMusicBrainzId($id)) {
                continue;
            }

            $artistes = [];

            foreach (is_array($row['artist-credit'] ?? null) ? $row['artist-credit'] : [] as $credit) {
                $nom = is_array($credit) ? trim((string) ($credit['name'] ?? '')) : '';

                if ($nom !== '') {
                    $artistes[] = $nom;
                }
            }

            $out[] = $this->factory->make(
                'music',
                $title,
                $this->factory->yearOf((string) ($row['first-release-date'] ?? '')),
                '',
                'musicbrainz',
                implode(', ', $artistes),
                musicbrainzId: $id,
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * TVMaze renvoie un tableau brut, sans enveloppe.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapTvmaze(?array $response, int $limit): array
    {
        $out = [];

        foreach (is_array($response) ? $response : [] as $row) {
            if (!is_array($row) || !is_array($row['show'] ?? null)) {
                continue;
            }

            $title = trim((string) ($row['show']['name'] ?? ''));

            if ($title === '') {
                continue;
            }

            $externals = $row['show']['externals'] ?? [];

            $out[] = $this->factory->make(
                'tv',
                $title,
                $this->factory->yearOf((string) ($row['show']['premiered'] ?? '')),
                $this->factory->shorten(strip_tags((string) ($row['show']['summary'] ?? ''))),
                'tvmaze',
                imdbId: is_string($externals['imdb'] ?? null) && $externals['imdb'] !== ''
                    ? (string) $externals['imdb'] : null,
                tvdbId: isset($externals['thetvdb']) && is_numeric($externals['thetvdb'])
                    ? (int) $externals['thetvdb'] : null,
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Open Library : pas de synopsis, mais auteurs et année de première
     * publication suffisent à reconnaître l'ouvrage.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function mapOpenLibrary(?array $response, int $limit): array
    {
        $out = [];

        foreach ($this->factory->results($response, 'docs') as $row) {
            $title = trim((string) ($row['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            $authors = array_values(array_filter(array_map(
                static fn (mixed $a): string => trim((string) $a),
                is_array($row['author_name'] ?? null) ? $row['author_name'] : [],
            )));

            $year = isset($row['first_publish_year']) ? (int) $row['first_publish_year'] : null;

            $out[] = $this->factory->make(
                'book',
                $title,
                $year > 0 ? $year : null,
                '',
                'openlibrary',
                implode(', ', $authors),
            );

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
