<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\RecoveryCodeRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AccountService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Réglages du compte : secrets, clé d'announce, préférences.
 *
 * Chaque exécution crée puis supprime son propre compte.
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
        $test->suite('Réglages (ignoré — base injoignable)');

        return;
    }

    $test->suite('Réglages');

    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], new ArrayCache());
    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $session = new InMemorySession();

    $recoveryCodes = new RecoveryCodeService(
        $connection,
        $hash,
        new RecoveryCodeRepository($connection),
        new SettingRepository($connection),
    );

    $passkeys = new PasskeyGenerator($config);

    $auth = new AuthService(
        $users,
        $credentials,
        $roles,
        $recoveryCodes,
        $passkeys,
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new SettingRepository($connection),
    );

    $mediaDir = sys_get_temp_dir() . '/atlas-settings-test';
    @mkdir($mediaDir, 0700, true);

    // Le tracker répond « oui » : la révocation de clé n'aboutit que s'il
    // confirme, faute de quoi l'ancienne clé resterait la seule active.
    $trackerHttp = new FakeHttpClient();
    $trackerHttp->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];
    $config->set('tracker.api.url', 'https://tracker.veldra.cc');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    $trackerSync = new \AtlasTorrent\Services\TrackerSyncService(
        new \AtlasTorrent\Services\TrackerClient($config, $trackerHttp, $logger),
        $users,
        $credentials,
        new \AtlasTorrent\Repositories\TorrentPublishRepository($connection),
    );

    $account = new AccountService(
        $connection,
        $users,
        $credentials,
        $hash,
        $recoveryCodes,
        $passkeys,
        new ImageOptimizer($mediaDir, (array) $config->get('site.uploads.avatar', [])),
        new ImageOptimizer($mediaDir, (array) $config->get('site.uploads.banner', [])),
        $mediaDir,
        $mediaDir,
        $trackerSync,
    );

    $preferences = new PreferenceService(new UserPreferenceRepository($connection));

    $name = 'set_' . bin2hex(random_bytes(4));
    $password = 'une-phrase-de-passe-solide';
    $newPassword = 'une-autre-phrase-tout-aussi-solide';
    $secretCode = '42424242';

    $auth->register($name, $password, $secretCode);
    $userId = (int) $users->findByUsername($name)?->id;

    try {
        // --- Garde-fou commun ---------------------------------------------------
        $test->throws(
            'un mot de passe faux bloque toute opération sensible',
            ForbiddenException::class,
            fn () => $account->assertPassword($userId, 'mauvais-mot-de-passe'),
        );

        // --- Mot de passe --------------------------------------------------------
        $test->throws(
            'changer sans le mot de passe actuel est refusé',
            ForbiddenException::class,
            fn () => $account->changePassword($userId, 'faux', $newPassword),
        );

        $test->throws(
            'le nouveau mot de passe doit différer de l’ancien',
            ForbiddenException::class,
            fn () => $account->changePassword($userId, $password, $password),
        );

        $auth->login($userId);
        $account->changePassword($userId, $password, $newPassword);
        $test->same('une session Web ouverte avec les anciens secrets est révoquée', null, $auth->id());

        $test->assert(
            'connexion avec le nouveau mot de passe',
            $auth->attempt($name, $newPassword, $secretCode) !== null,
        );
        $auth->logout();

        $test->assert(
            'l’ancien mot de passe ne vaut plus',
            $auth->attempt($name, $password, $secretCode) === null,
        );

        // --- Code secret ----------------------------------------------------------
        // Les exigences de force sont celles de l'inscription : le changement
        // depuis les paramètres était le chemin permissif qui les contournait.
        $test->throws(
            'un code secret faible est refusé',
            ForbiddenException::class,
            static fn () => $account->changeSecretCode($userId, $newPassword, '777'),
        );

        $test->throws(
            'un code secret en suite est refusé',
            ForbiddenException::class,
            static fn () => $account->changeSecretCode($userId, $newPassword, '12345678'),
        );

        $test->throws(
            'un mot de passe faible est refusé',
            ForbiddenException::class,
            static fn () => $account->changePassword($userId, $newPassword, 'aaaaaaaaaaaaaa'),
        );

        // Zéro initial conservé : « 06651213 » et « 6651213 » sont deux codes
        // différents, et la normalisation par (int) les confondait.
        $account->changeSecretCode($userId, $newPassword, '06651213');

        $test->assert(
            'connexion avec le nouveau code secret',
            $auth->attempt($name, $newPassword, '06651213') !== null,
        );
        $auth->logout();

        $test->assert(
            'l’ancien code secret ne vaut plus',
            $auth->attempt($name, $newPassword, $secretCode) === null,
        );

        // --- Codes de récupération -------------------------------------------------
        $anciens = $recoveryCodes->remainingFor($userId);
        $nouveaux = $account->regenerateRecoveryCodes($userId, $newPassword);

        $test->same('un lot complet est régénéré', $anciens, count($nouveaux));
        $test->assert('un code du nouveau lot fonctionne', $recoveryCodes->consume($userId, $nouveaux[0]));

        // --- Clé d'announce ---------------------------------------------------------
        $ancienPasskey = $credentials->passkey($userId);
        $nouveauPasskey = $account->regeneratePasskey($userId, $newPassword);

        $test->assert('la clé a changé', $ancienPasskey !== $nouveauPasskey);
        $test->same('la clé fait 64 caractères', 64, strlen($nouveauPasskey));
        $test->same('la clé est bien enregistrée', $nouveauPasskey, $credentials->passkey($userId));

        // La clé vit dans deux bases : ne changer que celle du site laissait
        // l'ancienne active au tracker et refusait la nouvelle — l'exact
        // contraire d'une révocation.
        $dernierAppel = $trackerHttp->calls[count($trackerHttp->calls) - 1] ?? [];
        $test->same(
            'la nouvelle clé est poussée au tracker',
            $nouveauPasskey,
            $dernierAppel['payload']['users'][0]['passkey'] ?? null,
        );

        // Tracker muet : rien ne doit changer, plutôt qu'une révocation à
        // moitié faite dont personne ne saurait quelle clé est active.
        $trackerHttp->next = ['ok' => false, 'status' => 0, 'body' => ''];
        $refus = false;

        try {
            $account->regeneratePasskey($userId, $newPassword);
        } catch (\AtlasTorrent\Core\Exceptions\ForbiddenException) {
            $refus = true;
        }

        $test->assert('tracker muet : la révocation échoue franchement', $refus);
        $test->same(
            'tracker muet : la clé du site est restée la même',
            $nouveauPasskey,
            $credentials->passkey($userId),
        );

        $trackerHttp->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];

        // --- Profil -------------------------------------------------------------------
        $account->updateProfile($userId, '  Ma signature  ');
        $test->same('signature enregistrée et détourée', 'Ma signature', $users->findById($userId)?->signature);

        $account->updateProfile($userId, '   ');
        $test->same('une signature vide devient nulle', null, $users->findById($userId)?->signature);

        // --- Préférences ---------------------------------------------------------------
        $test->same(
            'un défaut s’applique sans ligne en base',
            '1',
            $preferences->get($userId, 'notify.message'),
        );

        // Les cases décochées n'arrivent pas dans la requête : c'est le catalogue
        // qui est parcouru, pas l'entrée.
        $preferences->saveGroup($userId, 'notifications', ['notify_forum_reply' => '1']);

        $test->assert('une case cochée est retenue', $preferences->enabled($userId, 'notify.forum_reply'));
        $test->assert('une case absente vaut désactivée', !$preferences->enabled($userId, 'notify.message'));

        $test->same('le thème sombre est le défaut', 'dark', $preferences->get($userId, 'display.theme'));
        $test->same('le chat est maximisé par défaut', 'max', $preferences->get($userId, 'display.chat_size'));
        $test->assert('le choix fenêtre est accepté', $preferences->set($userId, 'display.chat_size', 'normal'));
        $test->same('le choix fenêtre est mémorisé', 'normal', $preferences->get($userId, 'display.chat_size'));
        $test->assert('une taille inconnue est refusée', !$preferences->set($userId, 'display.chat_size', 'gigantesque'));
        $test->same('une taille refusée ne remplace pas la valeur', 'normal', $preferences->get($userId, 'display.chat_size'));

        // Une valeur hors catalogue est ramenée au défaut plutôt qu'écrite.
        $preferences->saveGroup($userId, 'privacy', ['privacy_messages_from' => 'n_importe_quoi']);

        $test->same(
            'une valeur inconnue retombe sur le défaut',
            'all',
            $preferences->get($userId, 'privacy.messages_from'),
        );

        $preferences->saveGroup($userId, 'privacy', ['privacy_messages_from' => 'none']);
        $test->same('un choix valide est retenu', 'none', $preferences->get($userId, 'privacy.messages_from'));

        // Une notification refusée n'est pas créée du tout.
        $notifications = new NotificationRepository($connection);
        $notifier = new NotificationService($notifications, $preferences);

        $avant = $notifications->unreadCount($userId);
        $notifier->notify($userId, 'message', 'Test', '/messages/1', null, 'conversation', 1);

        $test->same(
            'une notification refusée n’est jamais créée',
            $avant,
            $notifications->unreadCount($userId),
        );

        $preferences->saveGroup($userId, 'notifications', ['notify_message' => '1']);
        $notifier->notify($userId, 'message', 'Test', '/messages/2', null, 'conversation', 2);

        $test->assert(
            'une notification acceptée passe',
            $notifications->unreadCount($userId) > $avant,
        );
        // --- Jetons d'API ---------------------------------------------------------
        $tokens = new \AtlasTorrent\Services\ApiTokenService(
            new \AtlasTorrent\Repositories\ApiTokenRepository($connection),
        );

        $test->throws(
            'un jeton sans nom est refusé',
            ForbiddenException::class,
            fn () => $tokens->create($userId, '   '),
        );

        $cree = $tokens->create($userId, 'Mon application');

        $test->assert('le jeton porte le préfixe du site', str_starts_with($cree['token'], 'atlas_'));
        $test->same('un jeton actif', 1, count($tokens->activeFor($userId)));

        // Le jeton en clair ne doit exister nulle part en base.
        $test->same(
            'seule l’empreinte est conservée',
            0,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `api_tokens` WHERE `token_hash` = :t',
                ['t' => $cree['token']],
            ),
        );

        $test->same('le jeton authentifie son porteur', $userId, $tokens->authenticate($cree['token']));
        $test->same('un jeton inventé n’authentifie personne', null, $tokens->authenticate('atlas_inexistant'));
        $test->same('une valeur sans préfixe est écartée', null, $tokens->authenticate('nimportequoi'));

        $id = (int) $tokens->activeFor($userId)[0]['id'];
        $tokens->revoke($id, $userId);

        $test->same('plus de jeton actif après révocation', 0, count($tokens->activeFor($userId)));
        $test->same('un jeton révoqué n’authentifie plus', null, $tokens->authenticate($cree['token']));

        $test->throws(
            'révoquer deux fois est refusé',
            ForbiddenException::class,
            fn () => $tokens->revoke($id, $userId),
        );
        $newName = $name . '_renamed';
        $test->throws(
            'le changement de pseudo exige le code secret',
            ForbiddenException::class,
            fn () => $account->changeUsername($userId, $newName, $newPassword, '789', $auth),
        );
        $test->throws(
            'le changement de pseudo refuse les noms réservés',
            ForbiddenException::class,
            fn () => $account->changeUsername($userId, 'admin', $newPassword, '06651213', $auth),
        );
        $account->changeUsername($userId, $newName, $newPassword, '06651213', $auth);
        $test->same('le nouveau pseudo conserve le compte', $userId, $auth->verifyCredentials($newName, $newPassword, '06651213'));
        $test->same('l’ancien pseudo ne permet plus la connexion', null, $auth->verifyCredentials($name, $newPassword, '06651213'));
        $test->assert('l’ancien pseudo reste indisponible, quelle que soit la casse', $users->usernameExists(strtoupper($name)));
        $test->throws(
            'l’inscription ne peut pas reprendre un ancien pseudo',
            ForbiddenException::class,
            fn () => $auth->register(strtoupper($name), $password, $secretCode),
        );
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
        $connection->execute('DELETE FROM `reserved_former_usernames` WHERE `username_canonical` = :name', ['name' => $name]);

        foreach (glob($mediaDir . '/*.webp') ?: [] as $file) {
            @unlink($file);
        }
    }
};
