<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\BonusService;
use AtlasTorrent\Services\Shop\ShopCatalog;
use AtlasTorrent\Services\Shop\ShopService;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;

require_once __DIR__ . '/../Unit/TrackerClientTest.php';

/**
 * Boutique : dépense des points bonus contre la base réelle.
 *
 * Ce qui compte ici n'est pas qu'un achat aboutisse, mais qu'il ne puisse pas
 * aboutir sans solde — un débit qui s'écrit alors que le compte est à sec rend
 * la monnaie du site fictive.
 *
 * La suite nettoie ses comptes et restaure les réglages : elle peut être
 * relancée indéfiniment.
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
        $test->suite('Boutique (ignoré — base injoignable)');

        return;
    }

    $test->suite('Boutique');

    $settings = new SettingRepository($connection);
    $users = new UserRepository($connection);
    $ledger = new BonusRepository($connection);
    $journal = new \AtlasTorrent\Services\Staff\ModerationLogService(
        new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
        $config,
    );
    $bonus = new BonusService($ledger, $users, $settings, $connection, $journal,
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        )
    );
    $catalog = new ShopCatalog($settings);

    // Le tracker n'est pas joignable en test : le client tombe en repli
    // silencieux, ce qui est précisément le comportement attendu — un tracker
    // muet ne doit pas empêcher un achat de se conclure sur le site.
    $http = new FakeHttpClient();
    $sync = new TrackerSyncService(
        new TrackerClient($config, $http, $logger),
        $users,
        new UserCredentialRepository($connection),
        new TorrentPublishRepository($connection),
        new \AtlasTorrent\Repositories\TrackerSyncStateRepository($connection),
        $logger,
    );

    $shop = new ShopService($connection, $catalog, $bonus, $ledger, $users, $sync,
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        ),
        new HitAndRunRepository($connection),
        new \AtlasTorrent\Services\InvitationService(
            new \AtlasTorrent\Repositories\InvitationRepository($connection),
            $users,
            $settings,
            new \AtlasTorrent\Services\PermissionService(
                new \AtlasTorrent\Repositories\PermissionRepository($connection),
                new \AtlasTorrent\Repositories\RoleRepository($connection),
                new \AtlasTorrent\Core\Cache\ArrayCache(),
                $config,
            ),
            new \AtlasTorrent\Services\NotificationService(
                new \AtlasTorrent\Repositories\NotificationRepository($connection),
                new \AtlasTorrent\Services\PreferenceService(
                    new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
                ),
            ),
            new \AtlasTorrent\Repositories\RoleRepository($connection),
            $connection,
        ),
    );
    $hitAndRuns = new HitAndRunRepository($connection);

    // Réglages figés pour des résultats déterministes ; restaurés à la fin.
    $valeurs = [
        'shop.enabled' => '1',
        'shop.invite_cost' => '500',
        'shop.invite_max' => '3',
        'shop.freeleech_day_cost' => '250',
        'shop.gift_enabled' => '1',
        'shop.gift_min' => '50',
        'shop.gift_fee_percent' => '10',
        'shop.hnr_buyback_cost' => '750',
        'site.invite_only' => '1',
    ];

    $saved = [];

    foreach ($valeurs as $clef => $valeur) {
        $saved[$clef] = $settings->value($clef);
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`)
             VALUES (:k, :v, "string", "shop", 0)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['k' => $clef, 'v' => $valeur],
        );
    }

    $roleId = (int) $connection->scalar(
        'SELECT `id` FROM `roles` WHERE `name` = :n',
        ['n' => 'member'],
    );

    $rolePower = (int) $connection->scalar(
        'SELECT `id` FROM `roles` WHERE `name` = :n',
        ['n' => 'power_user'],
    );

    $crees = [];

    $creer = static function (float $points, ?int $role = null) use ($connection, $roleId, $ledger, $bonus, &$crees): int {
        $username = 'shoptest_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, :r)',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $role ?? $roleId,
            ],
        );

        $id = (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );

        if ($points > 0) {
            $ledger->record($id, $points, BonusService::REASON_GRANT, BonusService::SUBJECT_STAFF, null);
            $bonus->refresh($id);
        }

        $crees[] = $id;

        return $id;
    };

    $solde = static fn (int $id): float => (float) $connection->scalar(
        'SELECT `bonus_points` FROM `users` WHERE `id` = :id',
        ['id' => $id],
    );

    // --- Freeleech personnel -------------------------------------------------
    $riche = $creer(1000.0);
    $achat = $shop->buyFreeleech($riche, ShopCatalog::FREELEECH_DAY);

    $test->assert('freeleech : achat accepté', $achat['ok']);
    $test->same('freeleech : 250 points débités', 750.0, $solde($riche));
    $test->assert('freeleech : date de fin posée', $users->freeleechUntil($riche) !== null);

    // Un second achat prolonge au lieu d'écraser : sinon acheter deux jours
    // d'affilée n'en donnerait qu'un.
    $premiere = (string) $users->freeleechUntil($riche);
    $shop->buyFreeleech($riche, ShopCatalog::FREELEECH_DAY);
    $test->assert(
        'freeleech : un second achat prolonge',
        strtotime((string) $users->freeleechUntil($riche)) > strtotime($premiere),
    );

    // --- Solde insuffisant ---------------------------------------------------
    $pauvre = $creer(10.0);
    $refus = $shop->buyFreeleech($pauvre, ShopCatalog::FREELEECH_DAY);

    $test->assert('solde insuffisant : achat refusé', !$refus['ok']);
    $test->same('solde insuffisant : rien débité', 10.0, $solde($pauvre));
    $test->assert('solde insuffisant : aucun freeleech', $users->freeleechUntil($pauvre) === null);

    // --- Invitations ---------------------------------------------------------
    // Seul un rôle qui peut inviter, sur un site où l'inscription exige une
    // invitation, a une raison d'en acheter : sinon les points partiraient pour
    // un crédit qu'on ne pourrait jamais dépenser.
    $acheteur = $creer(2000.0, $rolePower);
    $test->assert('invitation : achat accepté', $shop->buyInvite($acheteur)['ok']);
    $test->same('invitation : créditée', 1, (int) ($users->findById($acheteur)?->invites ?? 0));
    $test->same('invitation : 500 points débités', 1500.0, $solde($acheteur));

    // Le plafond existe pour qu'on ne thésaurise pas des invitations : trois
    // achetées, la quatrième doit être refusée.
    $shop->buyInvite($acheteur);
    $shop->buyInvite($acheteur);
    $trop = $shop->buyInvite($acheteur);

    $test->assert('invitation : plafond respecté', !$trop['ok']);
    $test->same('invitation : le plafond n’a rien débité', 3, (int) ($users->findById($acheteur)?->invites ?? 0));

    $simple = $creer(2000.0);
    $sansDroit = $shop->buyInvite($simple);
    $test->assert('invitation : refusée sans permission d’inviter', !$sansDroit['ok']);
    $test->same('invitation : sans permission, rien débité', 2000.0, $solde($simple));
    $test->same('invitation : sans permission, aucun crédit', 0, (int) ($users->findById($simple)?->invites ?? 0));
    $test->assert('invitation : motif donné sans permission', $shop->inviteUnavailable($simple) !== null);
    $test->assert('invitation : aucun motif pour un rôle qui peut inviter', $shop->inviteUnavailable($acheteur) === null);

    $connection->execute("UPDATE `settings` SET `value` = '0' WHERE `key` = 'site.invite_only'");
    $libre = $creer(2000.0, $rolePower);
    $inutile = $shop->buyInvite($libre);
    $test->assert('invitation : refusée quand l’inscription est libre', !$inutile['ok']);
    $test->same('invitation : inscription libre, rien débité', 2000.0, $solde($libre));
    $connection->execute("UPDATE `settings` SET `value` = '1' WHERE `key` = 'site.invite_only'");

    // --- Don entre membres ---------------------------------------------------
    $donateur = $creer(500.0);
    $recepteur = $creer(0.0);
    $beneficiaire = $users->findById($recepteur);

    $don = $shop->gift($donateur, (string) $beneficiaire?->username, 100);

    $test->assert('don : accepté', $don['ok']);
    $test->same('don : 100 points débités', 400.0, $solde($donateur));
    $test->same('don : 90 points reçus après retenue', 90.0, $solde($recepteur));

    // La retenue rend l'aller-retour perdant : c'est ce qui empêche deux
    // comptes complices de concentrer un ratio en faisant circuler les points.
    $test->assert(
        'don : la retenue détruit des points',
        $solde($donateur) + $solde($recepteur) < 500.0,
    );

    $test->assert(
        'don : sous le minimum refusé',
        !$shop->gift($donateur, (string) $beneficiaire?->username, 10)['ok'],
    );

    $test->assert(
        'don : à soi-même refusé',
        !$shop->gift($donateur, (string) $users->findById($donateur)?->username, 100)['ok'],
    );

    $test->assert(
        'don : bénéficiaire inconnu refusé',
        !$shop->gift($donateur, 'ce_pseudo_n_existe_pas_du_tout', 100)['ok'],
    );

    // --- Rachat de Hit & Run -------------------------------------------------
    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $fautif = $creer(2000.0);
    $autre = $creer(2000.0);
    $torrentsCrees = [];

    $torrent = static function (int $uploader) use ($connection, $categorieId, &$torrentsCrees): int {
        $titre = 'Torrent boutique ' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'fixture\', \'<p>fixture</p>\', 1048576, 1, \'active\')',
            ['cat' => $categorieId, 'user' => $uploader, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20))],
        );
        $id = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $titre]);
        $torrentsCrees[] = $id;

        return $id;
    };

    $hnr = static function (int $userId, int $torrentId, string $statut) use ($connection, $hitAndRuns): int {
        $hitAndRuns->createOrRenew($userId, $torrentId, 3600, date('Y-m-d H:i:s', time() - 86400));
        $id = (int) $connection->scalar(
            'SELECT `id` FROM `hit_and_runs` WHERE `user_id` = :u AND `torrent_id` = :t',
            ['u' => $userId, 't' => $torrentId],
        );
        $connection->execute('UPDATE `hit_and_runs` SET `status` = :s WHERE `id` = :id', ['s' => $statut, 'id' => $id]);

        return $id;
    };

    $statut = static fn (int $id): string => (string) $connection->scalar(
        'SELECT `status` FROM `hit_and_runs` WHERE `id` = :id',
        ['id' => $id],
    );

    $expire = $hnr($fautif, $torrent($autre), HitAndRunRepository::STATUS_EXPIRED);
    $rachat = $shop->buyHitAndRun($fautif, $expire);

    $test->assert('H&R : rachat accepté', $rachat['ok']);
    $test->same('H&R : 750 points débités', 1250.0, $solde($fautif));
    $test->same('H&R : levé', HitAndRunRepository::STATUS_WAIVED, $statut($expire));
    $test->assert('H&R : un second rachat est refusé', !$shop->buyHitAndRun($fautif, $expire)['ok']);
    $test->same('H&R : le second rachat n’a rien débité', 1250.0, $solde($fautif));

    // Un H&R en attente se règle en seedant : le vendre ferait payer le droit
    // de ne pas partager.
    $enAttente = $hnr($fautif, $torrent($autre), HitAndRunRepository::STATUS_PENDING);
    $test->assert('H&R en attente : rachat refusé', !$shop->buyHitAndRun($fautif, $enAttente)['ok']);
    $test->same('H&R en attente : inchangé', HitAndRunRepository::STATUS_PENDING, $statut($enAttente));

    $dAutrui = $hnr($autre, $torrent($fautif), HitAndRunRepository::STATUS_EXPIRED);
    $test->assert('H&R d’autrui : rachat refusé', !$shop->buyHitAndRun($fautif, $dAutrui)['ok']);
    $test->same('H&R d’autrui : rien débité', 1250.0, $solde($fautif));

    $fauche = $creer(100.0);
    $sansLeSou = $hnr($fauche, $torrent($autre), HitAndRunRepository::STATUS_EXPIRED);
    $test->assert('H&R : solde insuffisant refusé', !$shop->buyHitAndRun($fauche, $sansLeSou)['ok']);
    $test->same('H&R : solde insuffisant, toujours expiré', HitAndRunRepository::STATUS_EXPIRED, $statut($sansLeSou));

    // --- Boutique fermée -----------------------------------------------------
    $connection->execute("UPDATE `settings` SET `value` = '0' WHERE `key` = 'shop.enabled'");

    $ferme = $creer(1000.0);
    $test->assert('boutique fermée : achat refusé', !$shop->buyFreeleech($ferme, ShopCatalog::FREELEECH_DAY)['ok']);
    $test->same('boutique fermée : rien débité', 1000.0, $solde($ferme));

    // --- Nettoyage -----------------------------------------------------------
    foreach ($crees as $id) {
        $connection->execute('DELETE FROM `hit_and_runs` WHERE `user_id` = :id', ['id' => $id]);
    }

    foreach ($torrentsCrees as $id) {
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
    }

    foreach ($crees as $id) {
        $connection->execute('DELETE FROM `bonus_events` WHERE `user_id` = :id', ['id' => $id]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
    }

    foreach ($saved as $clef => $valeur) {
        if ($valeur === null) {
            continue;
        }

        $connection->execute(
            'UPDATE `settings` SET `value` = :v WHERE `key` = :k',
            ['k' => $clef, 'v' => $valeur],
        );
    }

    $test->assert('nettoyage des comptes de test', true);
};
