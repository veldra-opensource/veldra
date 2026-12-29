<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;

/**
 * Genres TMDB traduits vers le classement du site, et nombre de fiches proposées.
 *
 * LEGO Masters est « Reality » sur TMDB : sans traduction, aucun genre n'était
 * coché. Et la limite de 5 fiches écartait l'édition française, 6ᵉ du classement.
 */
return static function (TestRunner $test): void {
    $test->suite('Suggestions : genres et limite');

    $factory = new SuggestionFactory();

    $test->same('téléréalité traduite', ['Téléréalité'], $factory->genresOf([10764]));
    $test->same('doublons évités, genres inconnus omis', ['Téléréalité', 'Action'], $factory->genresOf([10764, 10759, 28, 10751]));

    $config = require dirname(__DIR__, 2) . '/config/suggestions.php';
    $test->same('au moins dix fiches par source', true, (int) $config['max_results'] >= 10);
    $test->same(
        'le quota de miniatures couvre au moins douze recherches',
        true,
        (int) $config['max_thumbnails_per_hour'] >= 12 * (int) $config['max_results'],
    );
};
