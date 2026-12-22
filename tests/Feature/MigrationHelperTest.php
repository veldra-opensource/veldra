<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigrationHelperService;

/**
 * Délégation du suivi de reprise : seuls un compte existant, autre que le
 * membre, peut être désigné ; l'accès se retire aussi vite qu'il s'accorde.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Délégation du suivi de reprise (ignoré — base injoignable)');

        return;
    }

    $test->suite('Délégation du suivi de reprise');

    $s = bin2hex(random_bytes(3));
    $creer = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };
    $membre = $creer("fh_m_{$s}");
    $aidant = $creer("fh_a_{$s}");

    try {
        $service = $container->make(MigrationHelperService::class);

        $test->same('sans désignation : pas d\'accès', false, $service->canHelp($membre, $aidant));
        $test->same('compte inconnu : refusé', MigrationHelperService::INVALID, $service->change($membre, "inconnu_{$s}", 'grant'));
        $test->same('soi-même : refusé', MigrationHelperService::INVALID, $service->change($membre, "fh_m_{$s}", 'grant'));
        $test->same('action inconnue : refusée', MigrationHelperService::INVALID, $service->change($membre, "fh_a_{$s}", 'autre'));
        $test->same('désignation acceptée', MigrationHelperService::GRANTED, $service->change($membre, "fh_a_{$s}", 'grant'));
        $test->same('l\'aidant a accès', true, $service->canHelp($membre, $aidant));
        $test->same('aucun droit réciproque', false, $service->canHelp($aidant, $membre));
        $test->same('lot vide : compteurs à zéro', ['total' => 0, 'remaining' => 0, 'failed' => 0], $service->progress($membre));
        $test->same('retrait accepté', MigrationHelperService::REVOKED, $service->change($membre, "fh_a_{$s}", 'revoke'));
        $test->same('l\'accès est retiré aussitôt', false, $service->canHelp($membre, $aidant));
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $membre, 'b' => $aidant]);
    }
};
