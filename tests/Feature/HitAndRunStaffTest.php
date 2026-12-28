<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\FreeleechService;
use AtlasTorrent\Services\HitAndRunReminderService;
use AtlasTorrent\Services\HitAndRunService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\TrackerClient;

/**
 * Hit & Run côté staff : filtre par membre, historique du profil, rappel
 * avant échéance (une seule fois, remis à zéro par un sursis).
 */
require_once __DIR__ . '/../Unit/TrackerClientTest.php';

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
        $test->suite('Hit & Run staff (ignoré — base injoignable)');

        return;
    }

    $test->suite('Hit & Run staff');

    $hitAndRuns = new HitAndRunRepository($connection);
    $roleId = (int) $connection->scalar('SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1');
    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');

    $creerMembre = static function (string $name) use ($connection, $roleId): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, :r)',
            [
                'u' => $name,
                'c' => UserRepository::canonicalize($name),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $roleId,
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n LIMIT 1', ['n' => $name]);
    };

    $suffixe = bin2hex(random_bytes(3));
    $alice = $creerMembre('HrAlice_' . $suffixe);
    $bob = $creerMembre('HrBob_' . $suffixe);

    $torrents = [];

    foreach ([1, 2] as $i) {
        $titre = "Torrent staff {$i} {$suffixe}";
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, :d, :dr, 1048576, 1, \'active\')',
            [
                'cat' => $categorieId,
                'user' => $alice,
                'titre' => $titre,
                'hash' => bin2hex(random_bytes(20)),
                'd' => 'fixture',
                'dr' => '<p>fixture</p>',
            ],
        );
        $torrents[] = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t LIMIT 1', ['t' => $titre]);
    }

    [$t1, $t2] = $torrents;

    $cleanup = static function () use ($connection, $alice, $bob, $torrents): void {
        foreach ([$alice, $bob] as $id) {
            $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $id]);
            $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $id]);
        }

        foreach ($torrents as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }

        foreach ([$alice, $bob] as $id) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
    };

    try {
        $demain = (new \DateTimeImmutable('+10 hours'))->format('Y-m-d H:i:s');
        $loin = (new \DateTimeImmutable('+5 days'))->format('Y-m-d H:i:s');
        $hier = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');

        // --- Filtre par membre ------------------------------------------------
        $hitAndRuns->createOrRenew($alice, $t1, 3600, $hier);
        $hitAndRuns->createOrRenew($bob, $t1, 3600, $hier);
        $connection->execute('UPDATE `hit_and_runs` SET `status` = \'expired\' WHERE `user_id` IN (:a, :b)', ['a' => $alice, 'b' => $bob]);

        $pseudoAlice = 'hralice_' . $suffixe;
        $lignes = $hitAndRuns->staffList('expired', 50, 0, $pseudoAlice);
        $test->same('le filtre ne garde que le membre cherché', [$alice], array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $lignes))));
        $test->same('le total suit le filtre', 1, $hitAndRuns->countStaff('expired', $pseudoAlice));
        $test->same('la recherche ignore la casse', 1, $hitAndRuns->countStaff('expired', strtoupper($pseudoAlice)));
        $test->same('la recherche accepte un début de pseudo', 1, $hitAndRuns->countStaff('expired', 'hralice_' . substr($suffixe, 0, 3)));
        $test->same('un pseudo inconnu ne renvoie rien', 0, $hitAndRuns->countStaff('expired', 'zz_inconnu_' . $suffixe));
        $test->same('un joker n\'élargit pas la recherche', 0, $hitAndRuns->countStaff('expired', '%' . $suffixe . '%x'));
        $test->same('sans pseudo, les deux membres sont comptés', true, $hitAndRuns->countStaff('expired', '') >= 2);

        // --- Historique du profil ---------------------------------------------
        $hitAndRuns->createOrRenew($alice, $t2, 3600, $loin);
        $historique = $hitAndRuns->historyForUser($alice, 10);
        $test->same('l\'historique couvre tous les statuts', 2, count($historique));
        $test->same('l\'historique ne mélange pas les membres', true, count($hitAndRuns->historyForUser($bob, 10)) === 1);
        $test->same('la limite de lignes est respectée', 1, count($hitAndRuns->historyForUser($alice, 1)));

        // --- Rappel avant échéance --------------------------------------------
        $config->set('site.hr.reminder_hours', 24);
        $notifications = new NotificationService(
            new NotificationRepository($connection),
            new PreferenceService(new UserPreferenceRepository($connection)),
        );
        $config->set('tracker.api.url', 'https://tracker.test');
        $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');
        $http = new FakeHttpClient();
        $tracker = new TrackerClient($config, $http, $logger);
        $service = new HitAndRunService(
            $config,
            $hitAndRuns,
            $tracker,
            $notifications,
            new TorrentRepository($connection),
            new UserRepository($connection),
            new FreeleechService(new SettingRepository($connection)),
        );
        $rappels = new HitAndRunReminderService($config, $hitAndRuns, $notifications, $tracker, $service);

        // Le tracker dit que le membre a téléchargé les deux torrents en entier.
        $reponseTelechargement = static fn (int $a, int $b): string => json_encode(['torrents' => [
            (string) $a => ['uploaded' => 0, 'downloaded' => 1048576, 'seedtime_seconds' => 60, 'first_seen_at' => '2026-01-01 10:00:00', 'last_seen_at' => '2026-01-01 11:00:00'],
            (string) $b => ['uploaded' => 0, 'downloaded' => 1048576, 'seedtime_seconds' => 60, 'first_seen_at' => '2026-01-01 10:00:00', 'last_seen_at' => '2026-01-01 11:00:00'],
        ]], JSON_THROW_ON_ERROR);
        $http->next = ['ok' => true, 'status' => 200, 'body' => $reponseTelechargement($t1, $t2)];

        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $alice]);
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $alice]);
        $hitAndRuns->createOrRenew($alice, $t1, 259200, $demain);
        $hitAndRuns->createOrRenew($alice, $t2, 259200, $loin);

        $test->same('un seul rappel : seule l\'échéance proche est concernée', 1, $rappels->remindDue());
        $test->same('le rappel n\'est pas renvoyé à la passe suivante', 0, $rappels->remindDue());

        $titre = (string) $connection->scalar(
            'SELECT `title` FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.hit_and_run\' LIMIT 1',
            ['id' => $alice],
        );
        $test->same('le rappel est une notification Hit & Run', true, str_starts_with($titre, 'Rappel Hit & Run'));
        $test->same('le rappel nomme le torrent', true, str_contains($titre, "Torrent staff 1 {$suffixe}"));
        $test->same('le rappel annonce 72 h de seed', true, str_contains($titre, '72 h'));

        $lien = (string) $connection->scalar(
            'SELECT `url` FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.hit_and_run\' LIMIT 1',
            ['id' => $alice],
        );
        $test->same('le rappel mène au torrent', '/torrents/' . $t1, $lien);

        // Un sursis donne une nouvelle échéance, donc un nouveau rappel.
        $idRappele = (int) $connection->scalar('SELECT `id` FROM `hit_and_runs` WHERE `user_id` = :u AND `torrent_id` = :t', ['u' => $alice, 't' => $t1]);
        $hitAndRuns->extendGrace($idRappele, $demain);
        $test->same('le sursis remet le rappel à zéro', 1, $rappels->remindDue());

        // Cross-seed : le .torrent a été récupéré, mais le tracker n'a vu aucun
        // octet téléchargé. L'obligation sera levée : pas de rappel trompeur.
        $connection->execute('UPDATE `hit_and_runs` SET `reminded_at` = NULL WHERE `user_id` = :id', ['id' => $alice]);
        $http->next = ['ok' => true, 'status' => 200, 'body' => json_encode(['torrents' => [
            (string) $t1 => ['uploaded' => 0, 'downloaded' => 0, 'seedtime_seconds' => 0, 'first_seen_at' => '2026-01-01 10:00:00', 'last_seen_at' => '2026-01-01 11:00:00'],
        ]], JSON_THROW_ON_ERROR)];
        $test->same('aucun téléchargement vu : pas de rappel', 0, $rappels->remindDue());

        // Le téléchargement apparaît ensuite : le rappel, jamais marqué, part.
        $http->next = ['ok' => true, 'status' => 200, 'body' => $reponseTelechargement($t1, $t2)];
        $test->same('le rappel part dès que le téléchargement est vu', 1, $rappels->remindDue());

        // Une obligation déjà close ne reçoit pas de rappel.
        $connection->execute('UPDATE `hit_and_runs` SET `status` = \'cleared\', `reminded_at` = NULL WHERE `user_id` = :id', ['id' => $alice]);
        $test->same('pas de rappel pour une obligation close', 0, $rappels->remindDue());
    } finally {
        $cleanup();
    }
};
