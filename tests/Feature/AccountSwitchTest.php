<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\RecoveryCodeRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AccountSwitchService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Bouton « Switch » : plusieurs comptes connectés, bascule sans mot de passe.
 *
 * Chaque exécution crée puis supprime ses propres comptes.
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
        $test->suite('Changement de compte (ignorée — base injoignable)');

        return;
    }

    $test->suite('Changement de compte');

    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], new ArrayCache());
    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
    $settings = new SettingRepository($connection);
    $session = new InMemorySession();
    $csrf = new Csrf($session);

    $auth = new AuthService(
        $users,
        $credentials,
        new RoleRepository($connection),
        new RecoveryCodeService($connection, $hash, new RecoveryCodeRepository($connection), $settings),
        new PasskeyGenerator($config),
        $hash,
        $session,
        $csrf,
        $connection,
        $settings,
    );

    $switcher = new AccountSwitchService($auth, $session, $credentials, $users, $config);

    $suffix = bin2hex(random_bytes(4));
    $password = 'une-phrase-de-passe-solide';
    $ids = [];

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $lettre) {
        $auth->register('switch_' . $lettre . '_' . $suffix, $password);
        $ids[$lettre] = (int) $users->findByUsername('switch_' . $lettre . '_' . $suffix)?->id;
    }

    try {
        $auth->login($ids['a']);
        $session->put('2fa_verified_at', time());
        $session->put('owner_console_unlocked_at', time());
        $jetonA = $csrf->token();

        $switcher->addVerified($ids['b']);

        $test->same('ajout : le nouveau compte devient actif', $ids['b'], $auth->id());
        $test->same('ajout : le premier compte reste disponible', [$ids['a']], array_map(
            static fn ($u): int => $u->id,
            $switcher->otherAccounts(),
        ));
        $test->assert('ajout : la re-vérification du code secret ne suit pas', !$session->has('2fa_verified_at'));
        $test->assert('ajout : la console déverrouillée ne suit pas', !$session->has('owner_console_unlocked_at'));
        $test->assert('ajout : nouveau jeton CSRF', $csrf->token() !== $jetonA);

        $test->assert('bascule : retour au premier compte', $switcher->switchTo($ids['a']));
        $test->same('bascule : compte actif', $ids['a'], $auth->id());
        $test->same('bascule : le second compte reste disponible', [$ids['b']], array_map(
            static fn ($u): int => $u->id,
            $switcher->otherAccounts(),
        ));

        $test->assert('bascule refusée vers un compte jamais connecté ici', !$switcher->switchTo($ids['c']));
        $test->same('le refus ne change pas de compte', $ids['a'], $auth->id());

        // Mot de passe changé (réinitialisation, réglages) : plus de bascule
        // sans le nouveau mot de passe.
        $credentials->updatePasswordHash($ids['b'], $hash->make('un-tout-autre-mot-de-passe'));
        $test->assert('bascule refusée après changement de mot de passe', !$switcher->switchTo($ids['b']));
        $test->same('le compte changé sort de la liste', [], $switcher->otherAccounts());
        $test->same('toujours sur le premier compte', $ids['a'], $auth->id());

        $switcher->addVerified($ids['c']);
        $switcher->remove($ids['a']);
        $test->same('retirer : le compte disparaît de la liste', [], $switcher->otherAccounts());
        $test->same('retirer : le compte actif ne change pas', $ids['c'], $auth->id());

        // Plafond : jamais plus de MAX_ACCOUNTS comptes en tout.
        foreach (['a', 'b', 'd', 'e', 'f'] as $lettre) {
            $switcher->addVerified($ids[$lettre]);
        }
        $test->same(
            'plafond : ' . AccountSwitchService::MAX_ACCOUNTS . ' comptes au plus',
            AccountSwitchService::MAX_ACCOUNTS - 1,
            count($switcher->otherAccounts()),
        );
        $test->assert('plafond : plus d’ajout possible', !$switcher->canAddAccount());

        $auth->logout();
        $test->same('déconnexion : tous les comptes sont fermés', [], $switcher->otherAccounts());
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
    }
};
