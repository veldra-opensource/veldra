<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TmdbReference;

/**
 * Le lien collé à la main fait foi : il doit être lu exactement, ou refusé.
 */
return static function (TestRunner $test): void {
    $ref = new TmdbReference();

    $test->suite('Lien TMDB saisi à la main');

    $test->same(
        'lien complet d’un film',
        ['id' => 603, 'type' => 'movie'],
        $ref->parse('https://www.themoviedb.org/movie/603'),
    );
    $test->same(
        'lien complet d’une série',
        ['id' => 1399, 'type' => 'tv'],
        $ref->parse('https://www.themoviedb.org/tv/1399'),
    );
    $test->same(
        'libellé après l’identifiant ignoré',
        ['id' => 603, 'type' => 'movie'],
        $ref->parse('https://www.themoviedb.org/movie/603-fight-club'),
    );
    $test->same(
        'paramètre de langue ignoré',
        ['id' => 603, 'type' => 'movie'],
        $ref->parse('https://www.themoviedb.org/movie/603?language=fr-FR'),
    );
    $test->same(
        'sans protocole ni www',
        ['id' => 1234731, 'type' => 'movie'],
        $ref->parse('themoviedb.org/movie/1234731'),
    );
    $test->same('forme courte', ['id' => 1399, 'type' => 'tv'], $ref->parse('tv/1399'));
    $test->same('espaces autour', ['id' => 603, 'type' => 'movie'], $ref->parse("  movie/603 \n"));

    $test->assert('champ vide : rien', $ref->parse('') === null);
    $test->assert('identifiant seul : refusé', $ref->parse('603') === null);
    $test->assert('type inconnu : refusé', $ref->parse('https://www.themoviedb.org/person/287') === null);
    $test->assert('autre site : refusé', $ref->parse('https://exemple.test/movie/603') === null);
    $test->assert('sous-domaine trompeur : refusé', $ref->parse('https://themoviedb.org.exemple.test/movie/603') === null);
    $test->assert('identifiant nul : refusé', $ref->parse('movie/0') === null);
    $test->assert('texte libre : refusé', $ref->parse('Fight Club') === null);

    $test->suite('Lien TMDB réaffiché');

    $test->same(
        'film enregistré',
        'https://www.themoviedb.org/movie/603',
        $ref->url(['tmdb_id' => 603, 'tmdb_type' => 'movie']),
    );
    $test->same('nature inconnue : aucun lien', '', $ref->url(['tmdb_id' => 603]));
    $test->same('rien d’enregistré : aucun lien', '', $ref->url([]));
};
