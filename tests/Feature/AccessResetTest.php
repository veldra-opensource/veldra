<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AccountRecoveryService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Staff\AccessResetService;

/**
 * Réinitialisation de l'accès par le staff : hiérarchie respectée, code unique,
 * et le membre reprend la main avec son pseudo et ce code.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `user_recovery_codes`');
    } catch (DatabaseException) {
        $test->suite('Réinitialisation d’accès par le staff (ignorée — base absente)');

        return;
    }

    $test->suite('Réinitialisation d’accès par le staff');
    $hash = $container->make(Hash::class);
    $service = $container->make(AccessResetService::class);

    $creer = static function (string $role) use ($connection, $hash): array {
        $nom = 'rst_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => $hash->make('Ancienne phrase de passe 42'), 's' => $hash->make('inutilise'),
                'k' => bin2hex(random_bytes(32)), 'r' => $role,
            ],
        );

        return [$nom, (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom])];
    };

    [, $adminId] = $creer('administrator');
    [$membre, $membreId] = $creer('member');
    [, $autreAdminId] = $creer('administrator');
    [, $moderateurId] = $creer('global_moderator');

    // Hiérarchie : un administrateur peut agir sur un membre, pas sur lui-même ni sur un pair.
    $test->same('admin → membre autorisé', true, $service->canReset($adminId, $membreId));
    $test->same('admin → lui-même refusé', false, $service->canReset($adminId, $adminId));
    $test->same('admin → admin de même rang refusé', false, $service->canReset($adminId, $autreAdminId));
    $test->same('modérateur → membre refusé (pas de user.manage_roles)', false, $service->canReset($moderateurId, $membreId));
    $test->same('membre → admin refusé', false, $service->canReset($membreId, $adminId));

    $refuse = false;
    try {
        $service->issue($membreId, $adminId);
    } catch (ForbiddenException) {
        $refuse = true;
    }
    $test->same('émission refusée sans droit', true, $refuse);

    // Le membre avait des codes : ils sont tous remplacés par un seul.
    $container->make(RecoveryCodeService::class)->generateFor($membreId);
    $test->same('8 codes avant', 8, $container->make(RecoveryCodeService::class)->remainingFor($membreId));

    $code = $service->issue($adminId, $membreId);
    $test->same('un seul code après', 1, $container->make(RecoveryCodeService::class)->remainingFor($membreId));

    // Le membre reprend la main : pseudo + code → nouveau mot de passe.
    $recovery = $container->make(AccountRecoveryService::class);
    $recovery->resetPasswordWithRecoveryCode($membre, $code, 'Nouvelle phrase de passe 77');
    $test->same('ancien mot de passe invalide', null, $container->make(AtlasTorrent\Services\AuthService::class)->verifyCredentials($membre, 'Ancienne phrase de passe 42'));
    $test->same('nouveau mot de passe valide', $membreId, $container->make(AtlasTorrent\Services\AuthService::class)->verifyCredentials($membre, 'Nouvelle phrase de passe 77'));

    $rejoue = false;
    try {
        $recovery->resetPasswordWithRecoveryCode($membre, $code, 'Autre phrase de passe 88');
    } catch (ForbiddenException) {
        $rejoue = true;
    }
    $test->same('code à usage unique', true, $rejoue);

    $journal = (int) $connection->scalar(
        "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'user.access_reset' AND `target_id` = :t",
        ['t' => $membreId],
    );
    $test->same('émission consignée au journal', 1, $journal);

    $connection->execute('DELETE FROM `moderation_log` WHERE `target_id` = :t', ['t' => $membreId]);
    $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b, :c, :d)', ['a' => $adminId, 'b' => $membreId, 'c' => $autreAdminId, 'd' => $moderateurId]);
};
