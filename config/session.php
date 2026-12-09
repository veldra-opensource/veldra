<?php

declare(strict_types=1);

use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Session\Session;

// Une ancienne configuration SESSION_SECURE=false ne doit jamais désactiver
// les cookies sécurisés d'un déploiement public HTTPS, notamment derrière un proxy.

/**
 * Sessions : nom du cookie, durée, portée et drapeaux de sécurité. `secure`
 * et `samesite` sont ce qui empêche le cookie de fuiter hors du site.
 */
return [
    'name' => Env::get('SESSION_NAME', 'atlas_session'),

    // Expiration après inactivité, en secondes. Douze heures : à deux heures,
    // un membre qui passait deux fois dans la journée était déconnecté à
    // chaque fois et croyait à une panne — « ma session a expiré » est le
    // signalement le plus fréquent depuis l'ouverture. La case « Rester
    // connecté », elle, reste décochée par défaut et relève du choix du
    // membre.
    'lifetime' => (int) Env::get('SESSION_LIFETIME', 43200),

    // Seul un environnement de développement HTTP peut explicitement le désactiver.
    'secure' => Session::secureCookie((string) Env::get('APP_ENV', 'production'), (string) Env::get('APP_URL', ''), (bool) Env::get('SESSION_SECURE', true)),
    // « Lax » et non « Strict » : avec Strict, le navigateur ne joint pas le
    // cookie quand le membre arrive par un lien venu d'ailleurs — un message
    // de la page Facebook du site, par exemple. Le site le voit alors
    // anonyme, annonce une session expirée et lui redemande ses
    // identifiants, alors que sa session est bien vivante. Lax joint le
    // cookie sur une navigation ordinaire (GET de premier niveau) et continue
    // de le retenir sur toute requête mutante venue d'un autre site, ce
    // contre quoi protège de toute façon le jeton CSRF, qui lui est exigé
    // partout (VerifyCsrfToken).
    'samesite' => Env::get('SESSION_SAMESITE', 'Lax'),
    'path' => '/',
    'domain' => '',
];
