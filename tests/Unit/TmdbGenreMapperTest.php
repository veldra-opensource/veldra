<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TmdbGenreMapper;

return static function (TestRunner $test): void {
    $test->suite('Genres TMDB vers genres du site');

    $mapper = new TmdbGenreMapper();
    $valeurs = [
        ['id' => 1, 'name' => 'Action'],
        ['id' => 2, 'name' => 'Comédie'],
        ['id' => 3, 'name' => 'Drame'],
    ];

    $test->same('plusieurs genres, casse ignorée', [1, 2], $mapper->valueIds(['multiple' => true, 'values' => $valeurs], ['action', 'COMÉDIE', 'Western']));
    $test->same('groupe à choix unique : le premier', [1], $mapper->valueIds(['multiple' => false, 'values' => $valeurs], ['Action', 'Drame']));
    $test->same('aucune correspondance', [], $mapper->valueIds(['multiple' => true, 'values' => $valeurs], ['Western']));
    $test->same('aucun genre TMDB', [], $mapper->valueIds(['multiple' => true, 'values' => $valeurs], []));
};
