<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;

require_once __DIR__ . '/../Unit/TrackerClientTest.php';

/**
 * Le service éditeur de tracker, contre la base réelle : l'inscription d'un
 * utilisateur doit déclencher une synchronisation correcte vers le tracker.
 * La suite nettoie ses comptes, elle peut être relancée indéfiniment.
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
        $test->suite('Tracker (ignoré — base injoignable)');

        return;
    }

    $test->suite('Synchronisation vers le tracker');

    $http = new FakeHttpClient();
    $config->set('tracker.api.url', 'https://tracker.veldra.cc');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    $tracker = new TrackerClient($config, $http, $logger);
    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
    $publications = new \AtlasTorrent\Repositories\TorrentPublishRepository($connection);
    $syncState = new \AtlasTorrent\Repositories\TrackerSyncStateRepository($connection);
    $sync = new TrackerSyncService($tracker, $users, $credentials, $publications, $syncState, $logger);

    $roleId = (int) $connection->scalar(
        'SELECT `id` FROM `roles` WHERE `name` = :n',
        ['n' => 'newcomer'],
    );

    // Un compte réel, créé puis synchronisé comme le ferait l'inscription.
    $username = 'synctest_' . bin2hex(random_bytes(4));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, :r)',
        [
            'u' => $username,
            'c' => UserRepository::canonicalize($username),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
            'r' => $roleId,
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username_canonical` = :c', ['c' => UserRepository::canonicalize($username)]);

    $sync->syncUser($userId);

    $test->assert('syncUser a transmis la passkey', isset($http->calls[0]['payload']['users'][0]['passkey']));
    $test->same('syncUser a transmis le bon user_id', $userId, $http->calls[0]['payload']['users'][0]['user_id']);
    $test->assert('syncUser active le compte', $http->calls[0]['payload']['users'][0]['is_active']);
    $test->assert('syncUser autorise le téléchargement', $http->calls[0]['payload']['users'][0]['can_download']);

    // Utilisateur inexistant : rien n'est poussé, aucune exception.
    $before = count($http->calls);
    $sync->syncUser(999999999);
    $test->same('utilisateur inexistant : aucun appel', $before, count($http->calls));

    // Le tracker étant en panne, la synchronisation ne doit pas lever.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $sync->restrictDownload($userId, false);
    $test->assert('échec tracker : aucune exception', true);

    $sync->setActive($userId, false);
    $sync->registerTorrent('ab' . str_repeat('0', 38), 42);
    $sync->removeTorrent(42);
    $test->assert('échec tracker : toutes les actions passent', true);

    // --- Rattrapage complet -------------------------------------------------
    // Le tracker tient sa propre base : perdue, elle refuse toutes les annonces
    // et rien dans le flux normal ne la repeuple, puisque les comptes ne sont
    // poussés qu'à l'inscription. `syncAll` est le seul chemin de retour — il
    // n'existait pas, et son absence s'est déjà payée d'un tracker muet.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];
    $http->calls = [];

    $bilan = $sync->syncAll();

    $test->assert('rattrapage : au moins un compte poussé', $bilan['comptes'] >= 1);
    $test->assert('rattrapage : au moins un appel émis', $http->calls !== []);

    $comptesPousses = [];

    foreach ($http->calls as $appel) {
        foreach ($appel['payload']['users'] ?? [] as $compte) {
            $comptesPousses[] = (int) $compte['user_id'];
        }
    }

    $test->assert(
        'rattrapage : le compte de test fait partie du lot',
        in_array($userId, $comptesPousses, true),
    );

    $test->same(
        'rattrapage : autant de comptes poussés qu\'annoncés',
        $bilan['comptes'],
        count($comptesPousses),
    );

    // --- Restriction poussée au tracker -------------------------------------
    // `restrictDownload()` existait sans qu'aucun appelant ne l'utilise : une
    // restriction de téléchargement s'affichait sur le site et le tracker
    // continuait d'accepter les annonces. La sanction était décorative.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];
    $http->calls = [];

    $sync->restrictDownload($userId, false);

    $dernier = $http->calls[count($http->calls) - 1] ?? [];

    $test->assert(
        'restriction : le tracker est prévenu',
        str_contains((string) ($dernier['url'] ?? ''), '/restrict'),
    );
    $test->same(
        'restriction : le téléchargement est coupé',
        false,
        $dernier['payload']['can_download'] ?? null,
    );

    $sync->restrictDownload($userId, true);
    $test->same(
        'levée : le téléchargement est rendu',
        true,
        $http->calls[count($http->calls) - 1]['payload']['can_download'] ?? null,
    );

    // --- Enregistrement d'un torrent : échec noté, repris, puis confirmé -----
    // L'upload n'essayait qu'une fois et avalait l'échec : un tracker muet à
    // cet instant laissait le torrent inconnu, toutes ses annonces refusées,
    // et ni la réannonce ni la resynchronisation ne le signalaient.
    $categoryId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');
    $creerTorrent = static function (string $statut) use ($connection, $categoryId, $userId): int {
        $connection->execute(
            'INSERT INTO `torrents` (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
             VALUES (:c, :u, :t, :h, :d, :r, :s)',
            [
                'c' => $categoryId,
                'u' => $userId,
                't' => 'debian-13.2.0-amd64-netinst.iso',
                'h' => bin2hex(random_bytes(20)),
                'd' => 'Image d\'installation Debian.',
                'r' => '<p>Image d\'installation Debian.</p>',
                's' => $statut,
            ],
        );

        return $connection->lastInsertId();
    };

    if ($categoryId > 0) {
        $enAttente = $creerTorrent('pending');
        $retire = $creerTorrent('removed');
        $hashEnAttente = (string) $connection->scalar('SELECT `info_hash` FROM `torrents` WHERE `id` = :id', ['id' => $enAttente]);

        $http->next = ['ok' => false, 'status' => 401, 'body' => ''];
        $test->same(
            'torrent : un refus du tracker est rapporté',
            false,
            $sync->registerTorrent($hashEnAttente, $enAttente, false, false),
        );
        $premierEchec = $syncState->unsyncedSince($enAttente);
        $test->assert('torrent : l\'échec est noté sur le torrent', $premierEchec !== null);

        $connection->execute('UPDATE `torrents` SET `tracker_unsynced_since` = NOW() - INTERVAL 1 HOUR WHERE `id` = :id', ['id' => $enAttente]);
        $sync->registerTorrent($hashEnAttente, $enAttente, false, false);
        $test->assert(
            'torrent : la date du premier échec est conservée',
            $syncState->unsyncedSince($enAttente) < (string) date('Y-m-d H:i:s', time() - 1800),
        );

        $sync->registerTorrent(bin2hex(random_bytes(20)), $retire, false, false);
        $test->assert(
            'reprise : un torrent retiré n\'est pas repris',
            !in_array($retire, array_column($syncState->unsynced(1000), 'id'), true),
        );

        // Tracker toujours en panne : la reprise échoue sans rien effacer.
        $bilan = $sync->retryUnsyncedTorrents();
        $test->assert('reprise en panne : échec compté', $bilan['echecs'] >= 1);
        $test->assert('reprise en panne : le torrent reste à reprendre', $syncState->unsyncedSince($enAttente) !== null);

        // Le tracker revient : la tâche planifiée rattrape le torrent en attente.
        $http->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];
        $http->calls = [];
        $message = (new \AtlasTorrent\Tasks\TrackerRetryTask($tracker, $sync))->run();

        $pousse = array_filter(
            $http->calls,
            static fn (array $appel): bool => ($appel['payload']['torrent_id'] ?? null) === $enAttente,
        );
        $test->assert('reprise : le torrent en attente est renvoyé au tracker', $pousse !== []);
        $test->same(
            'reprise : avec son empreinte',
            $hashEnAttente,
            array_values($pousse)[0]['payload']['info_hash'] ?? null,
        );
        $test->same('reprise : le torrent est marqué synchronisé', null, $syncState->unsyncedSince($enAttente));
        $test->assert('reprise : la tâche rend compte', str_contains($message, 'enregistré'));

        // Rattrapage complet : les refus sont comptés à part et notés.
        $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
        $bilan = $sync->syncAll();
        $test->assert('rattrapage en panne : refus comptés', $bilan['echecs'] >= 1);
        $test->same('rattrapage en panne : aucun torrent annoncé comme poussé', 0, $bilan['torrents']);
        $test->assert('rattrapage en panne : torrent noté pour reprise', $syncState->unsyncedSince($enAttente) !== null);

        $connection->execute('DELETE FROM `torrents` WHERE `id` IN (:a, :b)', ['a' => $enAttente, 'b' => $retire]);
    }

    // Nettoyage.
    $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    $test->assert('nettoyage du compte de test', $users->findById($userId) === null);
};
