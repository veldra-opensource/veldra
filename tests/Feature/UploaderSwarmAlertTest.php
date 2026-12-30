<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\UploaderSwarmAlert;

/**
 * Alerte « essaim éteint » envoyée à l'auteur : texte, et une seule
 * notification par auteur quel que soit le nombre de torrents touchés.
 */
return static function (TestRunner $test): void {
    $test->suite('Alerte auteur : texte');

    $un = UploaderSwarmAlert::message([['id' => 7, 'title' => 'Mon.Film.2020.MULTi.1080p.BluRay.x264']]);
    $test->same('un torrent : il est nommé', true, str_contains($un, 'Mon.Film.2020'));
    $test->same('un torrent : on dit quoi faire', true, str_contains($un, 'Relancez votre client'));

    $trois = UploaderSwarmAlert::message([
        ['id' => 1, 'title' => 'A'],
        ['id' => 2, 'title' => 'B'],
        ['id' => 3, 'title' => 'C'],
    ]);
    $test->same('plusieurs : le nombre est donné', true, str_contains($trois, '3 de vos publications'));

    $long = UploaderSwarmAlert::message([['id' => 9, 'title' => str_repeat('Titre très long ', 40)]]);
    $test->same('un titre énorme reste dans la limite d\'une notification', true, mb_strlen($long) <= 190);

    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Alerte auteur : envoi (ignoré — base injoignable)');

        return;
    }

    $test->suite('Alerte auteur : envoi');

    $nom = 'swarmalert_' . bin2hex(random_bytes(3));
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
        $alerte = $container->make(UploaderSwarmAlert::class);
        $prevenus = $alerte->send([$id => [
            ['id' => 101, 'title' => 'Un'],
            ['id' => 102, 'title' => 'Deux'],
            ['id' => 103, 'title' => 'Trois'],
        ]]);

        $test->same('un auteur prévenu', 1, $prevenus);
        $test->same('une seule notification pour trois torrents', 1, (int) $connection->scalar(
            'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.swarm_dead\'',
            ['id' => $id],
        ));
        $test->same('la notification groupée ouvre la liste sans seedeur', '/mes-envois?filtre=sans-seedeur', (string) $connection->scalar(
            'SELECT `url` FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.swarm_dead\'',
            ['id' => $id],
        ));
        $test->same('aucun auteur, aucune notification', 0, $alerte->send([]));
    } finally {
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $id]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
    }
};
