<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Filtre « Masquer mes envois » du catalogue : les torrents publiés par le
 * membre disparaissent de la liste et du décompte, ceux des autres restent.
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
        $test->suite('Catalogue : masquer mes envois (ignoré — base injoignable)');

        return;
    }

    $test->suite('Catalogue : masquer mes envois');

    $torrents = $container->make(TorrentRepository::class);
    $series = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'series'");

    $membre = static function (string $prefixe) use ($connection): int {
        $nom = $prefixe . '_' . bin2hex(random_bytes(3));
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

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };

    $poser = static function (int $auteur, string $titre) use ($connection, $series): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'active\')',
            ['cat' => $series, 'user' => $auteur, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20))],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
    };

    $moi = $membre('hid_a');
    $autre = $membre('hid_b');

    try {
        $mien = $poser($moi, 'Masquer.Mes.Envois.Test.A.S01.1080p');
        $sien = $poser($autre, 'Masquer.Mes.Envois.Test.B.S01.1080p');

        $ids = static fn (array $items): array => array_map(static fn (array $i): int => (int) $i['id'], $items);
        $tous = $torrents->paginate(10000, 0);
        $test->same('sans filtre : les deux torrents sont listés', [true, true], [in_array($mien, $ids($tous), true), in_array($sien, $ids($tous), true)]);

        $sans = $torrents->paginate(10000, 0, '', null, false, 'recent', [], 0, false, [], false, ['exclude_uploader_id' => $moi]);
        $test->same('filtre actif : mon torrent disparaît', false, in_array($mien, $ids($sans), true));
        $test->same('filtre actif : celui des autres reste', true, in_array($sien, $ids($sans), true));

        $avant = $torrents->countList();
        $apres = $torrents->countList('', null, false, false, [], false, ['exclude_uploader_id' => $moi]);
        $test->same('le décompte suit le filtre : un torrent de moins', 1, $avant - $apres);
    } finally {
        foreach ([$moi, $autre] as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $id]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $id]);
        }
    }
};
