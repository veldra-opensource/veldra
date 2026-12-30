<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\OwnUploadsRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Mes envois : tous les torrents d'un membre, tous états, paginés, avec
 * recherche par titre et filtre « sans seedeur».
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
    $repo = new OwnUploadsRepository($connection);

    try {
        $ajouter($userId, 'a', 'active');
        $ajouter($userId, 'b', 'pending');
        $ajouter($userId, 'c', 'removed');
        $ajouter($autreId, 'd', 'active');

        $test->assert('compte tous les états, pas ceux des autres', $repo->count($userId) === 3);
        $test->assert('liste les trois envois', count($repo->paginate($userId, 25, 0)) === 3);
        $test->assert('pagination : 2 par page', count($repo->paginate($userId, 2, 0)) === 2);
        $test->assert('pagination : page 2', count($repo->paginate($userId, 2, 2)) === 1);
        $titre = static fn (string $q, bool $sans = false): array => array_column($repo->paginate($userId, 25, 0, $q, $sans), 'title');

        $ajouter($userId, 'C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC', 'active');
        $ajouter($userId, 'Bad.Monkey.S01E01.MULTi.1080p-JTBC', 'active');
        $connection->execute(
            'UPDATE `torrents` SET `seeders` = 2 WHERE `uploader_id` = :u AND `title` LIKE \'Bad.Monkey%\'',
            ['u' => $userId],
        );

        $test->same("recherche : « c'est la famille » retrouve les points", ['C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC'], $titre("c'est la famille"));
        $test->same('recherche : un seul mot suffit', ['C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC'], $titre('famille'));
        $test->same('recherche : casse ignorée', ['C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC'], $titre('FAMILLE'));
        $test->same('recherche : tous les mots doivent être présents', [], $titre('famille monkey'));
        $test->same('recherche : compte cohérent', 1, $repo->count($userId, 'famille'));
        $test->same('recherche : sans mot utilisable, aucun filtre', 5, $repo->count($userId, '%%'));
        $test->same('sans seedeur : en ligne à zéro seulement', ['a', 'C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC'], array_reverse($titre('', true)));
        $test->same('sans seedeur : compte cohérent', 2, $repo->count($userId, '', true));
        $test->same('sans seedeur et recherche combinés', ['C.Est.La.Famille.S08E01.FRENCH.1080p-JTBC'], $titre('famille', true));
        $test->assert('rien pour un membre sans envoi', $repo->paginate($autreId + 999999, 25, 0) === []);
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $userId, 'b' => $autreId]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $userId, 'b' => $autreId]);
    }
};
