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
use AtlasTorrent\Repositories\BadgeRepository;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Staff\AdminCatalogService;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Gestion du catalogue par l'administration.
 *
 * Les gardes du service sont testées directement : slug dupliqué, suppressions
 * qui emporteraient des torrents ou des attributions, critère de badge
 * inconnu. Le filtre « comptes jamais actifs » est couvert par le repository.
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
        $test->suite('Catalogue (ignoré — base injoignable)');

        return;
    }

    $test->suite('Gestion du catalogue');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $permissions = new PermissionRepository($connection);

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

    $categories = new TorrentCategoryRepository($connection);
    $attributes = new TorrentAttributeRepository($connection);
    $badges = new BadgeRepository($connection);
    $log = new ModerationLogService(new ModerationLogRepository($connection), $config);
    $fields = new \AtlasTorrent\Services\Staff\CatalogFormFields();
    $catalog = new AdminCatalogService($categories, $log, $fields);
    $catalogAttributes = new \AtlasTorrent\Services\Staff\AdminAttributeService($attributes, $catalog, $log, $fields);
    $catalogBadges = new \AtlasTorrent\Services\Staff\AdminBadgeService($badges, $log, $fields);

    $adminName = 'catal_' . bin2hex(random_bytes(3));
    $memberName = 'inact_' . bin2hex(random_bytes(3));
    $activeName = 'actif_' . bin2hex(random_bytes(3));
    $password = 'une-phrase-de-passe-solide';

    $auth->register($adminName, $password);
    $auth->register($memberName, $password);
    $auth->register($activeName, $password);

    $admin = $users->findByUsername($adminName);
    $member = $users->findByUsername($memberName);
    $active = $users->findByUsername($activeName);
    $adminId = (int) $admin?->id;
    $memberId = (int) $member?->id;
    $activeId = (int) $active?->id;

    $adminRoleId = (int) $roles->idByName('administrator');
    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
        ['role' => $adminRoleId, 'id' => $adminId],
    );

    // Un compte actif : un octet partagé suffit à le sortir de la liste.
    $connection->execute(
        'UPDATE `users` SET `uploaded` = 1 WHERE `id` = :id',
        ['id' => $activeId],
    );

    $categoryId = 0;
    $groupId = 0;
    $valueId = 0;
    $badgeId = 0;
    $newBadgeId = 0;

    $cleanup = static function () use ($connection, $adminId, $memberId, $activeId, &$categoryId, &$groupId, &$valueId, &$badgeId, &$newBadgeId): void {
        foreach ([$badgeId, $newBadgeId] as $id) {
            if ($id > 0) {
                $connection->execute('DELETE FROM `badges` WHERE `id` = :id', ['id' => $id]);
            }
        }

        if ($valueId > 0) {
            $connection->execute('DELETE FROM `torrent_attribute_values` WHERE `id` = :id', ['id' => $valueId]);
        }

        if ($groupId > 0) {
            $connection->execute('DELETE FROM `torrent_attribute_groups` WHERE `id` = :id', ['id' => $groupId]);
        }

        if ($categoryId > 0) {
            $connection->execute('DELETE FROM `torrent_categories` WHERE `id` = :id', ['id' => $categoryId]);
        }

        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b, :c)', ['a' => $adminId, 'b' => $memberId, 'c' => $activeId]);
    };

    try {
        $test->assert(
            'un administrateur détient admin.catalog',
            in_array('admin.catalog', $permissions->effectiveFor($adminId), true),
        );
        $test->assert(
            'un membre ordinaire ne détient pas admin.catalog',
            !in_array('admin.catalog', $permissions->effectiveFor($memberId), true),
        );

        // --- Catégories -----------------------------------------------------

        $catalog->createCategory(['name' => 'Docus d\'essai'], $adminId);
        $categoryId = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_categories` WHERE `slug` = :s',
            ['s' => 'docus-d-essai'],
        );
        $test->assert(
            'une catégorie se crée, slug généré depuis le nom',
            $categoryId > 0,
        );

        $test->throws(
            'un slug dupliqué est refusé',
            ForbiddenException::class,
            static fn () => $catalog->createCategory(['name' => 'Autre', 'slug' => 'docus-d-essai'], $adminId),
        );

        $catalog->updateCategory($categoryId, ['name' => 'Documentaires', 'position' => '5'], $adminId);
        $test->assert(
            'la catégorie se met à jour',
            $categories->find($categoryId)['name'] === 'Documentaires',
        );

        // Une catégorie du seed porte des torrents : la suppression doit être
        // refusée, pas silencieuse.
        $films = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_categories` WHERE `slug` = :s',
            ['s' => 'films'],
        );
        $test->throws(
            'une catégorie qui contient des torrents ne se supprime pas',
            ForbiddenException::class,
            static fn () => $catalog->deleteCategory($films, $adminId),
        );

        // --- Attributs ------------------------------------------------------

        $catalogAttributes->createGroup($categoryId, ['name' => 'Qualité d\'image'], $adminId);
        $groupId = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_attribute_groups`
             WHERE `category_id` = :c AND `slug` = :s',
            ['c' => $categoryId, 's' => 'qualite-d-image'],
        );
        $test->assert(
            'un groupe se crée dans la catégorie',
            $groupId > 0,
        );

        $test->throws(
            'un slug de groupe dupliqué est refusé',
            ForbiddenException::class,
            static fn () => $catalogAttributes->createGroup($categoryId, ['name' => 'Doublon', 'slug' => 'qualite-d-image'], $adminId),
        );

        $catalogAttributes->createValue($groupId, ['name' => '4K', 'position' => '10'], $adminId);
        $valueId = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_attribute_values`
             WHERE `group_id` = :g AND `slug` = :s',
            ['g' => $groupId, 's' => '4k'],
        );
        $test->assert(
            'une valeur se crée dans le groupe',
            $valueId > 0,
        );

        // --- Badges ---------------------------------------------------------

        $catalogBadges->createBadge([
            'name' => 'Testeur du catalogue',
            'slug' => 'testeur-catalogue',
            'description' => 'Badge créé par les tests.',
            'color' => '#123456',
            'rule' => 'reputation',
            'threshold' => '500',
            'reward_points' => '25',
            'position' => '1',
        ], $adminId);
        $badgeId = (int) $connection->scalar(
            'SELECT `id` FROM `badges` WHERE `slug` = :s',
            ['s' => 'testeur-catalogue'],
        );
        $test->assert(
            'un badge automatique se crée',
            $badgeId > 0,
        );

        $test->throws(
            'une couleur invalide est refusée',
            ForbiddenException::class,
            static fn () => $catalogBadges->createBadge(['name' => 'X', 'color' => 'rouge'], $adminId),
        );
        $test->throws(
            'un critère inconnu est refusé',
            ForbiddenException::class,
            static fn () => $catalogBadges->createBadge(['name' => 'X', 'rule' => 'magie_noire', 'threshold' => '1'], $adminId),
        );

        // Un badge remis à la main (aucun critère) est autorisé.
        $catalogBadges->createBadge(['name' => 'Remis à la main'], $adminId);
        $newBadgeId = (int) $connection->scalar(
            'SELECT `id` FROM `badges` WHERE `slug` = :s',
            ['s' => 'remis-a-la-main'],
        );
        $test->assert(
            'un badge manuel se crée sans critère',
            $newBadgeId > 0,
        );
        $catalogBadges->deleteBadge($newBadgeId, $adminId);
        $test->assert(
            'un badge non attribué se supprime',
            $badges->find($newBadgeId) === null,
        );
        $newBadgeId = 0;

        // --- Comptes jamais actifs ------------------------------------------

        $inactifs = array_map(
            static fn (array $row): int => (int) $row['id'],
            $users->neverActivePaged(100000, 0),
        );
        $test->assert(
            'un compte sans partage apparaît dans les jamais actifs',
            in_array($memberId, $inactifs, true),
        );
        $test->assert(
            'un compte ayant partagé n\'y apparaît pas',
            !in_array($activeId, $inactifs, true),
        );
    } finally {
        $cleanup();
    }
};
