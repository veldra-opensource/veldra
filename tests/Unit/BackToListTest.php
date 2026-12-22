<?php

declare(strict_types=1);

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\RedirectResponse;
use AtlasTorrent\Core\Http\Request;

/**
 * Retour à une liste : page et filtres conservés, jamais de redirection vers l'extérieur.
 */
return static function (TestRunner $test): void {
    $test->suite('Retour à la liste avec page et filtres');

    $controleur = new class () extends Controller {
        public function __construct()
        {
        }

        public function vers(Request $requete): RedirectResponse
        {
            return $this->backToList($requete, '/moderation/torrents');
        }
    };
    $vers = static fn (?string $referer, string $host = 'veldra.cc'): string => $controleur->vers(
        Request::create('POST', '/x', [], [], array_filter(['HTTP_REFERER' => $referer, 'HTTP_HOST' => $host])),
    )->location();

    $test->same('page et filtre conservés', '/moderation/torrents?page=3&seed=seed', $vers('https://veldra.cc/moderation/torrents?page=3&seed=seed'));
    $test->same('sans requête : la liste', '/moderation/torrents', $vers('https://veldra.cc/moderation/torrents'));
    $test->same('sans Referer : la liste', '/moderation/torrents', $vers(null));
    $test->same('autre page du site : la liste', '/moderation/torrents', $vers('https://veldra.cc/forum?page=2'));
    $test->same('autre hôte : la liste, requête ignorée', '/moderation/torrents', $vers('https://exemple.org/moderation/torrents?page=3'));
};
