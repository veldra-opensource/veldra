<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Rattrapage TMDB : une publication sans résultat ne bloque pas le lot.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);
    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();
    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Rattrapage TMDB (ignoré — base injoignable)');

        return;
    }

    $test->suite('Rattrapage TMDB : lot non bloqué');

    $name = 'tb_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        ['u' => $name, 'c' => UserRepository::canonicalize($name), 'k' => bin2hex(random_bytes(32))],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $ids = [];

    try {
        foreach (['a', 'b', 'c'] as $titre) {
            $connection->execute(
                'INSERT INTO `torrents`
                    (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                     `size_bytes`, `file_count`, `status`)
                 VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :user, :titre, :hash,
                         \'x\', \'<p>x</p>\', 1, 1, \'active\')',
                ['user' => $userId, 'titre' => $name . $titre, 'hash' => bin2hex(random_bytes(20))],
            );
            $ids[] = (int) $connection->lastInsertId();
        }

        $torrents = new TorrentRepository($connection);
        $mien = static fn (array $lignes): array => array_values(array_intersect(
            array_map('intval', array_column($lignes, 'id')),
            $ids,
        ));

        $premiers = $mien($torrents->activeWithoutTmdb(100));
        $test->same('jamais examinées : toutes reprises', 3, count($premiers));

        $torrents->markTmdbChecked($ids[2]);
        $torrents->markTmdbChecked($ids[1]);
        $apres = $mien($torrents->activeWithoutTmdb(100));
        $test->same('examinées sans résultat : mises de côté', [$ids[0]], $apres);

        $connection->execute(
            'UPDATE `torrents` SET `tmdb_checked_at` = NOW() - INTERVAL 31 DAY WHERE `id` = :id',
            ['id' => $ids[2]],
        );
        $test->assert('après le délai : reprise', in_array($ids[2], $mien($torrents->activeWithoutTmdb(100)), true));

        // Genres : seules les publications avec fiche et sans genre reviennent.
        $groupe = (int) $connection->scalar(
            "SELECT g.`id` FROM `torrent_attribute_groups` g WHERE g.`slug` = 'genre' ORDER BY g.`id` LIMIT 1",
        );

        if ($groupe > 0) {
            $categorie = (int) $connection->scalar('SELECT `category_id` FROM `torrent_attribute_groups` WHERE `id` = :g', ['g' => $groupe]);
            $valeur = (int) $connection->scalar('SELECT `id` FROM `torrent_attribute_values` WHERE `group_id` = :g ORDER BY `id` LIMIT 1', ['g' => $groupe]);
            $connection->execute(
                'UPDATE `torrents` SET `category_id` = :c, `tmdb_id` = 1 WHERE `id` IN (:a, :b)',
                ['c' => $categorie, 'a' => $ids[0], 'b' => $ids[1]],
            );
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $ids[1], 'v' => $valeur]);

            $sans = $mien($torrents->activeWithTmdbWithoutGenre(500));
            $test->same('genres : sans genre repris, avec genre laissé', [$ids[0]], $sans);

            $torrents->markTmdbChecked($ids[0], 'genres');
            $test->same('genres : examiné sans résultat mis de côté', [], $mien($torrents->activeWithTmdbWithoutGenre(500)));
        }
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
