<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\InvitationRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\InvitationService;
use AtlasTorrent\Services\PermissionService;

/**
 * Invitations.
 *
 * La propriété qui compte : une invitation n'ouvre qu'une seule porte. Le reste
 * — crédit, expiration, révocation — n'est là que pour la rendre gouvernable.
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
        $test->suite('Invitations (ignoré — base injoignable)');

        return;
    }

    $test->suite('Invitations');

    $users = new UserRepository($connection);
    $invitationsRepo = new InvitationRepository($connection);
    $settings = new SettingRepository($connection);

    $service = new InvitationService(
        $invitationsRepo,
        $users,
        $settings,
        new PermissionService(
            new PermissionRepository($connection),
            new RoleRepository($connection),
            new ArrayCache(),
            $config,
        ),
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        ),
        new RoleRepository($connection),
        $connection,
    );

    $creer = static function (string $role) use ($connection): int {
        $nom = 'inv_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`,
                                  `passkey`, `primary_role_id`)
             VALUES (:n, :c, :h, :h2, :p, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'n' => $nom, 'c' => $nom, 'h' => 'x', 'h2' => 'x',
                'p' => bin2hex(random_bytes(32)), 'r' => $role,
            ],
        );

        return $connection->lastInsertId();
    };

    // « power_user » détient user.invite, « member » ne l'a pas.
    $parrain = $creer('power_user');
    $sansDroit = $creer('member');
    $filleul = $creer('member');
    $admin = $creer('head_administrator');

    $reglageInitial = $settings->value('site.invite_only');

    try {
        $app = require $basePath . '/bootstrap/app.php';
        $container = (new ReflectionProperty($app, 'container'))->getValue($app);
        $auth = $container->make(\AtlasTorrent\Services\AuthService::class);
        $registrationName = 'inscription_' . bin2hex(random_bytes(4));
        $test->throws('un échec de finalisation annule l’inscription', ForbiddenException::class,
            static fn () => $auth->register(
                $registrationName,
                'Une phrase de passe pour les tests',
                completeRegistration: static function (int $userId): void {
                    throw new ForbiddenException('Finalisation refusée.');
                },
            ));
        try {
            $test->same('aucun compte ne subsiste après le refus', null, $users->findByUsername($registrationName));
        } finally {
            $connection->execute('DELETE FROM users WHERE username = :username', ['username' => $registrationName]);
        }

        $users->setInvites($sansDroit, 1);
        $users->setInvites($admin, 0);
        $codeAdmin = $service->create($admin, null);
        $invitationAdmin = $service->verify($codeAdmin);
        $test->same('admin principal : émission sans crédit', 0, $service->remaining($admin));
        $service->revoke((int) $invitationAdmin['id'], $admin);
        $test->same('admin principal : retrait sans remboursement', 0, $service->remaining($admin));
        // --- Le droit et le crédit sont deux verrous distincts -----------------
        $test->throws(
            'sans la permission, aucune invitation',
            ForbiddenException::class,
            static fn () => $service->create($sansDroit, null),
        );

        $test->throws(
            'avec la permission mais sans crédit, aucune invitation',
            ForbiddenException::class,
            static fn () => $service->create($parrain, null),
        );

        $users->setInvites($parrain, 2);
        $test->same('le crédit est lu', 2, $service->remaining($parrain));

        // --- Émission --------------------------------------------------------------
        $code = $service->create($parrain, 'Pour un ami');

        $test->assert('le code fait 32 caractères hexadécimaux', (bool) preg_match('/^[0-9A-F]{32}$/', $code));
        $test->same('le crédit est décompté', 1, $service->remaining($parrain));
        $test->assert('l’invitation est vérifiable', $service->verify($code) !== null);

        // Un code recopié à la main arrive souvent espacé ou en minuscules.
        $test->assert(
            'la casse et les espaces sont tolérés',
            $service->verify(strtolower(chunk_split($code, 4, ' '))) !== null,
        );

        // --- Usage unique ------------------------------------------------------------
        $test->assert('la première utilisation réussit', $service->consume($code, $filleul));
        $test->assert('la seconde échoue', !$service->consume($code, $filleul));
        $test->same('le code n’est plus vérifiable', null, $service->verify($code));

        // --- Révocation ----------------------------------------------------------------
        $aRetirer = $service->create($parrain, null);
        $ligne = $invitationsRepo->findUsable($aRetirer);

        $test->assert('la révocation réussit', $service->revoke((int) $ligne['id'], $parrain));
        $test->same('le code révoqué est refusé', null, $service->verify($aRetirer));
        $test->assert('le crédit est rendu', $service->remaining($parrain) >= 1);

        $test->assert(
            'une invitation déjà retirée ne se retire pas deux fois',
            !$service->revoke((int) $ligne['id'], $parrain),
        );

        // Un tiers ne révoque pas l'invitation d'un autre.
        $autre = $service->create($parrain, null);
        $ligneAutre = $invitationsRepo->findUsable($autre);

        $test->assert(
            'un autre membre ne peut pas révoquer',
            !$service->revoke((int) $ligneAutre['id'], $sansDroit),
        );

        // --- Réglage du site --------------------------------------------------------------
        $settings->set('site.invite_only', '1');
        $test->assert('le mode sur invitation est lu', $service->inviteOnly());

        $settings->set('site.invite_only', '0');
        $test->assert('et se coupe', !$service->inviteOnly());

        // --- Expiration -----------------------------------------------------------------
        $connection->execute(
            'UPDATE `invitations` SET `expires_at` = :hier WHERE `code` = :code',
            ['hier' => date('Y-m-d H:i:s', time() - 86400), 'code' => $autre],
        );

        $test->same('une invitation expirée est refusée', null, $service->verify($autre));
    } finally {
        $settings->set('site.invite_only', $reglageInitial ?? '0');

        foreach ([$parrain, $sansDroit, $filleul, $admin] as $id) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
    }
};
