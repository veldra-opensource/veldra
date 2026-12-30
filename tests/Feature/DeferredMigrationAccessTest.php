<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Middleware\RequireDeferredMigration;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Support\ExplicitOff;

/**
 * Accès à la page « À compléter » : introuvable tant qu'elle n'est pas
 * activée, réservée aux administrateurs côté serveur ensuite, et la valeur
 * qui l'ouvre aux membres doit être écrite sans ambiguïté.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    // --- Réglages : fermé par défaut, ouvert seulement par un « false » explicite ---
    $test->suite('Page « À compléter » : réglages');

    // La règle est testée sur la valeur lue, pas sur l'environnement : sur GitHub
    // le .env copié de .env.example impose sa propre valeur, que putenv() ne
    // supplante pas.
    $reglage = static fn (mixed $valeur): bool => !ExplicitOff::is($valeur);

    $test->same('par défaut, la page est désactivée', false, (bool) ($config->get('migration.deferred_enabled')));
    $test->same('par défaut, réservée aux administrateurs', true, (bool) $config->get('migration.deferred_admin_only'));
    foreach (['true', '1', 'oui', 'yes', 'n\'importe quoi', true, 1] as $valeur) {
        $test->same('« ' . var_export($valeur, true) . ' » garde la page réservée', true, $reglage($valeur));
    }
    foreach (['false', '0', 'off', 'no', ' FALSE ', '', false, 0] as $valeur) {
        $test->same('« ' . var_export($valeur, true) . ' » ouvre la page aux membres', false, $reglage($valeur));
    }

    // --- Garde côté serveur ---
    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Page « À compléter » : garde (ignoré — base injoignable)');

        return;
    }

    $test->suite('Page « À compléter » : garde côté serveur');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);
    $users = new UserRepository($connection);
    $roles = new RoleRepository($connection);
    $session = new InMemorySession();
    $auth = new AuthService(
        $users,
        new UserCredentialRepository($connection),
        $roles,
        new RecoveryCodeService(
            $connection,
            $hash,
            new \AtlasTorrent\Repositories\RecoveryCodeRepository($connection),
            new SettingRepository($connection),
        ),
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new SettingRepository($connection),
    );
    $permissions = new PermissionService(new PermissionRepository($connection), $roles, $cache, $config);
    $garde = new RequireDeferredMigration($auth, $permissions, $session, $config);

    $suffixe = bin2hex(random_bytes(3));
    $password = 'une-phrase-de-passe-solide';
    $auth->register('defadmin_' . $suffixe, $password);
    $adminId = (int) $users->findByUsername('defadmin_' . $suffixe)?->id;
    $auth->register('defmembre_' . $suffixe, $password);
    $membreId = (int) $users->findByUsername('defmembre_' . $suffixe)?->id;

    foreach ([[$adminId, 'administrator'], [$membreId, 'member']] as [$id, $role]) {
        $connection->execute(
            'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
            ['role' => (int) $roles->idByName($role), 'id' => $id],
        );
    }

    $passe = static fn (): Response => new Response('ok');
    $essai = static function () use ($garde, $passe): string {
        try {
            return $garde->handle(Request::create('GET', '/migration/completer'), $passe)->content() === 'ok' ? 'passe' : 'bloquée';
        } catch (NotFoundException) {
            return 'introuvable';
        } catch (ForbiddenException) {
            return 'refusée';
        }
    };

    $se = static function (int $id) use ($auth, $session): void {
        $auth->login($id);
        $session->put('2fa_verified_at', time());
    };

    $config->set('migration.deferred_enabled', false);
    $config->set('migration.deferred_admin_only', true);
    $se($adminId);
    $test->same('désactivée : introuvable, même pour un administrateur', 'introuvable', $essai());

    $config->set('migration.deferred_enabled', true);
    $se($adminId);
    $test->same('activée et réservée : un administrateur passe', 'passe', $essai());
    $se($membreId);
    $test->same('activée et réservée : un membre est refusé', 'refusée', $essai());

    $config->set('migration.deferred_admin_only', false);
    $test->same('ouverte aux membres : un membre passe', 'passe', $essai());

    $config->set('migration.deferred_enabled', false);
    $test->same('ouverte mais désactivée : introuvable', 'introuvable', $essai());
};
