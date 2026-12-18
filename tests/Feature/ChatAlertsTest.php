<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\ChatRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Alertes du chat : nouveaux messages des autres, sans état côté serveur.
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
        $test->suite('Alertes du chat (ignoré — base injoignable)');

        return;
    }

    $test->suite('Alertes du chat');

    $creer = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            ['u' => $nom, 'c' => UserRepository::canonicalize($nom), 'k' => bin2hex(random_bytes(32))],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };
    $nom = 'ca_' . bin2hex(random_bytes(3));
    $moi = $creer($nom);
    $autre = $creer($nom . 'x');
    $salon = (int) $connection->scalar('SELECT `id` FROM `chat_channels` ORDER BY `id` LIMIT 1');
    $poser = static function (int $user, string $texte) use ($connection, $salon): int {
        $connection->execute(
            'INSERT INTO `chat_messages` (`channel_id`, `user_id`, `content`) VALUES (:s, :u, :c)',
            ['s' => $salon, 'u' => $user, 'c' => $texte],
        );

        return $connection->lastInsertId();
    };

    try {
        $repo = new ChatRepository($connection);
        $base = $repo->latestId();
        $poser($moi, 'mon propre message');
        $dernier = $poser($autre, 'besoin d\'aide');
        $poser($moi, 'ma réponse');

        $etat = $repo->othersAfter($moi, $base);
        $test->same('seuls les messages des autres comptent', 1, $etat['count']);
        $test->same('le plus récent des autres', 'besoin d\'aide', $etat['last']['content'] ?? null);
        $test->same('rien de nouveau depuis le dernier', 0, $repo->othersAfter($moi, $repo->latestId())['count']);
        $test->assert('le dernier identifiant avance', $repo->latestId() > $dernier);
    } finally {
        $connection->execute('DELETE FROM `chat_messages` WHERE `user_id` IN (:a, :b)', ['a' => $moi, 'b' => $autre]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $moi, 'b' => $autre]);
    }
};
