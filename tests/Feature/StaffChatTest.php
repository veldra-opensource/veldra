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
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\StaffMessageRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Staff\StaffChatService;

/**
 * Chat interne du staff.
 *
 * Le fil doit rester réservé aux rôles détenteurs de `staff.chat` : un membre
 * ordinaire n'y a pas accès, l'auteur retire son propre message, le staff
 * élargi retire n'importe lequel, et un message vide ne part pas.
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
        $test->suite('Chat du staff (ignoré — base injoignable)');

        return;
    }

    $test->suite('Chat du staff');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $permissions = new PermissionRepository($connection);
    $messages = new StaffMessageRepository($connection, new \AtlasTorrent\Services\EncryptionService($config));
    $chat = new StaffChatService($messages);

    $auth = new AuthService(
        $users,
        $credentials,
        $roles,
        new RecoveryCodeService(
            $connection,
            $hash,
            new \AtlasTorrent\Repositories\RecoveryCodeRepository($connection),
            new SettingRepository($connection),
        ),
        new PasskeyGenerator($config),
        $hash,
        new InMemorySession(),
        new Csrf(new InMemorySession()),
        $connection,
        new SettingRepository($connection),
    );

    $adminName = 'staff_' . bin2hex(random_bytes(3));
    $memberName = 'membre_' . bin2hex(random_bytes(3));
    $password = 'une-phrase-de-passe-solide';

    // Comptes créés au niveau le plus bas, puis promus au rôle voulu : la
    // permission `staff.chat` ne doit venir que du rôle, pas du seeder.
    $auth->register($adminName, $password);
    $auth->register($memberName, $password);

    $admin = $users->findByUsername($adminName);
    $member = $users->findByUsername($memberName);
    $adminId = (int) $admin?->id;
    $memberId = (int) $member?->id;

    $adminRoleId = (int) $roles->idByName('administrator');
    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
        ['role' => $adminRoleId, 'id' => $adminId],
    );

    $cleanup = static function () use ($connection, $adminId, $memberId): void {
        $connection->execute('DELETE FROM `staff_messages` WHERE `author_id` IN (:a, :b)', ['a' => $adminId, 'b' => $memberId]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $adminId, 'b' => $memberId]);
    };

    try {
        $test->assert(
            'un administrateur détient staff.chat',
            in_array('staff.chat', $permissions->effectiveFor($adminId), true),
        );
        $test->assert(
            'un membre ordinaire ne détient pas staff.chat',
            !in_array('staff.chat', $permissions->effectiveFor($memberId), true),
        );

        $messageId = $chat->post($adminId, 'Premier message du fil.');
        $test->assert(
            'le message est déposé dans le fil',
            $messages->recent(10)[0]['id'] === $messageId,
        );

        $test->throws(
            'un message vide ne part pas',
            ForbiddenException::class,
            fn () => $chat->post($adminId, '   '),
        );

        $test->assert(
            'l’auteur retire son propre message',
            $chat->remove($messageId, $adminId, false),
        );
        $test->assert(
            'le message retiré a disparu du fil',
            !in_array($messageId, array_column($messages->recent(10), 'id'), true),
        );

        $again = $chat->post($adminId, 'Un autre échange.');
        $test->assert(
            'un second compte sans admin.access ne retire pas un message étranger',
            !$chat->remove($again, $memberId, false),
        );
        $test->assert(
            'le staff élargi (admin.access) retire n’importe quel message',
            $chat->remove($again, $adminId, true),
        );
    } finally {
        $cleanup();
    }
};
