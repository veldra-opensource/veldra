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
 * Vitrines de l'accueil : un torrent sans seeder en est masqué, puis revient.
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
        $test->suite('Accueil sans torrents morts (ignoré — base injoignable)');

        return;
    }

    $test->suite('Accueil sans torrents morts');

    $name = 'hs_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        ['u' => $name, 'c' => UserRepository::canonicalize($name), 'k' => bin2hex(random_bytes(32))],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
             `size_bytes`, `file_count`, `status`, `is_exclusive`, `published_at`)
         VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :user, :titre, :hash,
                 \'x\', \'<p>x</p>\', 1, 1, \'active\', 1, NOW() + INTERVAL 1 DAY)',
        ['user' => $userId, 'titre' => $name, 'hash' => bin2hex(random_bytes(20))],
    );
    $id = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $name]);
    $torrents = new TorrentRepository($connection);
    $voit = static fn (array $items): bool => in_array($id, array_map('intval', array_column($items, 'id')), true);

    try {
        $test->assert('sans seeder : absent des sorties', !$voit($torrents->latest(5, seededOnly: true)));
        $test->assert('sans seeder : absent des exclusivités', !$voit($torrents->exclusives(5, seededOnly: true)));
        $test->assert('hors accueil : toujours listé', $voit($torrents->latest(5)));
        $torrents->updateTrackerStats($id, 1, 0, 0);
        $test->assert('de nouveau en seed : revient dans les sorties', $voit($torrents->latest(5, seededOnly: true)));
        $test->assert('de nouveau en seed : revient dans les exclusivités', $voit($torrents->exclusives(5, seededOnly: true)));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
