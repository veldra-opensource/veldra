<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentSeedReminderRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\PendingQueueService;
use AtlasTorrent\Services\Torrent\SeedVerificationService;
use AtlasTorrent\Services\TrackerClient;

require_once __DIR__ . '/../Unit/HitAndRunSeedProgressTest.php';

/**
 * File de validation : les publications dont l'auteur seede passent en tête,
 * puis l'état inconnu, puis l'absence de seed ; l'ancienneté départage.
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
        $test->suite('File de validation triée par seed (ignoré — base injoignable)');

        return;
    }

    $test->suite('File de validation triée par seed');

    $name = 'fq_' . bin2hex(random_bytes(3));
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

    // Du plus ancien au plus récent : sans seed, inconnu, en seed, en seed.
    $ids = [];

    foreach (['sans', 'inconnu', 'seed-ancien', 'seed-recent'] as $i => $etiquette) {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`, `created_at`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'pending\',
                     NOW() - INTERVAL :age HOUR)',
            [
                'cat' => $categorieId,
                'user' => $userId,
                'titre' => $name . ' ' . $etiquette,
                'hash' => bin2hex(random_bytes(20)),
                'age' => 10 - $i,
            ],
        );
        $ids[$etiquette] = (int) $connection->scalar(
            'SELECT `id` FROM `torrents` WHERE `title` = :t',
            ['t' => $name . ' ' . $etiquette],
        );
    }

    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');
    $base = 'https://tracker.test/api/internal/torrents/';
    $reponse = static fn (bool $seeding): array => ['ok' => true, 'status' => 200, 'body' => json_encode(['seeding' => $seeding])];

    $http = new RoutedFakeHttpClient([
        $base . $ids['sans'] . '/seeded-by/' . $userId => $reponse(false),
        $base . $ids['seed-ancien'] . '/seeded-by/' . $userId => $reponse(true),
        $base . $ids['seed-recent'] . '/seeded-by/' . $userId => $reponse(true),
        // « inconnu » : pas de route, le faux tracker répond 404.
    ]);

    $queue = new PendingQueueService(
        new TorrentPublishRepository($connection),
        new SeedVerificationService(new TrackerClient($config, $http, $logger)),
        new TorrentSeedReminderRepository($connection),
        new \AtlasTorrent\Repositories\TorrentReleaseTagsRepository($connection),
    );

    try {
        $publications = new TorrentPublishRepository($connection);
        $test->same('compteur de mes publications en attente', 4, $publications->countOwnPending($userId));
        $test->same('un compte différent ne voit pas mes publications', 0, $publications->countOwnPending(0));
        $ownIds = array_map('intval', array_column($publications->ownUnpublished($userId), 'id'));
        sort($ownIds);
        $expectedIds = array_values($ids);
        sort($expectedIds);
        $test->same('seulement mes envois dans le suivi', $expectedIds, $ownIds);
        $file = $queue->page(1, 500);
        $ordre = array_values(array_filter(
            array_map(static fn (array $item): int => (int) $item['id'], $file['items']),
            static fn (int $id): bool => in_array($id, $ids, true),
        ));

        $test->same(
            'en seed d\'abord (du plus ancien), puis inconnu, puis sans seed',
            [$ids['seed-ancien'], $ids['seed-recent'], $ids['inconnu'], $ids['sans']],
            $ordre,
        );
        $test->same('badge en seed', SeedVerificationService::SEEDE, $file['seeds'][$ids['seed-ancien']] ?? null);
        $test->same('badge sans seed', SeedVerificationService::NON_SEEDE, $file['seeds'][$ids['sans']] ?? null);
        $test->same('badge inconnu', SeedVerificationService::INCONNU, $file['seeds'][$ids['inconnu']] ?? null);
        $test->same('lecture du tracker groupée', 1, $http->batches);

        $petite = $queue->page(1, 1);
        $test->same('page de 1 : la première publication en seed', $ids['seed-ancien'], (int) $petite['items'][0]['id']);
        // Les 505 anciens envois repoussent les quatre premiers au-delà du lot de 500.
        for ($i = 0; $i < 505; ++$i) {
            $connection->execute(
                "INSERT INTO torrents (category_id,uploader_id,title,info_hash,description,description_rendered,size_bytes,file_count,status,created_at)
                 VALUES (:cat,:user,:title,:hash,'x','<p>x</p>',1,1,'pending',NOW() - INTERVAL 20 HOUR)",
                ['cat' => $categorieId, 'user' => $userId, 'title' => $name . ' ancien ' . $i, 'hash' => bin2hex(random_bytes(20))],
            );
        }
        $large = $queue->page(1, 2);
        $test->same('les torrents en seed après la 500e position arrivent en tête',
            [$ids['seed-ancien'], $ids['seed-recent']], array_map('intval', array_column($large['items'], 'id')));
        $test->assert('compteurs sur la totalité de la file', $large['total'] >= 509
            && array_sum($large['seedCounts']) === $large['total'] && $large['seedCounts']['seed'] >= 2);
        $ready = $queue->page(1, 1, 'seed');
        $test->same('filtre seed : première page', $ids['seed-ancien'], (int) $ready['items'][0]['id']);
        $test->same('filtre seed : seconde page', $ids['seed-recent'], (int) $queue->page(2, 1, 'seed')['items'][0]['id']);
        $test->same('filtre seed : compte global inchangé', $large['seedCounts'], $ready['seedCounts']);
        $test->same('filtre sans seed : publication concernée', $ids['sans'], (int) $queue->page(1, 1, 'no_seed')['items'][0]['id']);
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
