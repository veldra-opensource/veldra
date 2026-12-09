<?php

declare(strict_types=1);

use AtlasTorrent\Services\Auth\IntendedDestination;

/**
 * La destination retenue avant connexion : utile, et sans porte de sortie.
 */
return static function (TestRunner $test): void {
    $test->suite('Destination après connexion');

    $session = new InMemorySession();
    $destination = new IntendedDestination($session);

    $session->put('intended', '/torrents/1671');
    $test->same('la page demandée est retrouvée', '/torrents/1671', $destination->take());
    $test->same('elle ne ressert pas à la connexion suivante', '/', $destination->take());

    $session->put('intended', '//exemple.test/piege');
    $test->same(
        'une adresse absolue déguisée ne fait pas quitter le site',
        '/',
        $destination->take(),
    );

    $session->put('intended', 'https://exemple.test');
    $test->same('une adresse complète est refusée', '/', $destination->take());

    $session->put('intended', '/connexion');
    $test->same('on ne renvoie pas au formulaire qu’on vient de quitter', '/', $destination->take());

    $session->put('intended', 42);
    $test->same('une valeur qui n’est pas un chemin est ignorée', '/', $destination->take());

    $test->same('rien de mémorisé : accueil', '/', $destination->take());
};
