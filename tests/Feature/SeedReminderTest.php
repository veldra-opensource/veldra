<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentSeedReminderRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\SeedReminderService;
use AtlasTorrent\Services\Torrent\SeedVerificationService;
use AtlasTorrent\Services\Torrent\TorrentValidationService;
use AtlasTorrent\Services\Torrent\UnseededRejectionService;
use AtlasTorrent\Services\TrackerClient;

require_once __DIR__ . '/../Unit/HitAndRunSeedProgressTest.php';

/**
 * Relances automatiques des auteurs dont la publication n'est pas en seed.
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
        $test->suite('Relances sans seed (ignoré — base injoignable)');

        return;
    }

    $test->suite('Relances sans seed');

    $settings = new SettingRepository($connection);
    $delaiAvant = $settings->value(UnseededRejectionService::SETTING);
    $settings->upsert(UnseededRejectionService::SETTING, '48');

    $name = 'sr_' . bin2hex(random_bytes(3));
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

    // Âge en minutes et seed de l'auteur vu par le tracker (null = muet).
    $cas = [
        'deux-heures' => [120, false],
        'sept-heures' => [420, false],
        'trop-recent' => [50, false],
        'en-seed' => [120, true],
        'muet' => [120, null],
    ];
    $ids = [];
    $routes = [];

    foreach ($cas as $etiquette => [$age, $seed]) {
        $hash = bin2hex(random_bytes(20));
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`, `created_at`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'pending\',
                     NOW() - INTERVAL :age MINUTE)',
            ['cat' => $categorieId, 'user' => $userId, 'titre' => $name . ' ' . $etiquette, 'hash' => $hash, 'age' => $age],
        );
        $ids[$etiquette] = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `info_hash` = :h', ['h' => $hash]);

        if ($seed !== null) {
            $routes['https://tracker.test/api/internal/torrents/' . $ids[$etiquette] . '/seeded-by/' . $userId]
                = ['ok' => true, 'status' => 200, 'body' => json_encode(['seeding' => $seed])];
        }
    }

    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');
    $seedCheck = new SeedVerificationService(new TrackerClient($config, new RoutedFakeHttpClient($routes), $logger));
    $publications = new TorrentPublishRepository($connection);
    $notificationRepo = new NotificationRepository($connection);
    $notifications = new NotificationService($notificationRepo, new PreferenceService(new UserPreferenceRepository($connection)));
    $reminders = new TorrentSeedReminderRepository($connection);

    $service = new SeedReminderService(
        $reminders,
        $seedCheck,
        $notificationRepo,
        $notifications,
        new UnseededRejectionService(
            $publications,
            $seedCheck,
            new TorrentValidationService(
                $publications,
                new PermissionService(new PermissionRepository($connection), new RoleRepository($connection), new ArrayCache(), $config),
                $notifications,
                new ModerationLogService(new ModerationLogRepository($connection), $config),
                $seedCheck,
            ),
            $settings,
        ),
    );

    $relances = static fn (): array => array_map(
        static fn (array $r): string => (string) $r['title'],
        $connection->select(
            'SELECT `title` FROM `notifications` WHERE `user_id` = :u AND `type` = :t ORDER BY `id`',
            ['u' => $userId, 't' => SeedReminderService::TYPE],
        ),
    );
    $palier = static fn (string $cle): int => (int) $connection->scalar(
        'SELECT `level` FROM `torrent_seed_reminders` WHERE `torrent_id` = :id',
        ['id' => $ids[$cle]],
    );
    $vieillir = static function (string $cle, int $minutes) use ($connection, $ids): void {
        $connection->execute(
            'UPDATE `torrents` SET `created_at` = NOW() - INTERVAL :m MINUTE WHERE `id` = :id',
            ['m' => $minutes, 'id' => $ids[$cle]],
        );
    };

    try {
        $test->same('paliers avant un refus à 48 h', [1, 6, 12, 24, 36, 44], $service->paliers(48));
        $test->same('paliers avant un refus à 12 h', [1, 6], $service->paliers(12));

        $compte = $service->run();
        $titres = $relances();
        $test->same('une seule notification regroupée', 1, count($titres));
        $test->same('la relance ouvre directement les envois', '/upload#mes-envois', $connection->scalar(
            'SELECT `url` FROM `notifications` WHERE `user_id` = :u AND `type` = :t',
            ['u' => $userId, 't' => SeedReminderService::TYPE],
        ));
        $test->assert('elle compte les deux publications sans seed', str_contains($titres[0] ?? '', '2 de vos publications'));
        $test->assert('elle annonce le refus de la plus ancienne', str_contains($titres[0] ?? '', 'refusée dans environ 41 h'));
        $test->same('palier 1 h noté', 1, $palier('deux-heures'));
        $test->same('palier 6 h noté', 2, $palier('sept-heures'));
        $test->same('moins d’une heure : pas relancé', 0, $palier('trop-recent'));
        $test->same('en seed : pas relancé', 0, $palier('en-seed'));
        $test->same('tracker muet : pas relancé', 0, $palier('muet'));
        // La passe balaie tout le site, pas seulement les fixtures : un envoi
        // en attente laissé par une autre suite (ou par une exécution
        // interrompue) tombe dans « unknown », faute de route vers le tracker.
        // Les comptes que ce jeu maîtrise sont donc comparés exactement, et
        // celui qu'il ne maîtrise pas est seulement minoré — sans quoi
        // l'échec signale l'état de la base, pas une régression.
        $test->same('comptes de la passe : notification', 1, $compte['notified']);
        $test->same('comptes de la passe : rien en attente de lecture', 0, $compte['waiting']);
        $test->same('comptes de la passe : rien d\'espacé', 0, $compte['spaced']);
        $test->same('comptes de la passe : un auteur en seed', 1, $compte['seeding']);
        $test->assert('comptes de la passe : au moins le tracker muet', $compte['unknown'] >= 1);

        $service->run();
        $test->same('passe suivante : rien de neuf', 1, count($relances()));

        $sent = $reminders->lastSent([$ids['deux-heures'], $ids['en-seed']]);
        $test->assert('la file de modération voit la relance', isset($sent[$ids['deux-heures']]) && !isset($sent[$ids['en-seed']]));

        // Palier 6 h franchi mais relance précédente non lue : on n'insiste pas.
        $vieillir('deux-heures', 400);
        $test->same('non lue : pas de nouvelle relance', 1, $service->run()['waiting']);
        $test->same('non lue : toujours une seule notification', 1, count($relances()));
        $test->same('non lue : le palier est consommé', 2, $palier('deux-heures'));

        // Lue il y a peu : on attend l'écart minimal.
        $notificationRepo->markAllRead($userId);
        $vieillir('sept-heures', 13 * 60);
        $test->same('lue mais trop récente : on attend', 1, $service->run()['spaced']);
        $test->same('trop récente : palier non consommé', 2, $palier('sept-heures'));

        // Lue depuis plus de 3 h : la relance du palier 12 h part.
        $connection->execute(
            'UPDATE `notifications` SET `created_at` = NOW() - INTERVAL 4 HOUR WHERE `user_id` = :u',
            ['u' => $userId],
        );
        $test->same('lue et ancienne : relance envoyée', 1, $service->run()['notified']);
        $titres = $relances();
        $test->same('deux relances au total', 2, count($titres));
        $test->assert('une seule publication nommée', str_contains($titres[1] ?? '', '« ' . $name . ' sept-heures »'));
        $test->same('palier 12 h noté', 3, $palier('sept-heures'));

        $settings->upsert(UnseededRejectionService::SETTING, '1');
        $test->same('refus à 1 h : aucun palier, rien à faire', 0, $service->run()['notified']);

        $long = $service->message([['title' => str_repeat('Un titre très long ', 20), 'age_minutes' => 60]], 48);
        $test->assert('texte borné à 190 caractères', mb_strlen($long) <= 190);
        $test->assert('refus désactivé : pas d’échéance', !str_contains($service->message([['title' => 'X', 'age_minutes' => 60]], 0), 'refusée'));
    } finally {
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);

        if ($delaiAvant === null) {
            $connection->execute('DELETE FROM `settings` WHERE `key` = :k', ['k' => UnseededRejectionService::SETTING]);
        } else {
            $settings->set(UnseededRejectionService::SETTING, $delaiAvant);
        }
    }
};
