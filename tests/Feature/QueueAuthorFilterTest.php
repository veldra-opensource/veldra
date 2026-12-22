<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\PendingQueueService;

/**
 * Filtre par auteur de la file de validation : un seul auteur à l'écran,
 * compteurs compris, pour ne jamais valider la publication d'un autre.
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
        $test->suite('File de validation : filtre par auteur (ignoré — base injoignable)');

        return;
    }

    $test->suite('File de validation : filtre par auteur');

    $creer = static function () use ($connection): array {
        $nom = 'Fa_' . bin2hex(random_bytes(3));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return [(int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]), $nom];
    };
    [$idA, $nomA] = $creer();
    [$idB, $nomB] = $creer();

    $poser = static function (int $auteur, string $titre) use ($connection): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'pending\')',
            ['u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20))],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
    };

    try {
        $s = bin2hex(random_bytes(3));
        $a1 = $poser($idA, "Film.A1.{$s}.2019.1080p.WEB-DL-GRP");
        $a2 = $poser($idA, "Film.A2.{$s}.2019.1080p.WEB-DL-GRP");
        $b1 = $poser($idB, "Film.B1.{$s}.2019.1080p.WEB-DL-GRP");

        $file = $container->make(PendingQueueService::class);
        $ids = static fn (array $page): array => array_map(static fn (array $i): int => (int) $i['id'], $page['items']);

        $pageA = $file->page(1, 500, '', $nomA);
        $test->same('seules les publications de A sont listées', [$a1, $a2], array_values(array_intersect($ids($pageA), [$a1, $a2, $b1])));
        $test->assert('celle de B est absente', !in_array($b1, $ids($pageA), true));
        $test->same('le total ne compte que A', 2, $pageA['total']);
        $test->same('l\'auteur filtré est rendu en minuscules', strtolower($nomA), $pageA['author']);

        $pageB = $file->page(1, 500, '', strtoupper($nomB));
        $test->same('la casse du pseudo ne compte pas', [$b1], array_values(array_intersect($ids($pageB), [$a1, $a2, $b1])));

        $toutes = $file->page(1, 500);
        $test->assert('sans filtre, tout le monde est listé', count(array_intersect($ids($toutes), [$a1, $a2, $b1])) === 3);

        $test->same('un pseudo inconnu ne liste rien', 0, $file->page(1, 500, '', 'personne_' . $s)['total']);
        $noms = array_column($file->page(1, 500)['authors'], 'username');
        $test->assert('les auteurs en attente sont proposés au filtre', in_array($nomA, $noms, true) && in_array($nomB, $noms, true));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $idA, 'b' => $idB]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $idA, 'b' => $idB]);
    }
};
