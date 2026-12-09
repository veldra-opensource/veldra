<?php

declare(strict_types=1);

use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Middleware\VerifyCsrfToken;

return static function (TestRunner $test): void {
    $test->suite('CSRF');

    $csrf = new Csrf(new InMemorySession());
    $token = $csrf->token();

    $test->assert('jeton suffisamment long', strlen($token) === 64);
    $test->same('jeton stable dans la session', $token, $csrf->token());
    $test->assert('jeton valide accepté', $csrf->isValid($token));
    $test->assert('jeton erroné rejeté', !$csrf->isValid(str_repeat('0', 64)));
    $test->assert('jeton vide rejeté', !$csrf->isValid(''));
    $test->assert('jeton absent rejeté', !$csrf->isValid(null));

    $csrf->rotate();
    $test->assert('rotation invalide l\'ancien jeton', !$csrf->isValid($token));

    $test->suite('VerifyCsrfToken');

    $fresh = new Csrf(new InMemorySession());
    $valid = $fresh->token();
    $middleware = new VerifyCsrfToken($fresh);
    $next = static fn (Request $request): Response => Response::html('passé');

    $test->same(
        'GET traverse sans jeton',
        'passé',
        $middleware->handle(Request::create('GET', '/'), $next)->content(),
    );

    $test->same(
        'POST avec jeton valide traverse',
        'passé',
        $middleware->handle(
            Request::create('POST', '/', [], [Csrf::FIELD => $valid]),
            $next,
        )->content(),
    );

    $test->throws(
        'POST sans jeton est bloqué',
        HttpException::class,
        static fn () => $middleware->handle(Request::create('POST', '/'), $next),
    );

    // Sur la connexion, un échec ne doit pas mener à une page d'erreur : le
    // membre y perdrait son formulaire et n'aurait aucun moyen d'avancer.
    $sansSession = new Csrf(new InMemorySession());
    $connexion = new VerifyCsrfToken($sansSession, new InMemorySession());
    $reponse = $connexion->handle(Request::create('POST', '/connexion'), $next);

    $test->same('échec sur la connexion : pas de page d\'erreur', 302, $reponse->status());
    $test->same(
        'cookie absent : le formulaire explique pourquoi',
        '/connexion?cookies=bloques',
        $reponse->headers()['location'] ?? '',
    );

    $avecSession = new Csrf(new InMemorySession());
    $avecSession->token();
    $perime = new VerifyCsrfToken($avecSession, new InMemorySession());
    $reponsePerimee = $perime->handle(
        Request::create('POST', '/connexion', [], [Csrf::FIELD => str_repeat('b', 64)]),
        $next,
    );

    $test->same(
        'jeton périmé : retour au formulaire, sans alarmer sur les cookies',
        '/connexion',
        $reponsePerimee->headers()['location'] ?? '',
    );

    $test->throws(
        'POST avec jeton erroné est bloqué',
        HttpException::class,
        static fn () => $middleware->handle(
            Request::create('POST', '/', [], [Csrf::FIELD => str_repeat('a', 64)]),
            $next,
        ),
    );

    $test->same(
        'API interne du tracker exemptée (clé serveur à serveur)',
        'passé',
        $middleware->handle(Request::create('POST', '/api/internal/users/verify'), $next)->content(),
    );
};
