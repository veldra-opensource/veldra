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
use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Repositories\GameRepository;
use AtlasTorrent\Repositories\ModuleBanRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserNoteRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Repositories\WarningRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\BonusService;
use AtlasTorrent\Services\Games\GameCatalog;
use AtlasTorrent\Services\Games\GameService;
use AtlasTorrent\Services\Messages\MessageService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Staff\AdminUserService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Repositories\ModerationLogRepository;

/**
 * Interdictions par module (forum, jeux, messagerie).
 *
 * Une interdiction coupe une seule activité sans restreindre le compte : les
 * trois services consommateurs doivent la respecter, la partie de jeu lancée
 * avant la sanction ne doit pas être encaissable, et la levée doit rendre
 * l'accès immédiatement.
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
        $test->suite('Interdictions par module (ignoré — base injoignable)');

        return;
    }

    $test->suite('Interdictions par module');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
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
            new SettingRepository($connection),
        ),
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new SettingRepository($connection),
    );

    $permissionService = new PermissionService($permissions, $roles, $cache, $config);
    $preferences = new PreferenceService(new UserPreferenceRepository($connection));
    $notifications = new NotificationRepository($connection);
    $notifier = new NotificationService($notifications, $preferences);

    $bans = new ModuleBanRepository($connection);
    $log = new ModerationLogService(new ModerationLogRepository($connection), $config);

    $staffName = 'modstaff_' . bin2hex(random_bytes(3));
    $cibleName = 'cible_' . bin2hex(random_bytes(3));
    $password = 'une-phrase-de-passe-solide';

    $auth->register($staffName, $password);
    $auth->register($cibleName, $password);

    $staff = $users->findByUsername($staffName);
    $cible = $users->findByUsername($cibleName);
    $staffId = (int) $staff?->id;
    $cibleId = (int) $cible?->id;

    $adminRoleId = (int) $roles->idByName('administrator');
    $memberRoleId = (int) $roles->idByName('member');
    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
        ['role' => $adminRoleId, 'id' => $staffId],
    );
    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
        ['role' => $memberRoleId, 'id' => $cibleId],
    );
    $connection->execute(
        'UPDATE `users` SET `bonus_points` = 1000.0 WHERE `id` = :id',
        ['id' => $cibleId],
    );

    $admin = new AdminUserService(
        $users,
        $roles,
        new WarningRepository($connection),
        new UserNoteRepository($connection),
        $log,
        $permissionService,
        $config,
        new \AtlasTorrent\Services\TrackerSyncService(
            new \AtlasTorrent\Services\TrackerClient($config, new FakeHttpClient(), $logger),
            $users,
            $credentials,
            new \AtlasTorrent\Repositories\TorrentPublishRepository($connection),
            new \AtlasTorrent\Repositories\TrackerSyncStateRepository($connection),
            $logger,
        ),
        $notifier,
        $bans,
        new \AtlasTorrent\Repositories\HitAndRunRepository($connection),
        new \AtlasTorrent\Services\Staff\TrustScoreService(
            $users,
            new \AtlasTorrent\Repositories\WarningRepository($connection),
            new \AtlasTorrent\Repositories\HitAndRunRepository($connection),
            new \AtlasTorrent\Repositories\AchievementRepository($connection),
            $bans,
            new \AtlasTorrent\Repositories\TrustRepository($connection),
            $config,
        ),
        new \AtlasTorrent\Repositories\UserRestrictionRepository($connection),
    );

    $cleanup = static function () use ($connection, $staffId, $cibleId): void {
        $connection->execute('DELETE FROM `module_bans` WHERE `user_id` IN (:a, :b)', ['a' => $staffId, 'b' => $cibleId]);
        $connection->execute('DELETE FROM `mines_games` WHERE `user_id` = :id', ['id' => $cibleId]);
        $connection->execute('DELETE FROM `forum_topics` WHERE `author_id` = :id', ['id' => $cibleId]);
        $connection->execute('DELETE FROM `conversation_members` WHERE `user_id` = :id', ['id' => $cibleId]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $staffId, 'b' => $cibleId]);
    };

    // --- Service forum : publications ----------------------------------------
    $categories = new \AtlasTorrent\Repositories\ForumCategoryRepository($connection);
    $forumsRepo = new \AtlasTorrent\Repositories\ForumForumRepository($connection);
    $topics = new \AtlasTorrent\Repositories\ForumTopicRepository($connection);
    $posts = new \AtlasTorrent\Repositories\ForumPostRepository($connection);
    $subscriptions = new \AtlasTorrent\Repositories\ForumSubscriptionRepository($connection);
    $reactions = new \AtlasTorrent\Repositories\ForumPostReactionRepository($connection);
    $reads = new \AtlasTorrent\Repositories\ForumTopicReadRepository($connection);
    $renderer = new \AtlasTorrent\Services\Forum\ForumRenderer($users);
    $counters = new \AtlasTorrent\Services\Forum\ForumCounters($forumsRepo, $topics);

    $browser = new \AtlasTorrent\Services\Forum\ForumBrowser(
        $config, $categories, $forumsRepo, $topics, $posts, $subscriptions, $reactions,
        $reads, $permissionService, $renderer,
    );

    $attachmentsDir = sys_get_temp_dir() . '/atlas-moduleban-attachments';
    @mkdir($attachmentsDir, 0700, true);
    $attachments = new \AtlasTorrent\Services\Forum\ForumAttachmentService(
        new \AtlasTorrent\Repositories\ForumAttachmentRepository($connection),
        new \AtlasTorrent\Core\Media\ImageOptimizer($attachmentsDir, (array) $config->get('site.uploads.forum', [])),
        $config,
        $attachmentsDir,
    );

    $reputationEvents = new \AtlasTorrent\Repositories\ReputationRepository($connection);
    $reputation = new \AtlasTorrent\Services\ReputationService($reputationEvents, $users, $config);
    $recompenses = new \AtlasTorrent\Services\RewardService(
        new \AtlasTorrent\Services\BadgeService(
            new \AtlasTorrent\Repositories\BadgeRepository($connection),
            $users,
            $posts,
            $notifier,
        ),
        new \AtlasTorrent\Services\PromotionService(
            $users,
            $roles,
            new SettingRepository($connection),
            $notifier,
            $permissionService,
        ),
    );
    $reputation->withRewards($recompenses);

    $forum = new \AtlasTorrent\Services\Forum\ForumPostService(
        $connection,
        $topics,
        $posts,
        $reads,
        $notifications,
        $attachments,
        $renderer,
        new \AtlasTorrent\Services\Forum\ForumNotifier($notifier, $subscriptions, $users, $renderer, $browser),
        $counters,
        $reputation,
        new \AtlasTorrent\Services\ReportService(
            new \AtlasTorrent\Repositories\ReportRepository($connection),
            $log,
            $config,
            $notifier,
            $permissions,
        ),
        $recompenses,
        $bans,
        $log,
    );

    try {
        // --- Repository : poser, détecter, réécrire, lever ---------------------
        $test->assert('aucune interdiction au départ', !$bans->banned($cibleId, ModuleBanRepository::MODULE_FORUM));

        $bans->set($cibleId, ModuleBanRepository::MODULE_FORUM, null, $staffId);
        $test->assert('banned() détecte une interdiction', $bans->banned($cibleId, ModuleBanRepository::MODULE_FORUM));

        $bans->set($cibleId, ModuleBanRepository::MODULE_FORUM, 'réécrit', $staffId);
        $forUser = $bans->forUser($cibleId);
        $test->same('une seule ligne par (membre, module)', 1, count($forUser));
        $test->same('le motif est réécrit au lieu de s\'empiler', 'réécrit', (string) ($forUser[0]['reason'] ?? ''));
        $test->same('l\'auteur est exposé pour le dossier', $staffName, (string) ($forUser[0]['staff_name'] ?? ''));

        $bans->remove($cibleId, ModuleBanRepository::MODULE_FORUM);
        $test->assert('remove() lève l\'interdiction', !$bans->banned($cibleId, ModuleBanRepository::MODULE_FORUM));

        // --- Service admin : poser et lever avec la hiérarchie ----------------
        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, 'spam', $staffId);
        $test->assert('setModuleBan écrit l\'interdiction', $bans->banned($cibleId, ModuleBanRepository::MODULE_FORUM));
        $test->assert('l\'interdiction figure dans le dossier', count($admin->dossier($cibleId)['module_bans']) === 1);

        $test->throws(
            'un rang égal ne peut pas interdire',
            ForbiddenException::class,
            fn () => $admin->setModuleBan($staffId, ModuleBanRepository::MODULE_GAMES, null, $cibleId),
        );

        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, $staffId);
        $test->assert('removeModuleBan lève l\'interdiction', !$bans->banned($cibleId, ModuleBanRepository::MODULE_FORUM));

        // --- Forum : création de sujet et réponse coupées, levée rétablit ------
        $forumId = (int) $connection->scalar('SELECT `id` FROM `forum_forums` WHERE `slug` = \'aide\' LIMIT 1');

        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, 'spam', $staffId);
        $test->throws(
            'création de sujet refusée',
            ForbiddenException::class,
            fn () => $forum->createTopic($cibleId, $forumId, 'Sujet interdit', 'Contenu.'),
        );

        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, $staffId);
        $topicId = $forum->createTopic($cibleId, $forumId, 'Sujet du test des bans', 'Contenu.');
        $test->assert('sujet créé après levée', $topicId > 0);

        $topic = $browser->topicById($topicId);
        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, 'spam', $staffId);
        $test->throws(
            'réponse refusée',
            ForbiddenException::class,
            fn () => $forum->reply($cibleId, $cible->username, $topic, 'Réponse.'),
        );
        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_FORUM, $staffId);

        // --- Jeux : lancement coupé, partie en cours non encaissable ----------
        $settings = new SettingRepository($connection);
        $jeuxSauves = [];
        foreach (['games.enabled' => '1', 'games.mines_cost' => '30'] as $clef => $valeur) {
            $avant = $settings->value($clef);
            $jeuxSauves[$clef] = $avant;
            $settings->set($clef, $valeur);
        }

        $ledger = new BonusRepository($connection);
        $bonus = new BonusService($ledger, $users, $settings, $connection, $log, $notifier);
        $catalog = new GameCatalog($settings);
        $games = new GameService($connection, $catalog, $bonus, $ledger, $users, $settings, $bans, new GameRepository($connection));

        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_GAMES, null, $staffId);
        $refus = $games->play($cibleId, GameCatalog::MINES, '1');
        $test->assert('lancement de partie refusé', !$refus['ok']);

        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_GAMES, $staffId);
        $partie = $games->play($cibleId, GameCatalog::MINES, '1');
        $test->assert('partie lancée sans interdiction', $partie['ok']);
        $gameId = (int) ($partie['data']['game_id'] ?? 0);
        $test->assert('la partie existe', $gameId > 0);

        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_GAMES, null, $staffId);
        $reveal = $games->revealMines($cibleId, $gameId, 1);
        $test->assert('révélation refusée en cours de partie', !$reveal['ok']);
        $cashout = $games->cashoutMines($cibleId, $gameId);
        $test->assert('encaissement refusé en cours de partie', !$cashout['ok']);
        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_GAMES, $staffId);

        foreach ($jeuxSauves as $clef => $valeur) {
            $settings->set($clef, $valeur === null ? '' : $valeur);
        }

        // --- Messagerie : envoi coupé, réception intacte ----------------------
        $conversations = new \AtlasTorrent\Repositories\MessageConversationRepository($connection);
        $members = new \AtlasTorrent\Repositories\MessageMemberRepository($connection);
        $messageRepo = new \AtlasTorrent\Repositories\MessageRepository($connection);
        $attachmentsDir = sys_get_temp_dir() . '/atlas-moduleban-test';
        @mkdir($attachmentsDir, 0700, true);
        $attachments = new \AtlasTorrent\Services\Messages\MessageAttachmentService(
            new \AtlasTorrent\Repositories\MessageAttachmentRepository($connection),
            new \AtlasTorrent\Core\Media\ImageOptimizer($attachmentsDir, (array) $config->get('site.uploads.messages', [])),
            $config,
            $attachmentsDir,
        );
        $access = new \AtlasTorrent\Services\Messages\ConversationAccess($conversations, $members);
        $blocks = new \AtlasTorrent\Services\BlockService(
            new \AtlasTorrent\Repositories\UserBlockRepository($connection),
            $users,
            $preferences,
        );
        $messages = new MessageService(
            $connection,
            $access,
            $conversations,
            $members,
            $messageRepo,
            $attachments,
            $users,
            $notifier,
            $blocks,
            $bans,
        );

        $conversationId = $messages->start($cibleId, [$staffId], 'Sujet avant interdiction', 'Contenu.');
        $test->assert('conversation créée sans interdiction', $conversationId > 0);

        $admin->setModuleBan($cibleId, ModuleBanRepository::MODULE_MESSAGES, null, $staffId);
        $test->throws(
            'nouveau fil refusé',
            ForbiddenException::class,
            fn () => $messages->start($cibleId, [$staffId], 'Sujet interdit', 'Contenu.'),
        );
        $test->throws(
            'réponse refusée',
            ForbiddenException::class,
            fn () => $messages->reply($conversationId, $cibleId, 'Réponse.'),
        );
        $admin->removeModuleBan($cibleId, ModuleBanRepository::MODULE_MESSAGES, $staffId);
        $test->assert('réponse possible après levée', $messages->reply($conversationId, $cibleId, 'Réponse après levée.') > 0);
        // Le formulaire du dossier membre propose chaque module : le contrôleur
        // ne doit pas en refuser un (régression « Envoi de torrents » → 405).
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/AdminUsersController.php');
        $test->assert('contrôleur : liste des modules non codée en dur', !str_contains($source, 'in:forum,games'));
        $test->assert('contrôleur : liste officielle des modules', substr_count($source, 'ModuleBanRepository::MODULES') >= 2);
    } finally {
        $cleanup();
    }
};
