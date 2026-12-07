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
use AtlasTorrent\Repositories\ApiTokenRepository;
use AtlasTorrent\Repositories\RecoveryCodeRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserDeletionRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Repositories\ForumForumRepository;
use AtlasTorrent\Repositories\ForumTopicRepository;
use AtlasTorrent\Repositories\ReputationRepository;
use AtlasTorrent\Services\AccountDeletionService;
use AtlasTorrent\Services\Forum\ForumCounters;
use AtlasTorrent\Services\ReputationService;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Core\Http\HttpClientInterface;

/**
 * Fermeture d'un compte.
 *
 * Vérifie les deux propriétés qui comptent : l'identité disparaît réellement,
 * et ce qui appartient à la communauté survit.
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
        $test->suite('Fermeture de compte (ignoré — base injoignable)');

        return;
    }

    $test->suite('Fermeture de compte');

    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], new ArrayCache());
    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
    $session = new InMemorySession();

    $recoveryCodes = new RecoveryCodeService(
        $connection,
        $hash,
        new RecoveryCodeRepository($connection),
        new SettingRepository($connection),
    );

    $auth = new AuthService(
        $users,
        $credentials,
        $roles,
        $recoveryCodes,
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new SettingRepository($connection),
    );

    $mediaDir = sys_get_temp_dir() . '/atlas-deletion-test';
    @mkdir($mediaDir, 0700, true);

    $http = new class implements HttpClientInterface {
        public bool $available = true;
        public array $deleted = [];
        public function get(string $url, array $headers = []): array { return ['ok' => false, 'status' => 0, 'body' => '']; }
        public function getMany(array $urls, array $headers = []): array { return []; }
        public function post(string $url, array $payload, array $headers = []): array { return $this->get($url); }
        public function delete(string $url, array $headers = []): array
        {
            $this->deleted[] = $url;
            return ['ok' => $this->available, 'status' => $this->available ? 200 : 503, 'body' => '{}'];
        }
    };
    $config->set('tracker.api.url', 'https://tracker.invalid');
    $config->set('tracker.api.key', 'deletion-test-key');
    $deletion = new AccountDeletionService(
        $connection,
        $users,
        $credentials,
        new UserDeletionRepository($connection),
        new ReputationService(new ReputationRepository($connection), $users, $config),
        new ForumCounters(new ForumForumRepository($connection), new ForumTopicRepository($connection)),
        $hash,
        $mediaDir,
        $mediaDir,
        $mediaDir,
        $mediaDir,
        new TrackerClient($config, $http, $logger),
        $roles,
    );

    $preferences = new PreferenceService(new UserPreferenceRepository($connection));
    $tokens = new ApiTokenService(new ApiTokenRepository($connection));

    $name = 'del_' . bin2hex(random_bytes(4));
    $password = 'une-phrase-de-passe-solide';

    $auth->register($name, $password);
    $userId = (int) $users->findByUsername($name)?->id;

    $test->assert('pseudo du compte système réservé', UserRepository::isReserved('compte-supprime'));
    // Simule un membre inscrit sous ce nom avant sa réservation. Toutes les
    // écritures de ce scénario sont annulées, y compris le renommage du ghost.
    $connection->beginTransaction();
    try {
        $connection->execute("UPDATE users SET username_canonical = :name WHERE username_canonical = 'compte-supprime'", ['name' => 'ghost-test-' . bin2hex(random_bytes(4))]);
        $collision = $users->create('compte-supprime', $hash->make('unused'), $hash->make('unused'), bin2hex(random_bytes(32)), $users->findById($userId)->primaryRoleId);
        $test->throws('un membre existant ne devient pas le compte anonyme', ForbiddenException::class,
            fn () => (new UserDeletionRepository($connection))->ensureGhost($hash->make('unused'), bin2hex(random_bytes(32))));
        $test->assert('le membre en collision conserve son compte', $users->findById($collision) !== null);
    } finally {
        $connection->rollBack();
    }

    // De quoi vérifier que le personnel part et que le public reste.
    $preferences->saveGroup($userId, 'notifications', ['notify_message' => '1']);
    $tokens->create($userId, 'Jeton de test');

    $forumId = (int) $connection->scalar('SELECT `id` FROM `forum_forums` LIMIT 1');
    $topicId = null;
    $torrentId = null;

    $categoryId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');

    if ($categoryId > 0) {
        $connection->execute(
            'INSERT INTO `torrents` (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`)
             VALUES (:c, :u, :t, :h, :d, :r)',
            [
                'c' => $categoryId,
                'u' => $userId,
                't' => 'Release ' . $name,
                'h' => bin2hex(random_bytes(20)),
                'd' => 'Description.',
                'r' => '<p>Description.</p>',
            ],
        );
        $torrentId = $connection->lastInsertId();
    }

    if ($forumId > 0) {
        $connection->execute(
            'INSERT INTO `forum_topics` (`forum_id`, `author_id`, `title`, `last_poster_id`)
             VALUES (:f, :u, :t, :u2)',
            ['f' => $forumId, 'u' => $userId, 't' => 'Sujet à conserver ' . $name, 'u2' => $userId],
        );
        $topicId = $connection->lastInsertId();

        $connection->execute(
            'INSERT INTO `forum_posts` (`topic_id`, `author_id`, `content`, `content_rendered`, `is_first`)
             VALUES (:t, :u, :c, :r, 1)',
            ['t' => $topicId, 'u' => $userId, 'c' => 'Message à conserver.', 'r' => '<p>Message à conserver.</p>'],
        );
    }

    try {
        // --- Le mot de passe est exigé ---------------------------------------
        $test->throws(
            'un mot de passe faux bloque la fermeture',
            ForbiddenException::class,
            fn () => $deletion->delete($userId, 'mauvais'),
        );

        $test->assert(
            'le compte est intact après un refus',
            $users->findByUsername($name) !== null,
        );

        // --- Fermeture -------------------------------------------------------------
        $http->available = false;
        $test->throws('tracker indisponible : fermeture refusée', ForbiddenException::class,
            fn () => $deletion->delete($userId, $password));
        $test->assert('échec de révocation : compte conservé', $users->findById($userId) !== null);
        $http->available = true;
        $deletion->delete($userId, $password);
        $test->same('clé révoquée avant fermeture', 'https://tracker.invalid/api/internal/users/' . $userId, end($http->deleted));

        $test->same('le pseudo n’existe plus', null, $users->findByUsername($name));
        $test->same(
            'la ligne du compte est détruite',
            0,
            (int) $connection->scalar('SELECT COUNT(*) FROM `users` WHERE `id` = :id', ['id' => $userId]),
        );

        // --- Plus aucune connexion possible ------------------------------------------
        $test->same(
            'les anciens identifiants ne connectent plus',
            null,
            $auth->attempt($name, $password),
        );

        $test->same(
            'le compte fermé est invisible aux recherches',
            0,
            $users->countSearch($name),
        );

        // --- Le personnel a disparu -----------------------------------------------------
        foreach (['api_tokens', 'user_preferences', 'user_recovery_codes', 'notifications'] as $table) {
            $test->same(
                sprintf('%s : plus aucune ligne', $table),
                0,
                (int) $connection->scalar(
                    'SELECT COUNT(*) FROM `' . $table . '` WHERE `user_id` = :id',
                    ['id' => $userId],
                ),
            );
        }

        // --- Le forum ne garde rien -------------------------------------------------------
        if ($topicId !== null) {
            $test->same(
                'le sujet du forum est supprimé',
                0,
                (int) $connection->scalar(
                    'SELECT COUNT(*) FROM `forum_topics` WHERE `id` = :id',
                    ['id' => $topicId],
                ),
            );

            $test->same(
                'ses messages du forum partent avec',
                0,
                (int) $connection->scalar(
                    'SELECT COUNT(*) FROM `forum_posts` WHERE `topic_id` = :id',
                    ['id' => $topicId],
                ),
            );
        }

        // --- Seul le torrent survit, sous le compte anonyme ---------------------------------
        if ($torrentId !== null) {
            $uploader = $connection->selectOne(
                'SELECT u.`username`, u.`deleted_at`
                 FROM `torrents` t JOIN `users` u ON u.`id` = t.`uploader_id`
                 WHERE t.`id` = :id',
                ['id' => $torrentId],
            );

            $test->assert('le torrent est conservé', $uploader !== null);
            $test->same('il est attribué au compte anonyme', 'compte-supprime', $uploader['username'] ?? null);
            $test->assert('le compte anonyme est invisible', ($uploader['deleted_at'] ?? null) !== null);
            $test->same(
                'le compte anonyme n’apparaît pas dans les recherches',
                0,
                $users->countSearch('compte-supprime'),
            );
        }
    } finally {
        if ($torrentId !== null) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $torrentId]);
        }

        if ($topicId !== null) {
            $connection->execute('DELETE FROM `forum_topics` WHERE `id` = :id', ['id' => $topicId]);

            // Compteurs dénormalisés : une suppression en SQL les laisse
            // gonflés, et l'accueil du forum ment jusqu'au prochain cron.
            (new AtlasTorrent\Services\Forum\ForumCounters(
                new AtlasTorrent\Repositories\ForumForumRepository($connection),
                new AtlasTorrent\Repositories\ForumTopicRepository($connection),
            ))->refreshAll();
        }

        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }

    $adminName = 'admin_del_' . bin2hex(random_bytes(4));
    $targetName = 'del_' . bin2hex(random_bytes(4));
    $auth->register($adminName, $password);
    $auth->register($targetName, $password);
    $adminId = $users->findByUsername($adminName)->id;
    $target = $users->findByUsername($targetName);

    try {
        $actor = $users->findById($adminId);
        $test->throws('un membre ne peut pas supprimer un autre compte', ForbiddenException::class,
            fn () => $deletion->deleteAdministratively($actor, $target->id, $targetName));

        $headRoleId = $roles->idByName('head_administrator');
        $connection->execute('UPDATE users SET primary_role_id = :role WHERE id = :id', ['role' => $headRoleId, 'id' => $adminId]);
        $actor = $users->findById($adminId);
        $test->assert('l’administrateur principal voit l’action sur un membre', $deletion->canDeleteAdministratively($actor, $target));
        $test->assert('l’action administrative est masquée sur son propre compte', !$deletion->canDeleteAdministratively($actor, $actor));
        $test->throws('le pseudo doit correspondre', ForbiddenException::class,
            fn () => $deletion->deleteAdministratively($actor, $target->id, 'autre-pseudo'));

        $roles->grantSecondary($target->id, $headRoleId, $adminId);
        $test->throws('un rôle secondaire de même rang protège le compte', ForbiddenException::class,
            fn () => $deletion->deleteAdministratively($actor, $target->id, $targetName));
        $roles->revokeSecondary($target->id, $headRoleId);
        $test->assert('le compte reste intact après les refus', $users->findById($target->id) !== null);

        $ownerRoleId = $roles->idByName('owner');
        $connection->execute('UPDATE users SET primary_role_id = :role WHERE id = :id', ['role' => $ownerRoleId, 'id' => $adminId]);
        $actor = $users->findById($adminId);
        $test->assert('le propriétaire voit l’action sur un membre', $deletion->canDeleteAdministratively($actor, $target));

        $roles->grantSecondary($target->id, $ownerRoleId, $adminId);
        $test->throws('un propriétaire ne peut pas supprimer un compte protégé par le rôle propriétaire', ForbiddenException::class,
            fn () => $deletion->deleteAdministratively($actor, $target->id, $targetName));
        $roles->revokeSecondary($target->id, $ownerRoleId);

        $deletion->deleteAdministratively($actor, $target->id, $targetName);
        $test->same('la suppression administrative révoque la clé tracker', 'https://tracker.invalid/api/internal/users/' . $target->id, end($http->deleted));
        $test->same('le compte est définitivement supprimé', null, $users->findById($target->id));
        $test->assert('le compte de l’administrateur est conservé', $users->findById($adminId) !== null);
    } finally {
        $connection->execute('DELETE FROM users WHERE id IN (:actor, :target)', ['actor' => $adminId, 'target' => $target->id]);
    }
};
