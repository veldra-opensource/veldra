<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Routing\Router;
use AtlasTorrent\Middleware\RequirePermission;

/**
 * Les permissions qui ouvrent les pages du staff ne sont détenues, par défaut,
 * que par des rôles du staff.
 *
 * Le test lit les vraies routes de /administration et /moderation, en
 * déduit les permissions exigées, puis vérifie les rôles tels que les
 * migrations les créent : un membre, un uploader ou un super-uploader ne doit
 * jamais en recevoir une. Les réglages faits ensuite depuis l'administration
 * ne sont pas couverts (ils n'existent pas dans la base de test).
 */
return static function (TestRunner $test): void {
    /** Niveau le plus haut parmi les rôles hors staff (super-uploader). */
    $niveauMaxHorsStaff = 6;

    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `role_permissions`');
    } catch (DatabaseException) {
        $test->suite('Permissions du staff (ignorée — base absente)');

        return;
    }

    $test->suite('Permissions du staff : réservées aux rôles du staff');

    $router = new Router();
    (static function (Router $router): void {
        require dirname(__DIR__, 2) . '/routes/web.php';
    })($router);

    $exigees = [];
    foreach ($router->routes() as $route) {
        $uri = $route->uri();
        if (!str_starts_with($uri, '/administration') && !str_starts_with($uri, '/moderation')) {
            continue;
        }

        foreach ($route->middleware() as $middleware) {
            $classe = new ReflectionClass($middleware);
            if (!$classe->isSubclassOf(RequirePermission::class) || $classe->isAbstract()) {
                continue;
            }

            $methode = new ReflectionMethod($middleware, 'permission');
            $exigees[(string) $methode->invoke($classe->newInstanceWithoutConstructor())] = true;
        }
    }
    $exigees = array_keys($exigees);
    sort($exigees);

    $test->same('des permissions du staff ont été relevées', true, count($exigees) >= 15);

    $marques = implode(',', array_fill(0, count($exigees), '?'));

    $existantes = array_map(
        static fn (array $ligne): string => (string) $ligne['name'],
        $connection->select("SELECT `name` FROM `permissions` WHERE `name` IN ($marques)", $exigees),
    );
    $inconnues = array_values(array_diff($exigees, $existantes));
    $test->same('toute permission exigée existe : ' . implode(', ', $inconnues), [], $inconnues);

    $fuites = array_map(
        static fn (array $ligne): string => $ligne['role'] . ' → ' . $ligne['permission'],
        $connection->select(
            "SELECT r.`name` AS role, p.`name` AS permission
             FROM `role_permissions` rp
             JOIN `roles` r ON r.`id` = rp.`role_id`
             JOIN `permissions` p ON p.`id` = rp.`permission_id`
             WHERE r.`level` <= ? AND p.`name` IN ($marques)
             ORDER BY r.`name`, p.`name`",
            [$niveauMaxHorsStaff, ...$exigees],
        ),
    );
    $test->same('aucun rôle hors staff ne les détient : ' . implode(', ', $fuites), [], $fuites);

    $admin = array_map(
        static fn (array $ligne): string => (string) $ligne['name'],
        $connection->select(
            'SELECT p.`name` FROM `role_permissions` rp
             JOIN `roles` r ON r.`id` = rp.`role_id`
             JOIN `permissions` p ON p.`id` = rp.`permission_id`
             WHERE r.`name` = ?',
            ['administrator'],
        ),
    );
    $test->same('un administrateur peut entrer dans l\'administration', true, in_array('admin.access', $admin, true));
    $test->same('un administrateur règle le site', true, in_array('admin.settings', $admin, true));
};
