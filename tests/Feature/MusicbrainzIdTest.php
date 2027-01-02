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
 * L'identifiant MusicBrainz d'un album est enregistré à la publication, se
 * corrige à la modification et peut être retiré.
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
        $test->suite('Identifiant MusicBrainz (ignoré — base injoignable)');

        return;
    }

    $test->suite('Identifiant MusicBrainz');

    $publications = new TorrentPublishRepository($connection);
    $name = 'mb_' . bin2hex(random_bytes(3));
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
    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');
    $album = '5b11f4ce-a62d-471e-81fc-a69a8278c7da';
    $id = 0;

    try {
        $id = $publications->create([
            'category_id' => $categorieId, 'uploader_id' => $userId, 'team_id' => null, 'show_uploader' => true,
            'title' => $name, 'info_hash' => bin2hex(random_bytes(20)), 'musicbrainz_id' => $album,
            'description' => 'x', 'description_rendered' => '<p>x</p>',
            'size_bytes' => 1, 'file_count' => 1, 'is_freeleech' => false, 'is_exclusive' => false,
            'is_public' => false, 'announce_urls' => [], 'status' => 'pending',
            'files' => [['path' => 'a', 'size' => 1]],
        ]);

        $lire = static fn (): mixed => $connection->scalar(
            'SELECT `musicbrainz_id` FROM `torrents` WHERE `id` = :id',
            ['id' => $id],
        );

        $test->same('création : identifiant enregistré', $album, $lire());

        $publications->updateMusicbrainzId($id, '11111111-2222-3333-4444-555555555555');
        $test->same('modification : identifiant remplacé', '11111111-2222-3333-4444-555555555555', $lire());

        $publications->updateMusicbrainzId($id, null);
        $test->same('modification : identifiant retiré', null, $lire());
    } finally {
        if ($id > 0) {
            $connection->execute('DELETE FROM `torrent_files` WHERE `torrent_id` = :id', ['id' => $id]);
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }

        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
