<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PreferenceService;

/**
 * Préférence « Masquer mes envois » : absente par défaut, retenue après un
 * choix ; seule la valeur 1 l'active.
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
        $test->suite('Préférence « masquer mes envois » (ignoré — base injoignable)');

        return;
    }

    $test->suite('Préférence « masquer mes envois »');

    $preferences = $container->make(PreferenceService::class);
    $nom = 'hideown_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $nom,
            'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $id = (int) $connection->scalar(
        'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
        ['c' => UserRepository::canonicalize($nom)],
    );

    try {
        $cle = 'display.hide_own_uploads';

        $test->assert('désactivée par défaut', $preferences->enabled($id, $cle) === false);

        $preferences->set($id, $cle, '1');
        $test->assert('retenue après activation', $preferences->enabled($id, $cle) === true);

        $preferences->set($id, $cle, '0');
        $test->assert('retenue après désactivation', $preferences->enabled($id, $cle) === false);

        $preferences->set($id, $cle, 'peut-être');
        $test->assert('une valeur autre que 1 n\'active pas le réglage', $preferences->enabled($id, $cle) === false);
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
    }
};
