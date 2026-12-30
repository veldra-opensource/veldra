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
 * Suggestions de titre de la barre de recherche : « c'est la famille » doit
 * retrouver « C.Est.La.Famille.S08E01… ».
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
        $test->suite('Suggestions de titre (ignoré — base injoignable)');

        return;
    }

    $test->suite('Suggestions de titre');

    $nom = 'ts_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        ['u' => $nom, 'c' => UserRepository::canonicalize($nom), 'k' => bin2hex(random_bytes(32))],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);

    $ajouter = static function (string $titre, string $statut) use ($connection, $userId): void {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :user, :titre, :hash,
                     \'x\', \'<p>x</p>\', 1, 1, :statut)',
            ['user' => $userId, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)), 'statut' => $statut],
        );
    };
    $repo = new TorrentRepository($connection);
    $titres = static fn (array $lignes): array => array_column($lignes, 'title');

    try {
        $ajouter('Zqx.Est.La.Famille.S08E01.VOF.1080p-TEST', 'active');
        $ajouter('Zqx.Bad.Monkey.S01E01.MULTi.1080p-TEST', 'active');
        $ajouter('Zqx.Est.La.Famille.S08E02.VOF.1080p-TEST', 'pending');

        $test->same(
            "suggestions : « zqx est la famille » retrouve les points",
            ['Zqx.Est.La.Famille.S08E01.VOF.1080p-TEST'],
            $titres($repo->suggestTitles("zqx est la famille", 10)),
        );
        $test->same(
            'suggestions : apostrophe et casse',
            ['Zqx.Est.La.Famille.S08E01.VOF.1080p-TEST'],
            $titres($repo->suggestTitles("ZQX c'est la FAMILLE", 10)),
        );
        $test->same('suggestions : un mot absent écarte le titre', [], $titres($repo->suggestTitles('zqx famille monkey', 10)));
        $test->same('suggestions : jamais un envoi en attente', 1, count($repo->suggestTitles('zqx famille', 10)));
        $test->same('suggestions : rien de cherchable, rien de renvoyé', [], $repo->suggestTitles("' %", 10));
        $test->same(
            'autocomplétion staff : mêmes règles',
            ['Zqx.Est.La.Famille.S08E01.VOF.1080p-TEST'],
            $titres($repo->searchActiveByTitle("zqx c'est la famille", 8)),
        );
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
