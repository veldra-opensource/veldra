<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\AchievementRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\DownloadGuard;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RatioDetailService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\TrackerClient;

require_once __DIR__ . '/../Unit/TrackerClientTest.php';
require_once __DIR__ . '/../Unit/CsrfTest.php';

/**
 * Page « détail du ratio » : agrégats par torrent venus du tracker (API
 * interne) joints aux titres du catalogue. Le tracker est simulé par un faux
 * client HTTP ; le compte créé est nettoyé en fin de suite.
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
        $test->suite('Ratio détail (ignoré — base injoignable)');

        return;
    }

    $test->suite('Détail du ratio');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $session = new InMemorySession();

    $auth = new AuthService(
        $users,
        $credentials,
        $roles,
        new RecoveryCodeService(
            $connection,
            $hash,
            new \AtlasTorrent\Repositories\RecoveryCodeRepository($connection),
            new \AtlasTorrent\Repositories\SettingRepository($connection),
        ),
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
    );

    $name = 'ratio_' . bin2hex(random_bytes(3));
    $auth->register($name, 'une-phrase-de-passe-solide', '42424242');
    $user = $users->findByUsername($name);
    $userId = (int) $user?->id;

    // Le test crée son propre torrent au lieu d'en emprunter un au catalogue :
    // il empruntait le premier venu, et se cassait dès que le catalogue était
    // vidé — alors que rien du code testé n'avait changé.
    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');

    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
             `description_rendered`, `size_bytes`, `file_count`, `status`)
         VALUES (:cat, :user, :titre, :hash, :d, :dr, 1048576, 1, \'active\')',
        [
            'cat' => $categorieId,
            'user' => $userId,
            'titre' => 'Torrent du test de ratio',
            'hash' => bin2hex(random_bytes(20)),
            'd' => 'fixture',
            'dr' => '<p>fixture</p>',
        ],
    );

    $catalogId = (int) $connection->scalar(
        'SELECT `id` FROM `torrents` WHERE `uploader_id` = :u ORDER BY `id` DESC LIMIT 1',
        ['u' => $userId],
    );

    $cleanup = static function () use ($connection, $userId, $catalogId): void {
        if ($catalogId > 0) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $catalogId]);
        }

        if ($userId > 0) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
        }
    };
    $unknownId = 999999;

    $config->set('tracker.api.url', 'https://tracker.veldra.cc');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    $http = new FakeHttpClient();
    $tracker = new TrackerClient($config, $http, $logger);
    $ratio = new RatioDetailService($tracker, new TorrentRepository($connection));

    // Volumes en Gio pour distinguer le solde par tranches de 10 Gio de
    // l'ancien quotient envoyé / reçu, sans arrondir tous les cas à zéro.
    $gib = 1_073_741_824;
    $seedPayload = static fn (int $id): string => json_encode([
        'torrents' => [
            (string) $id => [
                'uploaded'         => 20 * $gib,
                'downloaded'       => 10 * $gib,
                'seedtime_seconds' => 3600,
                'first_seen_at'    => '2026-01-01 10:00:00',
                'last_seen_at'     => '2026-01-05 12:00:00',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    try {
        // Deux torrents : un du catalogue, un inconnu du tracker.
        $http->next = ['ok' => true, 'status' => 200, 'body' => json_encode([
            'torrents' => [
                (string) $unknownId => [
                    'uploaded'         => 10 * $gib,
                    'downloaded'       => 20 * $gib,
                    'seedtime_seconds' => 7200,
                    'first_seen_at'    => '2026-01-02 09:00:00',
                    'last_seen_at'     => '2026-01-04 18:00:00',
                ],
            ] + ($catalogId > 0 ? json_decode($seedPayload($catalogId), true, 512, JSON_THROW_ON_ERROR)['torrents'] : []),
        ], JSON_THROW_ON_ERROR)];

        $result = $ratio->forUser($userId, 10 * $gib);

        $test->same('totaux : upload', 30 * $gib, $result['totals']['uploaded']);
        $test->same('totaux : download', 30 * $gib, $result['totals']['downloaded']);
        $test->same('totaux : temps de seed', 10800, $result['totals']['seedtime_seconds']);
        $test->same('ratio avec upload crédité : 10 Gio nets donnent 1', 1.0, $result['ratio']);
        $test->same('l\'upload crédité n\'est pas dans le total brut', 30 * $gib, $result['totals']['uploaded']);
        $test->same('upload crédité exposé', 10 * $gib, $result['creditedUpload']);
        $test->same('les lignes sont triées par upload décroissant', 2, count($result['rows']));

        foreach ($result['rows'] as $row) {
            if ((int) $row['torrent_id'] === $unknownId) {
                $test->assert('torrent inconnu : titre de repli', $row['title'] === 'Torrent #999999');
                $test->assert('torrent inconnu : marqué inactif', $row['active'] === false);
                $test->same('torrent inconnu : solde négatif', -1.0, $row['ratio']);
            }
        }

        if ($catalogId > 0) {
            $test->assert('torrent du catalogue : titre joint', count($result['rows']) === 2);
        }

        // Un upload sans download conserve un solde fini et positif.
        $http->next = ['ok' => true, 'status' => 200, 'body' => json_encode([
            'torrents' => [
                (string) $unknownId => [
                    'uploaded'         => 5 * $gib,
                    'downloaded'       => 0,
                    'seedtime_seconds' => 60,
                    'first_seen_at'    => '2026-01-01 08:00:00',
                    'last_seen_at'     => '2026-01-01 09:00:00',
                ],
            ],
        ], JSON_THROW_ON_ERROR)];
        $result = $ratio->forUser($userId);
        $test->same('5 Gio envoyés sans download : ratio 0,5', 0.5, $result['ratio']);
        $test->same('5 Gio envoyés sans download : même solde par torrent', 0.5, $result['rows'][0]['ratio']);

        // --- Affichage du tableau de bord : absence d'échange ou solde fini ---
        $lireRatio = static function (array $colonnes) use ($connection, $userId): array {
            $connection->execute(
                'UPDATE `users` SET `uploaded` = :u, `downloaded` = :d, `credited_upload` = 0 WHERE `id` = :id',
                ['u' => $colonnes[0], 'd' => $colonnes[1], 'id' => $userId],
            );

            $utilisateur = (new \AtlasTorrent\Repositories\UserRepository($connection))->findById($userId);

            $miroir = new ReflectionMethod(\AtlasTorrent\Services\DashboardService::class, 'ratio');
            $miroir->setAccessible(true);

            return $miroir->invoke(
                (new ReflectionClass(\AtlasTorrent\Services\DashboardService::class))->newInstanceWithoutConstructor(),
                $utilisateur,
            );
        };

        $neuf = $lireRatio([0, 0]);
        $test->same('compte neuf : zéro affiché', '0,00', $neuf['display']);
        // Le ton compte autant que le chiffre : à 0,00 la grille de lecture
        // dirait « Insuffisant », ce qui accuserait quelqu'un qui vient
        // d'arriver.
        $test->same('compte neuf : ton neutre, pas « insuffisant »', 'neutre', $neuf['state']);
        $test->same('compte neuf : jauge vide', 0, $neuf['gauge']);

        $donneur = $lireRatio([5 * $gib, 0]);
        $test->same('upload sans download : solde fini affiché', '0,50', $donneur['display']);
        $test->same('upload sans download : état correspondant à 0,5', 'moyen', $donneur['state']);
        $test->same('upload sans download : jauge à un quart', 25, $donneur['gauge']);

        $normal = $lireRatio([20 * $gib, 10 * $gib]);
        $test->same('ratio calculable : 10 Gio nets affichent 1', '1,00', $normal['display']);

        $debiteur = $lireRatio([0, 10 * $gib]);
        $test->same('download seul : solde négatif affiché', '-1,00', $debiteur['display']);
        $test->same('download seul : jauge bornée à zéro', 0, $debiteur['gauge']);

        $connection->execute(
            'UPDATE `users` SET `uploaded` = 0, `downloaded` = 0 WHERE `id` = :id',
            ['id' => $userId],
        );

        // Tracker injoignable → repli vide, jamais d'exception.
        $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
        $result = $ratio->forUser($userId);
        $test->same('injoignable → aucune ligne', [], $result['rows']);
        $test->same('injoignable → totaux à zéro', 0, $result['totals']['uploaded']);
        $test->same('injoignable → ratio null', null, $result['ratio']);

        $connection->beginTransaction();
        try {
            $settings = new SettingRepository($connection);
            $settings->set('user.min_ratio_download', '1');
            $achievements = new AchievementRepository($connection);
            $permissions = new \AtlasTorrent\Services\PermissionService(
                new \AtlasTorrent\Repositories\PermissionRepository($connection),
                new \AtlasTorrent\Repositories\RoleRepository($connection),
                new \AtlasTorrent\Core\Cache\ArrayCache(),
                $config,
            );
            $guard = new DownloadGuard($settings, $achievements, $permissions);
            $users->update($userId, ['credited_upload' => 0, 'downloaded' => 10 * $gib]);
            $account = $users->findById($userId);
            $publish = static function (string $status) use ($connection, $categorieId, $userId): int {
                $connection->execute(
                    "INSERT INTO torrents (category_id, uploader_id, title, info_hash, description,
                         description_rendered, size_bytes, file_count, status)
                     VALUES (:category, :user, 'Torrent test seuil', :hash, 'test', 'test', 1048576, 1, :status)",
                    ['category' => $categorieId, 'user' => $userId, 'hash' => bin2hex(random_bytes(20)), 'status' => $status],
                );

                return $connection->lastInsertId();
            };

            for ($i = 1; $i < 499; ++$i) {
                $publish('active');
            }

            $pending = $publish('pending');
            $test->same('499 publications et une en attente', 499, $achievements->publishedTorrents($userId));
            $test->throws('un ratio bas bloque à 499 publications', ForbiddenException::class,
                fn () => $guard->assertAllowed($account));

            $connection->execute("UPDATE torrents SET status = 'active' WHERE id = :id", ['id' => $pending]);
            $test->assert('le ratio illimité se débloque à 500 publications', $achievements->hasUnlimitedRatio($userId));
            $guard->assertAllowed($account);
            $test->same('le ratio réel reste mesuré', -1.0, $account->ratio());

            $connection->execute("UPDATE torrents SET status = 'removed' WHERE id = :id", ['id' => $pending]);
            $test->same('le catalogue revient à 499 torrents actifs', 499, $achievements->publishedTorrents($userId));
            $test->assert('le retrait d’un torrent ne retire pas le ratio illimité', $achievements->hasUnlimitedRatio($userId));
            $connection->execute('DELETE FROM torrents WHERE id = :id', ['id' => $pending]);
            $test->assert('la suppression définitive conserve aussi le ratio illimité', $achievements->hasUnlimitedRatio($userId));
            $guard->assertAllowed($account);

            $users->update($userId, ['restriction_level' => 3]);
            $test->throws('le ratio illimité ne lève pas une restriction de téléchargement', ForbiddenException::class,
                fn () => $guard->assertAllowed($users->findById($userId)));
        } finally {
            $connection->rollBack();
        }
    } finally {
        $cleanup();
    }
};
