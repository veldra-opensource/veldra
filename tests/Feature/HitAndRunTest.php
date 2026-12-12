<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\FreeleechService;
use AtlasTorrent\Services\HitAndRunService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\TrackerClient;

require_once __DIR__ . '/../Unit/TrackerClientTest.php';

/**
 * Module Hit & Run : enregistrement au téléchargement, évaluation du seed par
 * le tracker, expiration notifiée, levée par le staff.
 *
 * Le tracker est simulé par un faux client HTTP ; les obligations sont créées
 * directement par le repository pour contrôler échéance et seed sans attendre
 * les délais de configuration. Le compte et ses données sont nettoyés en fin
 * de suite.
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
        $test->suite('Hit & Run (ignoré — base injoignable)');

        return;
    }

    $test->suite('Hit & Run');

    $users = new UserRepository($connection);
    $hitAndRuns = new HitAndRunRepository($connection);

    // Un membre de test, sans dépendre du cycle Auth complet.
    $name = 'hr_' . bin2hex(random_bytes(3));
    $roleId = (int) $connection->scalar('SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1');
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
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n LIMIT 1', ['n' => $name]);

    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');

    // Trois torrents, un par branche d'évaluation, plus deux pour le seuil
    // de téléchargement réel.
    $torrents = [];

    for ($i = 1; $i <= 5; ++$i) {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, :d, :dr, 1048576, 1, \'active\')',
            [
                'cat' => $categorieId,
                'user' => $userId,
                'titre' => "Torrent H&R {$i}",
                'hash' => bin2hex(random_bytes(20)),
                'd' => 'fixture',
                'dr' => '<p>fixture</p>',
            ],
        );
        $torrents[] = (int) $connection->scalar(
            'SELECT `id` FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t LIMIT 1',
            ['u' => $userId, 't' => "Torrent H&R {$i}"],
        );
    }

    // Le freeleech global du site est neutralisé pour la durée du test, puis
    // restauré : la base de développement peut l'avoir actif, et le module
    // doit être testé de façon déterministe. L'upsert garantit l'état neutre
    // même si la clé (créée par le seeder 0003) venait à manquer. Le freeleech
    // hebdomadaire est éteint de la même façon : s'il tombe le jour du test,
    // aucun torrent ne peut créer d'obligation.
    $settings = new SettingRepository($connection);
    $freeleechGlobalAvant = $settings->value('torrent.freeleech_global');
    $settings->upsert('torrent.freeleech_global', '0');

    $freeleechWeeklyAvant = $settings->value('torrent.freeleech_weekly');
    $settings->upsert('torrent.freeleech_weekly', '0');

    $cleanup = static function () use ($connection, $userId, $torrents, $settings, $freeleechGlobalAvant, $freeleechWeeklyAvant): void {
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $userId]);
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);

        foreach ($torrents as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }

        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);

        if ($freeleechGlobalAvant === null) {
            $connection->execute('DELETE FROM `settings` WHERE `key` = \'torrent.freeleech_global\'');
        } else {
            $settings->set('torrent.freeleech_global', $freeleechGlobalAvant);
        }

        if ($freeleechWeeklyAvant === null) {
            $connection->execute('DELETE FROM `settings` WHERE `key` = \'torrent.freeleech_weekly\'');
        } else {
            $settings->set('torrent.freeleech_weekly', $freeleechWeeklyAvant);
        }
    };

    // Le seedtime exigé est court (1 h) pour que les fixtures restent lisibles.
    $config->set('site.hr.seedtime_seconds', 3600);
    $config->set('site.hr.grace_days', 7);

    // Sans ces deux valeurs, le client n'appelle pas le tracker du tout : il
    // se sait non configuré et rend une réponse vide, si bien que le faux
    // client HTTP n'était jamais sollicité et que toute l'évaluation du seed
    // passait à côté. Elles ne dépendent plus du `.env` de la machine.
    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    $http = new FakeHttpClient();
    $tracker = new TrackerClient($config, $http, $logger);
    $notifications = new NotificationService(
        new NotificationRepository($connection),
        new PreferenceService(new UserPreferenceRepository($connection)),
    );

    $hr = new HitAndRunService(
        $config,
        $hitAndRuns,
        $tracker,
        $notifications,
        new TorrentRepository($connection),
        $users,
        new FreeleechService($settings),
        $settings,
    );

    // Seuil de téléchargement réel : neutralisé puis restauré comme le
    // freeleech, pour ne pas dépendre de la base de développement.
    $seuilAvant = $settings->value(HitAndRunService::SETTING_MIN_DOWNLOAD_PERCENT);
    $settings->upsert(HitAndRunService::SETTING_MIN_DOWNLOAD_PERCENT, '5');

    $seedPayload = static fn (int $id, int $seedtime): string => json_encode([
        'torrents' => [
            (string) $id => [
                'uploaded'         => 2048,
                'downloaded'       => 524288,
                'seedtime_seconds' => $seedtime,
                'first_seen_at'    => '2026-01-01 10:00:00',
                'last_seen_at'     => '2026-01-05 12:00:00',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    try {
        [$a, $b, $c, $d, $e] = $torrents;

        // --- Enregistrement au téléchargement --------------------------------
        $hr->registerOnDownload($a, $userId);
        $test->same('l\'obligation est créée', 1, $hitAndRuns->countForUser($userId));

        $hr->registerOnDownload($a, $userId);
        $test->same('le re-téléchargement n\'empile pas', 1, $hitAndRuns->countForUser($userId));

        // --- Exemption freeleech (faux positifs) ------------------------------
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);

        // Torrent marqué freeleech.
        $connection->execute('UPDATE `torrents` SET `is_freeleech` = 1 WHERE `id` = :id', ['id' => $a]);
        $hr->registerOnDownload($a, $userId);
        $test->same('torrent freeleech : pas d\'obligation', 0, $hitAndRuns->countForUser($userId));
        $connection->execute('UPDATE `torrents` SET `is_freeleech` = 0 WHERE `id` = :id', ['id' => $a]);

        // Freeleech personnel du membre.
        $connection->execute(
            'UPDATE `users` SET `freeleech_until` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `id` = :id',
            ['id' => $userId],
        );
        $hr->registerOnDownload($a, $userId);
        $test->same('freeleech personnel : pas d\'obligation', 0, $hitAndRuns->countForUser($userId));
        $connection->execute('UPDATE `users` SET `freeleech_until` = NULL WHERE `id` = :id', ['id' => $userId]);

        // Freeleech global en vigueur (upsert : indépendant de la présence
        // de la clé en base, le seeder 0003 la crée normalement).
        $settings->upsert('torrent.freeleech_global', '1');
        $hr->registerOnDownload($a, $userId);
        $test->same('freeleech global : pas d\'obligation', 0, $hitAndRuns->countForUser($userId));
        $settings->upsert('torrent.freeleech_global', '0');

        // Contrôle : sans freeleech, l'obligation se crée.
        $hr->registerOnDownload($a, $userId);
        $test->same('sans freeleech : l\'obligation se crée', 1, $hitAndRuns->countForUser($userId));

        // --- Réactivation après expiration (pas d'amnistie) -------------------
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);

        $demain = date('Y-m-d H:i:s', time() + 3600);
        $hitAndRuns->createOrRenew($userId, $b, 3600, $demain);
        $test->same('l\'obligation de départ est créée', 1, $hitAndRuns->countForUser($userId));

        $connection->execute(
            'UPDATE `hit_and_runs` SET `status` = \'expired\' WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $b],
        );
        $hr->registerOnDownload($b, $userId);
        $test->same('re-télécharger un expiré fait renaître l\'obligation', 'pending', (string) $connection->scalar(
            'SELECT `status` FROM `hit_and_runs` WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $b],
        ));
        $test->same('la renaissance n\'empile pas', 1, $hitAndRuns->countForUser($userId));

        $connection->execute(
            'UPDATE `hit_and_runs` SET `status` = \'cleared\', `cleared_at` = NOW()
             WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $b],
        );
        $hr->registerOnDownload($b, $userId);
        $test->same('re-télécharger un rempli ne fait rien renaître', 'cleared', (string) $connection->scalar(
            'SELECT `status` FROM `hit_and_runs` WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $b],
        ));

        // --- Annulation au retrait du torrent ----------------------------------
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);
        $hitAndRuns->createOrRenew($userId, $c, 3600, $demain);
        $test->same('l\'obligation de contrôle est créée', 1, $hitAndRuns->countForUser($userId));

        $annulees = $hr->cancelForTorrent($c);
        $test->same('le retrait annule les obligations en cours', 1, $annulees);
        $test->same('le retrait marque l\'obligation annulée', 'cancelled', (string) $connection->scalar(
            'SELECT `status` FROM `hit_and_runs` WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $c],
        ));
        $test->same('l\'obligation annulée ne devient pas une dette', 0, $hitAndRuns->statsForUser($userId)['expired']);
        $test->same('l\'obligation annulée est comptée annulée', 1, $hitAndRuns->statsForUser($userId)['cancelled']);

        // --- Évaluation : trois obligations contrôlées ------------------------
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);

        $hier = date('Y-m-d H:i:s', time() - 3600);
        $demain = date('Y-m-d H:i:s', time() + 3600);

        $hitAndRuns->createOrRenew($userId, $a, 3600, $hier);   // échu, seed insuffisant
        $hitAndRuns->createOrRenew($userId, $b, 3600, $hier);   // échu, seed suffisant
        $hitAndRuns->createOrRenew($userId, $c, 3600, $demain); // délai courant

        $http->next = ['ok' => true, 'status' => 200, 'body' => json_encode([
            'torrents' => [
                (string) $a => json_decode($seedPayload($a, 60), true, 512, JSON_THROW_ON_ERROR)['torrents'][(string) $a],
                (string) $b => json_decode($seedPayload($b, 7200), true, 512, JSON_THROW_ON_ERROR)['torrents'][(string) $b],
                (string) $c => json_decode($seedPayload($c, 60), true, 512, JSON_THROW_ON_ERROR)['torrents'][(string) $c],
            ],
        ], JSON_THROW_ON_ERROR)];

        $report = $hr->evaluatePending();

        $stats = $hitAndRuns->statsForUser($userId);
        $test->same('le seed suffisant clôt l\'obligation', 1, $stats['cleared']);
        $test->same('l\'échéance sans seed expire', 1, $stats['expired']);
        $test->same('le délai courant reste en attente', 1, $stats['pending']);
        $test->same('le rapport de passe est lisible', true, str_contains($report, 'expiré'));

        $test->same(
            'l\'expiration notifie le membre',
            1,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.hit_and_run\'',
                ['id' => $userId],
            ),
        );

        $titreA = (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :id', ['id' => $a]);
        $notificationTitre = (string) $connection->scalar(
            'SELECT `title` FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.hit_and_run\' LIMIT 1',
            ['id' => $userId],
        );
        $test->same('la notification nomme le torrent expiré', true, str_contains($notificationTitre, $titreA));
        $test->same('le rapport cite les torrents expirés', true, str_contains($report, (string) $a));

        // --- Vue membre -------------------------------------------------------
        $view = $hr->overviewForUser($userId, 1, 15, 'all');
        $test->same('la vue membre expose trois lignes', 3, count($view['items']));
        $test->same('la vue membre expose les statistiques', 1, $view['stats']['expired']);
        $seedCourant = null;

        foreach ($view['items'] as $item) {
            if ((int) $item['torrent_id'] === $a) {
                $seedCourant = $item['seedtime_current_seconds'];
            }
        }

        $test->same('le seed actuel est joint depuis le tracker', 60, $seedCourant);

        // --- Levée (waive) ----------------------------------------------------
        $expired = $hitAndRuns->staffList(HitAndRunRepository::STATUS_EXPIRED, 15, 0);
        $test->same('la vue staff trouve l\'expiré', 1, count($expired));

        $result = $hr->waive((int) $expired[0]['id']);
        $test->same('la levée réussit', true, $result['ok']);

        $result = $hr->waive((int) $expired[0]['id']);
        $test->same('une seconde levée est refusée', false, $result['ok']);

        $result = $hr->waive(999999999);
        $test->same('une levée sur un inconnu est refusée', false, $result['ok']);
        $test->same('l\'inconnu est distingué du déjà clôturé', 'not_found', $result['error']);

        $stats = $hitAndRuns->statsForUser($userId);
        $test->same('la dette levée sort du passif', 0, $stats['expired']);
        $test->same('la dette levée est comptée levée', 1, $stats['waived']);

        // --- Seuil de téléchargement réel ----------------------------------
        // Le .torrent récupéré (cross-seed, *arr) ouvre l'obligation, mais
        // seul le volume vu par le tracker la rend due.
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $userId]);

        $statut = static fn (int $torrentId): string => (string) $connection->scalar(
            'SELECT `status` FROM `hit_and_runs` WHERE `user_id` = :id AND `torrent_id` = :t',
            ['id' => $userId, 't' => $torrentId],
        );

        $hitAndRuns->createOrRenew($userId, $a, 3600, $hier); // échu, jamais annoncé
        $hitAndRuns->createOrRenew($userId, $d, 3600, $hier); // échu, cross-seed (rien téléchargé)
        $hitAndRuns->createOrRenew($userId, $e, 3600, $hier); // échu, 10 % téléchargés
        $hitAndRuns->createOrRenew($userId, $c, 3600, $demain); // pas encore échu, jamais annoncé

        $http->next = ['ok' => true, 'status' => 200, 'body' => json_encode([
            'torrents' => [
                (string) $d => ['uploaded' => 4096, 'downloaded' => 0, 'seedtime_seconds' => 60],
                (string) $e => ['uploaded' => 0, 'downloaded' => 104858, 'seedtime_seconds' => 60],
            ],
        ], JSON_THROW_ON_ERROR)];

        $report = $hr->evaluatePending();

        $test->same('jamais annoncé à l\'échéance : annulé', 'cancelled', $statut($a));
        $test->same('cross-seed sans téléchargement : annulé', 'cancelled', $statut($d));
        $test->same('au-delà du seuil : expire comme avant', 'expired', $statut($e));
        $test->same('avant l\'échéance, rien n\'est annulé', 'pending', $statut($c));
        $test->same('le rapport compte les annulations', true, str_contains($report, '2 annulé(s)'));
        $test->same(
            'une annulation ne notifie pas le membre',
            1,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :id AND `type` = \'torrent.hit_and_run\'',
                ['id' => $userId],
            ),
        );

        // Compte que le tracker n'a jamais vu : évalué quand même (avant,
        // la passe le sautait et ses obligations restaient en attente).
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);
        $hitAndRuns->createOrRenew($userId, $a, 3600, $hier);
        $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":[]}'];
        $hr->evaluatePending();
        $test->same('compte inconnu du tracker : obligation échue annulée', 'cancelled', $statut($a));

        // Tracker muet : rien n'est tranché.
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $userId]);
        $hitAndRuns->createOrRenew($userId, $a, 3600, $hier);
        $http->next = ['ok' => false, 'status' => 503, 'body' => ''];
        $hr->evaluatePending();
        $test->same('tracker injoignable : l\'obligation attend', 'pending', $statut($a));

        $http->next = ['ok' => true, 'status' => 200, 'body' => '<html>erreur</html>'];
        $hr->evaluatePending();
        $test->same('réponse illisible : l\'obligation attend', 'pending', $statut($a));

        // Seuil désactivé : l'ancien comportement revient.
        $settings->upsert(HitAndRunService::SETTING_MIN_DOWNLOAD_PERCENT, '0');
        $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":[]}'];
        $hr->evaluatePending();
        $test->same('seuil à 0 : l\'échéance sans seed expire', 'expired', $statut($a));
    } finally {
        if ($seuilAvant === null) {
            $connection->execute(
                'DELETE FROM `settings` WHERE `key` = :k',
                ['k' => HitAndRunService::SETTING_MIN_DOWNLOAD_PERCENT],
            );
        } else {
            $settings->set(HitAndRunService::SETTING_MIN_DOWNLOAD_PERCENT, $seuilAvant);
        }

        $cleanup();
    }
};
