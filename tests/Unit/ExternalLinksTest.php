<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\ExternalLinks;

/**
 * Un lien faux serait pire que pas de lien : ces cas vérifient qu'aucune
 * adresse n'est construite tant qu'elle n'est pas certaine.
 */
return static function (TestRunner $test): void {
    $liens = new ExternalLinks();

    /** @param array<string, mixed> $torrent */
    $url = static function (array $torrent, string $source) use ($liens): ?string {
        foreach ($liens->forTorrent($torrent) as $lien) {
            if ($lien['source'] === $source) {
                return $lien['url'];
            }
        }

        return null;
    };

    $test->suite('Liens vers les fiches publiques');

    $test->same(
        'film : adresse /movie',
        'https://www.themoviedb.org/movie/603',
        $url(['tmdb_id' => 603, 'tmdb_type' => 'movie'], 'tmdb'),
    );
    $test->same(
        'série : adresse /tv',
        'https://www.themoviedb.org/tv/1399',
        $url(['tmdb_id' => 1399, 'tmdb_type' => 'tv'], 'tmdb'),
    );
    $test->same(
        'identifiant transmis en texte accepté',
        'https://www.themoviedb.org/movie/42',
        $url(['tmdb_id' => '42', 'tmdb_type' => 'movie'], 'tmdb'),
    );

    $test->assert(
        'nature inconnue : aucun lien TMDB',
        $url(['tmdb_id' => 603, 'tmdb_type' => null], 'tmdb') === null,
    );
    $test->assert(
        'nature fantaisiste : aucun lien TMDB',
        $url(['tmdb_id' => 603, 'tmdb_type' => 'film'], 'tmdb') === null,
    );
    $test->assert(
        'sans identifiant : aucun lien TMDB',
        $url(['tmdb_type' => 'movie'], 'tmdb') === null,
    );
    $test->assert(
        'identifiant nul : aucun lien TMDB',
        $url(['tmdb_id' => 0, 'tmdb_type' => 'movie'], 'tmdb') === null,
    );

    $test->same(
        'IMDb : adresse de la fiche',
        'https://www.imdb.com/title/tt0133093',
        $url(['imdb_id' => 'tt0133093'], 'imdb'),
    );
    $test->assert(
        'IMDb mal formé : aucun lien',
        $url(['imdb_id' => 'nm0000206'], 'imdb') === null,
    );
    $test->assert(
        'IMDb : rien ne sort du format attendu',
        $url(['imdb_id' => 'tt0133093" onclick="x'], 'imdb') === null,
    );

    $test->same('torrent sans identifiant : aucune fiche', [], $liens->forTorrent([]));
    $test->same(
        'les deux fiches quand les deux sont connues',
        2,
        count($liens->forTorrent(['tmdb_id' => 603, 'tmdb_type' => 'movie', 'imdb_id' => 'tt0133093'])),
    );

    $mb = '5b11f4ce-a62d-471e-81fc-a69a8278c7da';

    $test->same(
        'album : adresse MusicBrainz',
        'https://musicbrainz.org/release-group/' . $mb,
        $url(['musicbrainz_id' => $mb], 'musicbrainz'),
    );
    $test->same(
        'album : majuscules ramenées en minuscules',
        'https://musicbrainz.org/release-group/' . $mb,
        $url(['musicbrainz_id' => strtoupper($mb)], 'musicbrainz'),
    );
    $test->same('album : pas un UUID, pas de lien', null, $url(['musicbrainz_id' => '../admin'], 'musicbrainz'));
    $test->same('album : identifiant vide, pas de lien', null, $url(['musicbrainz_id' => ''], 'musicbrainz'));
    $test->same('album : absent, pas de lien', null, $url([], 'musicbrainz'));
};
