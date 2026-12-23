<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRankingRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * « Meilleur uploader » compte l'upload envoyé et le crédit de migration,
 * comme le ratio du membre ; un compte restreint reste exclu.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(`credited_upload`) FROM `users`');
    } catch (DatabaseException) {
        $test->suite('Classement upload et crédit de migration (ignoré — base absente)');

        return;
    }

    $test->suite('Classement upload et crédit de migration');

    $suffixe = bin2hex(random_bytes(4));
    $ids = [];

    $membre = static function (string $nom, int $envoye, int $credit, int $restriction) use ($connection, $suffixe, &$ids): int {
        $pseudo = "{$nom}{$suffixe}";
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`, `uploaded`, `credited_upload`, `restriction_level`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'), :up, :cr, :r)',
            [
                'u' => $pseudo, 'c' => UserRepository::canonicalize($pseudo),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)), 'up' => $envoye, 'cr' => $credit, 'r' => $restriction,
            ],
        );

        return $ids[] = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $pseudo]);
    };

    try {
        $tera = 1_000_000_000_000_000;
        $migre = $membre('migre', 1_000_000, 3 * $tera, 0);
        $local = $membre('local', 2 * $tera, 0, 0);
        $restreint = $membre('restreint', 0, 9 * $tera, 1);

        $classement = array_column((new UserRankingRepository($connection))->ranking('upload', 5), 'id');

        $test->same('le crédit de migration place le membre migré en tête', $migre, (int) $classement[0]);
        $test->same('l\'upload réel compte toujours', $local, (int) $classement[1]);
        $test->assert('un compte restreint reste exclu malgré son crédit', !in_array($restreint, array_map('intval', $classement), true));
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
    }
};
