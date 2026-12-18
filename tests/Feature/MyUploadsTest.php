<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Mes envois : tous les torrents d'un membre, tous états, paginés.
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
        $test->suite('Mes envois (ignoré — base injoignable)');

        return;
    }

    $test->suite('Mes envois');

    $name = 'me_' . bin2hex(random_bytes(3));
    $creer = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            ['u' => $nom, 'c' => UserRepository::canonicalize($nom), 'k' => bin2hex(random_bytes(32))],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };
    $userId = $creer($name);
    $autreId = $creer($name . 'x');
    $ajouter = static function (int $user, string $titre, string $statut) use ($connection): void {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :user, :titre, :hash,
                     \'x\', \'<p>x</p>\', 1, 1, :statut)',
            ['user' => $user, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)), 'statut' => $statut],
        );
    };
    $repo = new TorrentPublishRepository($connection);

    try {
        $ajouter($userId, 'a', 'active');
        $ajouter($userId, 'b', 'pending');
        $ajouter($userId, 'c', 'removed');
        $ajouter($autreId, 'd', 'active');

        $test->assert('compte tous les états, pas ceux des autres', $repo->countOwn($userId) === 3);
        $test->assert('liste les trois envois', count($repo->paginateOwn($userId, 25, 0)) === 3);
        $test->assert('pagination : 2 par page', count($repo->paginateOwn($userId, 2, 0)) === 2);
        $test->assert('pagination : page 2', count($repo->paginateOwn($userId, 2, 2)) === 1);
        $test->assert('rien pour un membre sans envoi', $repo->paginateOwn($autreId + 999999, 25, 0) === []);
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $userId, 'b' => $autreId]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $userId, 'b' => $autreId]);
    }
};
