<?php

declare(strict_types=1);

use AtlasTorrent\Core\Routing\Router;
use AtlasTorrent\Middleware\RequireAuthentication;
use AtlasTorrent\Middleware\RequirePermission;

/**
 * Aucune page d'administration ou de modération sans garde de permission.
 *
 * Le verrou global ne fait que demander un compte connecté : une route ajoutée
 * par erreur hors d'un groupe gardé serait ouverte à tout membre. Ce test lit
 * les routes réelles et échoue à sa place.
 */
return static function (TestRunner $test): void {
    $test->suite('Routes du staff → garde de permission');

    $router = new Router();
    (static function (Router $router): void {
        require dirname(__DIR__, 2) . '/routes/web.php';
    })($router);

    // Exceptions voulues : la saisie du code 2FA (sinon un admin ne pourrait
    // jamais passer la vérification) et l'accueil de la modération, qui n'a
    // pas de permission propre : il liste les modules permis au membre et
    // répond 403 s'il n'en a aucun (ModerationController::index).
    $ouvertes = ['/administration/verifier', '/moderation'];

    $gardees = 0;
    $sansGarde = [];

    foreach ($router->routes() as $route) {
        $uri = $route->uri();

        if (!str_starts_with($uri, '/administration') && !str_starts_with($uri, '/moderation')) {
            continue;
        }

        if (in_array($uri, $ouvertes, true)) {
            continue;
        }

        $garde = false;
        foreach ($route->middleware() as $middleware) {
            if ($middleware !== RequireAuthentication::class
                && is_a($middleware, RequirePermission::class, true)) {
                $garde = true;
                break;
            }
        }

        if ($garde) {
            $gardees++;
        } else {
            $sansGarde[] = implode('|', $route->methods()) . ' ' . $uri;
        }
    }

    $test->same('des routes du staff ont été analysées', true, $gardees > 50);
    $test->same('aucune route du staff sans permission : ' . implode(', ', $sansGarde), [], $sansGarde);
};
