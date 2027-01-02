<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Quels torrents de musique attendent une pochette : ceux qui sont en ligne,
 * dans la catégorie Musique (ou une sous-catégorie), sans aucune image et pas
 * essayés récemment.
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
        $test->suite('Pochettes de musique : sélection (ignoré — base injoignable)');

        return;
    }

    $test->suite('Pochettes de musique : sélection');

    $musique = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'musique'");
    $films = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'films'");

    if ($musique === 0 || $films === 0) {
        $test->assert('catégories de base absentes : test ignoré', true);

        return;
    }

    $repository = new TorrentScreenshotRepository($connection);
    $name = 'mc_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $name,
            'c' => UserRepository::canonicalize($name),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);

    $insert = static function (string $etiquette, int $categorie, string $statut) use ($connection, $userId, $name): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, :statut)',
            ['cat' => $categorie, 'user' => $userId, 'titre' => $name . ' ' . $etiquette, 'hash' => bin2hex(random_bytes(20)), 'statut' => $statut],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
    };

    $ids = [
        'attend' => $insert('attend', $musique, 'active'),
        'image' => $insert('image', $musique, 'active'),
        'essaye' => $insert('essaye', $musique, 'active'),
        'ancien' => $insert('ancien', $musique, 'active'),
        'film' => $insert('film', $films, 'active'),
        'attente' => $insert('attente', $musique, 'pending'),
    ];

    try {
        $connection->execute(
            'INSERT INTO `torrent_screenshots` (`torrent_id`, `filename`, `width`, `height`, `position`)
             VALUES (:t, :f, 500, 500, 0)',
            ['t' => $ids['image'], 'f' => bin2hex(random_bytes(16)) . '.webp'],
        );
        $connection->execute('UPDATE `torrents` SET `cover_checked_at` = NOW() WHERE `id` = :id', ['id' => $ids['essaye']]);
        $connection->execute('UPDATE `torrents` SET `cover_checked_at` = NOW() - INTERVAL 30 DAY WHERE `id` = :id', ['id' => $ids['ancien']]);

        $retenus = array_map('intval', array_column($repository->musicWithoutImage(5000), 'id'));
        $est = static fn (string $cle): bool => in_array($ids[$cle], $retenus, true);

        $test->same('musique en ligne sans image : retenue', true, $est('attend'));
        $test->same('déjà une image : écartée', false, $est('image'));
        $test->same('essayée hier : écartée', false, $est('essaye'));
        $test->same('essayée il y a 30 jours : reprise', true, $est('ancien'));
        $test->same('un film : écarté', false, $est('film'));
        $test->same('en attente de validation : écartée', false, $est('attente'));

        $repository->markCoverChecked($ids['attend']);
        $retenus = array_map('intval', array_column($repository->musicWithoutImage(5000), 'id'));
        $test->same('après l\'essai : écartée', false, in_array($ids['attend'], $retenus, true));
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `torrent_screenshots` WHERE `torrent_id` = :id', ['id' => $id]);
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }

        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
