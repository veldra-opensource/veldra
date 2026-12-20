<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\AnnouncementRepository;
use AtlasTorrent\Repositories\ContentRequestRepository;
use AtlasTorrent\Repositories\ForumTopicRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationTargetChecker;

/**
 * Notification dont le contenu a disparu : détecté avant la redirection (plus de 404).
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
        $test->suite('Notification vers un contenu supprimé (ignoré — base injoignable)');

        return;
    }

    $test->suite('Notification vers un contenu supprimé');

    $name = 'nt_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        ['u' => $name, 'c' => UserRepository::canonicalize($name), 'k' => bin2hex(random_bytes(32))],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
             `size_bytes`, `file_count`, `status`, `published_at`)
         VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :user, :titre, :hash,
                 \'x\', \'<p>x</p>\', 1, 1, \'active\', NOW())',
        ['user' => $userId, 'titre' => $name, 'hash' => bin2hex(random_bytes(20))],
    );
    $id = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $name]);

    $checker = new NotificationTargetChecker(
        new TorrentRepository($connection),
        new ContentRequestRepository($connection),
        new ForumTopicRepository($connection),
        new AnnouncementRepository($connection),
    );
    $absent = 2000000000;

    try {
        $test->assert('torrent existant : on y va', !$checker->isGone('/torrents/' . $id));
        $test->assert('torrent existant avec ancre : on y va', !$checker->isGone('/torrents/' . $id . '#commentaire-4'));
        $test->assert('torrent existant avec page : on y va', !$checker->isGone('/torrents/' . $id . '?page=2'));

        $connection->execute("UPDATE `torrents` SET `status` = 'removed' WHERE `id` = :id", ['id' => $id]);
        $test->assert('torrent retiré : détecté', $checker->isGone('/torrents/' . $id));

        $test->assert('torrent inconnu : détecté', $checker->isGone('/torrents/' . $absent));
        $test->assert('demande inconnue : détectée', $checker->isGone('/demandes/' . $absent));
        $test->assert('sujet de forum inconnu : détecté', $checker->isGone('/forum/sujets/' . $absent . '?page=3'));
        $test->assert('annonce inconnue : détectée', $checker->isGone('/annonces/' . $absent));

        $test->assert('page fixe : jamais bloquée', !$checker->isGone('/tableau-de-bord'));
        $test->assert('réglages : jamais bloqués', !$checker->isGone('/parametres/hit-and-run'));
        $test->assert('envois : jamais bloqués', !$checker->isGone('/upload#mes-envois'));
        $test->assert('lien non reconnu : jamais bloqué', !$checker->isGone('/torrents/' . $absent . '/modifier'));
        $test->assert('lien vide : jamais bloqué', !$checker->isGone(''));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
