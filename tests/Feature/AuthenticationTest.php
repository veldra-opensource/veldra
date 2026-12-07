<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\LoginThrottle;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Parcours d'authentification, contre la base réelle.
 *
 * Chaque exécution crée puis supprime ses propres comptes : la suite peut être
 * relancée indéfiniment sans laisser de résidu.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    // Sans base joignable, on saute les tests fonctionnels plutôt que d'échouer :
    // la suite unitaire doit rester utilisable sur un poste sans serveur MySQL.
    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Authentification (ignorée — base injoignable)');

        return;
    }

    $test->suite('Authentification');

    $cache = new ArrayCache();

    // Coût de hachage réduit : la suite doit rester rapide. La production
    // utilise les valeurs de config/security.php.
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $permissions = new PermissionRepository($connection);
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

    $username = 'test_' . bin2hex(random_bytes(4));
    $password = 'une-phrase-de-passe-solide';
    $secretCode = '42424242';

    $codes = $auth->register($username, $password, $secretCode);

    $test->assert('inscription : compte créé', $users->usernameExists($username));
    $test->same('inscription : 8 codes de récupération', 8, count($codes));

    $user = $users->findByUsername($username);
    $test->assert('inscription : rôle « nouveau membre »', $user?->primaryRoleId === $roles->idByName('newcomer'));
    $test->same('inscription : aucune restriction', 0, $user?->restrictionLevel);
    $test->same('inscription : passkey de 64 caractères', 64, strlen((string) $credentials->passkey((int) $user?->id)));

    // Les secrets ne doivent jamais être lisibles en base.
    $stored = $connection->selectOne(
        'SELECT `password_hash`, `secret_code_hash` FROM `users` WHERE `username_canonical` = :u',
        ['u' => UserRepository::canonicalize($username)],
    );

    $test->assert('secrets hachés en Argon2id', str_starts_with((string) $stored['password_hash'], '$argon2id$'));
    $test->assert('code secret haché', str_starts_with((string) $stored['secret_code_hash'], '$argon2id$'));
    $test->assert('mot de passe illisible en base', !str_contains((string) $stored['password_hash'], $password));

    // Le modèle exposé aux vues ne doit porter aucun secret.
    $test->assert(
        'le modèle User n\'expose aucun secret',
        !property_exists($user, 'passwordHash') && !property_exists($user, 'secretCodeHash')
            && !property_exists($user, 'passkey'),
    );

    $test->assert('connexion : identifiants corrects', $auth->attempt($username, $password, $secretCode) !== null);
    $test->assert('connexion : session ouverte', $auth->check());

    $auth->logout();
    $test->assert('déconnexion : session fermée', !$auth->check());

    $test->assert('rejet : mot de passe faux', $auth->attempt($username, 'mauvais-mot-de-passe', $secretCode) === null);
    $test->assert('rejet : code secret faux', $auth->attempt($username, $password, '11111111') === null);
    $test->assert('rejet : pseudo inexistant', $auth->attempt('absent_' . $username, $password, $secretCode) === null);
    $test->assert('aucune session après un rejet', !$auth->check());

    $test->assert(
        'pseudo insensible à la casse',
        $auth->attempt(strtoupper($username), $password, $secretCode) !== null,
    );
    $auth->logout();

    $test->assert(
        'code secret : zéros initiaux tolérés',
        $auth->attempt($username, $password, '0' . $secretCode) !== null,
    );
    $auth->logout();

    $test->assert(
        'unicité du pseudo insensible à la casse',
        $users->usernameExists(strtoupper($username)),
    );

    // Codes de récupération : usage unique.
    $recovery = new RecoveryCodeService(
            $connection,
            $hash,
            new \AtlasTorrent\Repositories\RecoveryCodeRepository($connection),
            new \AtlasTorrent\Repositories\SettingRepository($connection),
        );
    $userId = (int) $users->findByUsername($username)?->id;

    $test->same('codes disponibles', 8, $recovery->remainingFor($userId));
    $test->assert('code valide consommé', $recovery->consume($userId, $codes[0]));
    $test->same('un code de moins', 7, $recovery->remainingFor($userId));
    $test->assert('même code refusé deux fois', !$recovery->consume($userId, $codes[0]));
    $test->assert('code inconnu refusé', !$recovery->consume($userId, 'AAAA-BBBB-CCCC'));
    $test->assert('code accepté sans tirets ni casse', $recovery->consume($userId, strtolower(str_replace('-', '', $codes[1]))));

    $test->suite('Permissions');

    $permissionService = new PermissionService($permissions, $roles, new ArrayCache(), $config);

    $test->assert('nouveau membre peut consulter les torrents', $permissionService->has($userId, 'torrent.view'));
    $test->assert('nouveau membre peut télécharger', $permissionService->has($userId, 'torrent.download'));
    $test->assert('nouveau membre ne peut pas publier', !$permissionService->has($userId, 'torrent.upload'));
    $test->assert('nouveau membre n\'accède pas à l\'administration', !$permissionService->has($userId, 'admin.access'));

    $test->assert('visiteur peut voir le forum', $permissionService->has(null, 'forum.view'));
    $test->assert('visiteur ne peut pas répondre', !$permissionService->has(null, 'forum.reply'));
    $test->assert('visiteur ne peut pas télécharger', !$permissionService->has(null, 'torrent.download'));

    // Un refus individuel doit l'emporter sur le droit accordé par le rôle.
    $permissionId = (int) $connection->scalar(
        'SELECT `id` FROM `permissions` WHERE `name` = :n',
        ['n' => 'torrent.download'],
    );

    $connection->execute(
        'INSERT INTO `user_permissions` (`user_id`, `permission_id`, `granted`) VALUES (:u, :p, 0)',
        ['u' => $userId, 'p' => $permissionId],
    );

    $fresh = new PermissionService($permissions, $roles, new ArrayCache(), $config);
    $test->assert('un refus individuel l\'emporte sur le rôle', !$fresh->has($userId, 'torrent.download'));

    // Hiérarchie des rôles (DATABASE.md).
    $ownerId = (int) $roles->idByName('owner');
    $adminId = (int) $roles->idByName('administrator');
    $memberId = (int) $roles->idByName('member');

    $test->assert('propriétaire prime sur administrateur', $permissionService->outranks($ownerId, $adminId));
    $test->assert('administrateur ne prime pas sur propriétaire', !$permissionService->outranks($adminId, $ownerId));
    $test->assert('administrateur prime sur membre', $permissionService->outranks($adminId, $memberId));
    $test->assert('un rôle ne se prime pas lui-même', !$permissionService->outranks($memberId, $memberId));

    $test->suite('Limitation des tentatives');

    $cacheThrottle = new ArrayCache();
    $throttle = new LoginThrottle(new RateLimiter($cacheThrottle), $config, $cacheThrottle, $users);
    $request = Request::create('POST', '/connexion', [], [], ['REMOTE_ADDR' => '203.0.113.10']);
    $other = Request::create('POST', '/connexion', [], [], ['REMOTE_ADDR' => '203.0.113.99']);

    $max = (int) $config->get('security.auth.max_attempts', 3);

    $test->same('trois tentatives avant blocage', 3, $max);

    for ($i = 0; $i < $max; ++$i) {
        $throttle->recordFailure('cible_' . $username, $request);
    }

    $test->assert('blocage après le quota', $throttle->tooManyAttempts('cible_' . $username, $request));

    // Le message annonce le temps qui reste, pas la fenêtre entière : le
    // compteur n'étant pas repoussé, les deux divergent dès la seconde
    // suivante.
    $restant = $throttle->secondsUntilRetry('cible_' . $username);
    $fenetre = (int) $config->get('security.auth.decay_seconds', 900);

    $test->assert('le délai annoncé est celui qui reste', $restant > 0 && $restant <= $fenetre);

    // La connexion et la récupération partagent le compteur : un compte bloqué
    // d'un côté doit l'être de l'autre, sinon le mur a une porte.
    $test->assert(
        'le blocage vaut aussi pour la récupération',
        $throttle->tooManyAttempts('cible_' . $username, $other),
    );

    // Un autre compte, depuis une autre origine, ne doit pas être affecté.
    $test->assert(
        'un autre compte reste accessible',
        !$throttle->tooManyAttempts('autre_' . $username, $other),
    );

    $throttle->clear('cible_' . $username);
    $test->assert('déblocage après réussite', !$throttle->tooManyAttempts('cible_' . $username, $request));
    $test->same(
        'l’heure de réouverture est oubliée avec le compteur',
        $fenetre,
        $throttle->secondsUntilRetry('cible_' . $username),
    );

    // Nettoyage : la suite ne doit rien laisser derrière elle.
    $connection->execute(
        'DELETE FROM `users` WHERE `username_canonical` = :u',
        ['u' => UserRepository::canonicalize($username)],
    );

    $test->assert('nettoyage du compte de test', !$users->usernameExists($username));
};
