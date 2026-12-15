<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TrackerSyncStateRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerReconciliationService;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Le site interroge le tracker et réenregistre les torrents qu'il ne connaît pas.
 *
 * Le tracker est simulé : il « connaît » une liste d'identifiants, répond ok à
 * tout enregistrement, ou reste muet.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Réconciliation du tracker (ignoré — base injoignable)');

        return;
    }

    $test->suite('Réconciliation du tracker');

    $tracker = new class implements HttpClientInterface {
        /** @var list<int> */
        public array $known = [];
        public bool $mute = false;
        /** @var list<int> */
        public array $registered = [];
        /** @var list<list<int>> */
        public array $asked = [];

        public function get(string $url, array $headers = []): array
        {
            if ($this->mute) {
                return ['ok' => false, 'status' => 503, 'body' => ''];
            }

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $ids = array_map('intval', explode(',', (string) ($query['ids'] ?? '')));
            $this->asked[] = $ids;
            $rows = [];

            foreach ($ids as $id) {
                if (in_array($id, $this->known, true)) {
                    $rows[(string) $id] = ['seeders' => 0, 'leechers' => 0, 'completed' => 0];
                }
            }

            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['torrents' => $rows])];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return array_map(fn (string $url): array => $this->get($url, $headers), $urls);
        }

        public function post(string $url, array $payload, array $headers = []): array
        {
            if ($this->mute) {
                return ['ok' => false, 'status' => 503, 'body' => ''];
            }

            $this->registered[] = (int) ($payload['torrent_id'] ?? 0);

            return ['ok' => true, 'status' => 200, 'body' => '{}'];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => true, 'status' => 200, 'body' => '{}'];
        }
    };

    $config = $container->make(Config::class);
    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');
    $logger = new Logger(dirname(__DIR__, 2) . '/storage/logs', 'critical');

    $client = new TrackerClient($config, $tracker, $logger);
    $sync = new TrackerSyncService(
        $client,
        $container->make(UserRepository::class),
        $container->make(\AtlasTorrent\Repositories\UserCredentialRepository::class),
        $container->make(\AtlasTorrent\Repositories\TorrentPublishRepository::class),
        $container->make(TrackerSyncStateRepository::class),
        $logger,
    );
    $service = new TrackerReconciliationService(
        $client,
        $sync,
        $container->make(TrackerSyncStateRepository::class),
        $container->make(SettingRepository::class),
        $logger,
    );

    $username = 'recon_' . bin2hex(random_bytes(4));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
        [
            'u' => $username, 'c' => UserRepository::canonicalize($username),
            'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)), 'r' => 'member',
        ],
    );
    $uploader = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username_canonical` = :c', ['c' => UserRepository::canonicalize($username)]);
    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $poser = static function (string $statut) use ($connection, $uploader, $categorie): int {
        $connection->execute(
            "INSERT INTO `torrents` (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
             VALUES (:cat, :up, 'Reconcile.Test', :hash, 'd', '<p>d</p>', :s)",
            ['cat' => $categorie, 'up' => $uploader, 'hash' => bin2hex(random_bytes(20)), 's' => $statut],
        );

        return $connection->lastInsertId();
    };

    $reglage = $container->make(SettingRepository::class);
    $curseur = $reglage->value('tracker.reconcile_cursor');
    $ids = [];

    try {
        $connus = $poser('active');
        $perdu = $poser('active');
        $attente = $poser('pending');
        $retire = $poser('removed');
        $ids = [$connus, $perdu, $attente, $retire];
        $reglage->upsert('tracker.reconcile_cursor', '0');

        // Le tracker connaît un torrent en ligne, ignore l'autre et l'attente.
        $tracker->known = [$connus];
        $bilan = $service->run();

        $test->assert('au moins les trois torrents vérifiés', $bilan['verifies'] >= 3);
        $test->assert('le tracker a été interrogé', $tracker->asked !== []);
        $test->assert('le torrent perdu est réenregistré', in_array($perdu, $tracker->registered, true));
        $test->assert('la publication en attente est réenregistrée', in_array($attente, $tracker->registered, true));
        $test->assert('le torrent connu n\'est pas renvoyé', !in_array($connus, $tracker->registered, true));
        $test->assert('un torrent retiré n\'est jamais poussé', !in_array($retire, $tracker->registered, true));
        $test->assert('tracker joignable', $bilan['injoignable'] === false);

        // Un tracker muet n'est pas pris pour « aucun torrent connu ».
        $tracker->registered = [];
        $tracker->mute = true;
        $muet = $service->run();
        $test->assert('tracker muet signalé', $muet['injoignable'] === true);
        $test->same('rien n\'est réenregistré quand le tracker est muet', [], $tracker->registered);
        $test->same('rien n\'est compté comme absent', 0, $muet['absents']);
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $uploader]);
        $reglage->upsert('tracker.reconcile_cursor', $curseur ?? '0');
        $config->set('tracker.api.url', '');
        $config->set('tracker.api.key', '');
    }
};
