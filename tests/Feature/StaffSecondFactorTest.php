<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\StaffSecondFactorGuard;
use AtlasTorrent\Services\TotpService;

/**
 * Le mot de passe seul ne lie pas de téléphone à un compte staff, et ne lui
 * fabrique pas de codes de récupération neufs.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `user_totp`');
    } catch (DatabaseException) {
        $test->suite('Second facteur du staff (ignorée — base absente)');

        return;
    }

    $test->suite('Second facteur du staff : preuve en plus du mot de passe');
    $hash = $container->make(Hash::class);
    $guard = $container->make(StaffSecondFactorGuard::class);
    $codes = $container->make(RecoveryCodeService::class);
    $totp = $container->make(TotpService::class);
    $container->make(PermissionService::class)->forgetAll();

    $creer = static function (string $role) use ($connection, $hash): int {
        $nom = 'sfg_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => $hash->make('Phrase de passe du test 42'), 's' => $hash->make('inutilise'),
                'k' => bin2hex(random_bytes(32)), 'r' => $role,
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);
    };

    $refuse = static function (callable $action): bool {
        try {
            $action();
        } catch (ForbiddenException) {
            return true;
        }

        return false;
    };

    $membreId = $creer('member');
    $adminId = $creer('administrator');

    // Membre ordinaire : rien de plus que le mot de passe.
    $test->same('membre : pas de code exigé pour le TOTP', false, $guard->enrolmentNeedsRecoveryCode($membreId));
    $test->same('membre : régénération sans preuve', 'none', $guard->regenerationProof($membreId));
    $test->same('membre : activation acceptée sans code', false, $refuse(fn () => $guard->assertCanBeginTotp($membreId, '')));

    // Staff sans TOTP : un code de récupération est exigé, et consommé.
    $lot = $codes->generateFor($adminId);
    $test->same('staff sans TOTP : code exigé', true, $guard->enrolmentNeedsRecoveryCode($adminId));
    $test->same('staff : activation refusée sans code', true, $refuse(fn () => $guard->assertCanBeginTotp($adminId, '')));
    $test->same('staff : activation refusée avec un faux code', true, $refuse(fn () => $guard->assertCanBeginTotp($adminId, 'AAAA-BBBB-CCCC')));
    $test->same('staff : activation acceptée avec un vrai code', false, $refuse(fn () => $guard->assertCanBeginTotp($adminId, $lot[0])));
    $test->same('le code utilisé est consommé', count($lot) - 1, $codes->remainingFor($adminId));
    $test->same('un code ne sert qu’une fois', true, $refuse(fn () => $guard->assertCanBeginTotp($adminId, $lot[0])));

    // Staff sans TOTP : régénérer exige un code actuel.
    $test->same('staff sans TOTP : régénération par code', 'recovery', $guard->regenerationProof($adminId));
    $test->same('régénération refusée sans code', true, $refuse(fn () => $guard->assertCanRegenerateCodes($adminId, '')));
    $test->same('régénération acceptée avec un code', false, $refuse(fn () => $guard->assertCanRegenerateCodes($adminId, $lot[1])));

    // Staff avec TOTP : régénérer exige le code de l'application.
    $secret = $totp->begin($adminId);
    $totp->confirm($adminId, TotpService::codeAt($secret, intdiv(time(), TotpService::PERIOD) - 1));
    $test->same('staff avec TOTP : plus de code exigé pour l’activer', false, $guard->enrolmentNeedsRecoveryCode($adminId));
    $test->same('staff avec TOTP : régénération par TOTP', 'totp', $guard->regenerationProof($adminId));
    $test->same('régénération refusée avec un code de récupération', true, $refuse(fn () => $guard->assertCanRegenerateCodes($adminId, $lot[2])));
    $test->same(
        'régénération acceptée avec le code TOTP',
        false,
        $refuse(fn () => $guard->assertCanRegenerateCodes($adminId, TotpService::codeAt($secret, intdiv(time(), TotpService::PERIOD)))),
    );

    $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $membreId, 'b' => $adminId]);
};
