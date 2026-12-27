<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Cache\FileCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Routing\Router;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Session\Session;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Middleware\BlockIndexingBots;
use AtlasTorrent\Middleware\CheckMaintenanceMode;
use AtlasTorrent\Middleware\RejectPreviewUser;
use AtlasTorrent\Middleware\RequireAuthentication;
use AtlasTorrent\Middleware\SecurityHeaders;
use AtlasTorrent\Middleware\ShareAuthState;
use AtlasTorrent\Middleware\ShareNotifications;
use AtlasTorrent\Middleware\StartSession;
use AtlasTorrent\Middleware\VerifyCsrfToken;

/**
 * Assemblage de l'application.
 *
 * Ce fichier est le seul endroit où les implémentations concrètes sont câblées
 * aux contrats. Toute classe qui a besoin d'une dépendance la reçoit par
 * injection — jamais en la construisant elle-même (ARCHITECTURE.md).
 */
return (static function (string $basePath): Application {
    require $basePath . '/vendor/autoload.php';

    Env::load($basePath . '/.env');

    $config = new Config($basePath . '/config');
    $config->load();

    date_default_timezone_set((string) $config->get('app.timezone', 'UTC'));

    // En production, aucune erreur ne doit s'afficher : elle partirait dans la
    // réponse HTTP et révélerait des chemins serveur (SECURITY.md). En debug,
    // les erreurs PHP vont au flux d'erreurs du serveur (terminal de `php -S`),
    // jamais dans le navigateur : la page d'erreur applicative les présente,
    // sans chemins absolus (préfixe remplacé par `{APP}`).
    $debug = (bool) $config->get('app.debug', false);
    ini_set('display_errors', $debug ? 'stderr' : '0');
    ini_set('log_errors', '1');
    error_reporting($debug ? E_ALL : E_ALL & ~E_DEPRECATED);

    $container = new Container();
    $container->instance(Container::class, $container);
    $container->instance(Config::class, $config);

    $container->singleton(Logger::class, static fn (): Logger => new Logger(
        $basePath . '/storage/logs',
        (string) $config->get('log.level', 'error'),
        (int) $config->get('log.retention_days', 14),
    ));

    $container->singleton(CacheInterface::class, static fn (): CacheInterface => new FileCache(
        $basePath . '/storage/cache',
        (string) $config->get('cache.prefix', 'atlas'),
    ));

    $container->singleton(Connection::class, static fn (Container $c): Connection => new Connection(
        (array) $config->get('database.connections.web', []),
        $c->make(Logger::class),
    ));

    $container->singleton(SessionStore::class, static fn (): SessionStore => new Session([
        'name' => (string) $config->get('session.name', 'atlas_session'),
        'lifetime' => (int) $config->get('session.lifetime', 7200),
        'secure' => (bool) $config->get('session.secure', true),
        'samesite' => (string) $config->get('session.samesite', 'Strict'),
        'path' => (string) $config->get('session.path', '/'),
        'domain' => (string) $config->get('session.domain', ''),
        'save_path' => $basePath . '/storage/sessions',
    ]));

    // Accès au stockage des sessions pour ce qui ne passe pas par $_SESSION :
    // couper celles d'un autre compte, balayer celles qui ont expiré.
    $container->singleton(
        \AtlasTorrent\Core\Session\SessionFiles::class,
        static fn (): \AtlasTorrent\Core\Session\SessionFiles
            => new \AtlasTorrent\Core\Session\SessionFiles($basePath . '/storage/sessions'),
    );

    // Les .torrent déposés : leur dictionnaire `info` est conservé tel quel,
    // c'est lui qui porte les empreintes de pièces.
    $container->singleton(
        \AtlasTorrent\Services\Torrent\TorrentMetainfoStore::class,
        static fn (): \AtlasTorrent\Services\Torrent\TorrentMetainfoStore
            => new \AtlasTorrent\Services\Torrent\TorrentMetainfoStore($basePath . '/storage/torrents'),
    );

    // Console du propriétaire : sa propre connexion MySQL (compte de migration
    // par défaut) et un exécuteur de commandes borné en durée.
    $container->singleton(
        \AtlasTorrent\Services\Staff\Console\ShellRunner::class,
        static fn (): \AtlasTorrent\Services\Staff\Console\ShellRunner => new \AtlasTorrent\Services\Staff\Console\ShellRunner(
            $basePath,
            (int) $config->get('console.timeout', 20),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Services\Staff\Console\SqlConsole::class,
        static fn (Container $c): \AtlasTorrent\Services\Staff\Console\SqlConsole => new \AtlasTorrent\Services\Staff\Console\SqlConsole(
            new Connection((array) $config->get('console.database', []), $c->make(Logger::class)),
            (int) $config->get('console.timeout', 20),
        ),
    );

    $container->singleton(Hash::class, static fn (Container $c): Hash => new Hash(
        [
            'memory_cost' => (int) $config->get('security.hash.memory_cost', 65536),
            'time_cost' => (int) $config->get('security.hash.time_cost', 4),
            'threads' => (int) $config->get('security.hash.threads', 2),
        ],
        $c->make(CacheInterface::class),
    ));

    // Partagé pour la durée de la requête : le middleware d'API y dépose le
    // compte authentifié, le contrôleur l'y lit. Deux instances distinctes et
    // le contrôleur ne verrait jamais le résultat de l'authentification.
    $container->singleton(
        \AtlasTorrent\Services\Api\ApiContext::class,
        static fn (): \AtlasTorrent\Services\Api\ApiContext => new \AtlasTorrent\Services\Api\ApiContext(),
    );

    $container->singleton(Csrf::class, static fn (Container $c): Csrf => new Csrf($c->make(SessionStore::class)));

    $container->singleton(
        RateLimiter::class,
        static fn (Container $c): RateLimiter => new RateLimiter($c->make(CacheInterface::class)),
    );

    $container->singleton(View::class, static fn (): View => new View($basePath . '/views'));

    // Images du forum : le répertoire et les limites sont décidés ici, une fois.
    $container->singleton(
        \AtlasTorrent\Core\Media\ImageOptimizer::class,
        static fn (Container $c): \AtlasTorrent\Core\Media\ImageOptimizer => new \AtlasTorrent\Core\Media\ImageOptimizer(
            $basePath . '/storage/uploads/forum',
            (array) $config->get('site.uploads.forum', []),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Services\Forum\ForumAttachmentService::class,
        static fn (Container $c): \AtlasTorrent\Services\Forum\ForumAttachmentService => new \AtlasTorrent\Services\Forum\ForumAttachmentService(
            $c->make(\AtlasTorrent\Repositories\ForumAttachmentRepository::class),
            $c->make(\AtlasTorrent\Core\Media\ImageOptimizer::class),
            $config,
            $basePath . '/storage/uploads/forum',
        ),
    );

    // Pièces jointes des messages privés : même pipeline que le forum, mais
    // vers un répertoire et des limites dédiés (un ImageOptimizer par fil de
    // compression, indépendant du forum).
    $container->singleton(
        \AtlasTorrent\Services\Messages\MessageAttachmentService::class,
        static fn (Container $c): \AtlasTorrent\Services\Messages\MessageAttachmentService => new \AtlasTorrent\Services\Messages\MessageAttachmentService(
            $c->make(\AtlasTorrent\Repositories\MessageAttachmentRepository::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/messages',
                (array) $config->get('site.uploads.messages', []),
            ),
            $config,
            $basePath . '/storage/uploads/messages',
            $c->make(\AtlasTorrent\Services\TrackerClient::class),
        ),
    );

    // Pièces jointes du chat staff : même pipeline WebP, dossier dédié
    // à l'administration (jamais mélangé avec les autres uploads).
    $container->singleton(
        \AtlasTorrent\Services\Staff\StaffChatAttachmentService::class,
        static fn (Container $c): \AtlasTorrent\Services\Staff\StaffChatAttachmentService => new \AtlasTorrent\Services\Staff\StaffChatAttachmentService(
            $c->make(\AtlasTorrent\Repositories\StaffMessageRepository::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/staff-chat',
                (array) $config->get('site.uploads.staff-chat', []),
            ),
            $config,
            $basePath . '/storage/uploads/staff-chat',
        ),
    );

    // Images du chat global des membres : même pipeline WebP, dossier dédié.
    $container->singleton(
        \AtlasTorrent\Services\Community\ChatAttachmentService::class,
        static fn (Container $c): \AtlasTorrent\Services\Community\ChatAttachmentService => new \AtlasTorrent\Services\Community\ChatAttachmentService(
            $c->make(\AtlasTorrent\Repositories\ChatAttachmentRepository::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/chat',
                (array) $config->get('site.uploads.chat', []),
            ),
            $config,
            $basePath . '/storage/uploads/chat',
        ),
    );

    // Sauvegarde : son chemin est un scalaire. Liée ici aussi pour que l'écran
    // d'état du staff puisse la lister comme les autres tâches.
    $container->singleton(
        \AtlasTorrent\Tasks\BackupTask::class,
        static fn (): \AtlasTorrent\Tasks\BackupTask => new \AtlasTorrent\Tasks\BackupTask($basePath),
    );

    // Captures d'écran des torrents : diffusion de fichiers pré-générés
    // (seed de démo) dans leur répertoire dédié.
    $container->singleton(
        \AtlasTorrent\Services\Torrent\TorrentScreenshotService::class,
        static fn (Container $c): \AtlasTorrent\Services\Torrent\TorrentScreenshotService => new \AtlasTorrent\Services\Torrent\TorrentScreenshotService(
            $c->make(\AtlasTorrent\Repositories\TorrentScreenshotRepository::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/torrents',
                (array) $config->get('site.uploads.screens', []),
            ),
            $config,
            $basePath . '/storage/uploads/torrents',
        ),
    );

    // Reprise des fiches « à compléter » de l'ancien site : deux bases à part
    // (jamais atlas_web), les fichiers gardés de l'ancien site, et les images
    // rangées comme celles des torrents.
    $container->singleton(
        \AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository::class,
        static fn (Container $c): \AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository => new \AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository(
            new Connection((array) $config->get('database.connections.legacy', []), $c->make(Logger::class)),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Repositories\Migration\MigrationRegistryRepository::class,
        static fn (Container $c): \AtlasTorrent\Repositories\Migration\MigrationRegistryRepository => new \AtlasTorrent\Repositories\Migration\MigrationRegistryRepository(
            new Connection((array) $config->get('database.connections.migration_registry', []), $c->make(Logger::class)),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Services\Migration\LegacyTorrentFiles::class,
        static fn (Container $c): \AtlasTorrent\Services\Migration\LegacyTorrentFiles => new \AtlasTorrent\Services\Migration\LegacyTorrentFiles(
            $c->make(\AtlasTorrent\Repositories\TorrentScreenshotRepository::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/torrents',
                (array) $config->get('site.uploads.screens', []),
            ),
            (string) $config->get('migration.torrents_path', ''),
            (string) $config->get('migration.images_path', ''),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Services\Migration\DeferredMigrationService::class,
        static fn (Container $c): \AtlasTorrent\Services\Migration\DeferredMigrationService => new \AtlasTorrent\Services\Migration\DeferredMigrationService(
            $c->make(\AtlasTorrent\Repositories\Migration\MigrationRegistryRepository::class),
            $c->make(\AtlasTorrent\Services\Migration\LegacyTorrentImporter::class),
            $c->make(\AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository::class),
            $c->make(\AtlasTorrent\Repositories\TorrentFavoriteRepository::class),
            $c->make(\AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository::class),
            (int) $config->get('migration.batch_size', 3),
        ),
    );

    // Fermeture de compte : elle touche des fichiers, d'où les chemins.
    $container->singleton(
        \AtlasTorrent\Services\AccountDeletionService::class,
        static fn (Container $c): \AtlasTorrent\Services\AccountDeletionService => new \AtlasTorrent\Services\AccountDeletionService(
            $c->make(Connection::class),
            $c->make(\AtlasTorrent\Repositories\UserRepository::class),
            $c->make(\AtlasTorrent\Repositories\UserCredentialRepository::class),
            $c->make(\AtlasTorrent\Repositories\UserDeletionRepository::class),
            $c->make(\AtlasTorrent\Services\ReputationService::class),
            $c->make(\AtlasTorrent\Services\Forum\ForumCounters::class),
            $c->make(Hash::class),
            $basePath . '/storage/uploads/avatar',
            $basePath . '/storage/uploads/banner',
            $basePath . '/storage/uploads/forum',
            $basePath . '/storage/uploads/messages',
            $c->make(\AtlasTorrent\Services\TrackerClient::class),
            $c->make(\AtlasTorrent\Repositories\RoleRepository::class),
        ),
    );

    $container->singleton(
        \AtlasTorrent\Services\AccountService::class,
        static fn (Container $c): \AtlasTorrent\Services\AccountService => new \AtlasTorrent\Services\AccountService(
            $c->make(Connection::class),
            $c->make(\AtlasTorrent\Repositories\UserRepository::class),
            $c->make(\AtlasTorrent\Repositories\UserCredentialRepository::class),
            $c->make(\AtlasTorrent\Core\Security\Hash::class),
            $c->make(\AtlasTorrent\Services\RecoveryCodeService::class),
            $c->make(\AtlasTorrent\Services\PasskeyGenerator::class),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/avatar',
                (array) $config->get('site.uploads.avatar', []),
            ),
            new \AtlasTorrent\Core\Media\ImageOptimizer(
                $basePath . '/storage/uploads/banner',
                (array) $config->get('site.uploads.banner', []),
            ),
            $basePath . '/storage/uploads/avatar',
            $basePath . '/storage/uploads/banner',
            $c->make(\AtlasTorrent\Services\TrackerSyncService::class),
            $c->make(\AtlasTorrent\Repositories\MobileSessionRepository::class),
        ),
    );

    // Réputation et récompenses se déclenchent mutuellement : la liaison est
    // faite après construction pour éviter une dépendance circulaire.
    $container->singleton(
        \AtlasTorrent\Services\ReputationService::class,
        static function (Container $c) use ($config): \AtlasTorrent\Services\ReputationService {
            $reputation = new \AtlasTorrent\Services\ReputationService(
                $c->make(\AtlasTorrent\Repositories\ReputationRepository::class),
                $c->make(\AtlasTorrent\Repositories\UserRepository::class),
                $config,
            );

            $reputation->withRewards($c->make(\AtlasTorrent\Services\RewardService::class));

            return $reputation;
        },
    );

    // Client de l'API interne du tracker : passerelle serveur-à-serveur unique,
    // authentifiée par clé partagée (TRACKER_ENGINE.md). Le timeout vient de la
    // config pour qu'un tracker lent ne bloque jamais l'action web d'origine.
    $container->singleton(
        \AtlasTorrent\Core\Http\HttpClientInterface::class,
        static fn (): \AtlasTorrent\Core\Http\HttpClient => new \AtlasTorrent\Core\Http\HttpClient(
            (float) $config->get('tracker.api.timeout', 3),
        ),
    );
    $container->singleton(
        \AtlasTorrent\Services\TrackerClient::class,
        static fn (Container $c): \AtlasTorrent\Services\TrackerClient => new \AtlasTorrent\Services\TrackerClient(
            $config,
            $c->make(\AtlasTorrent\Core\Http\HttpClientInterface::class),
            $c->make(Logger::class),
        ),
    );
    $container->singleton(
        \AtlasTorrent\Services\TrackerSyncService::class,
        static fn (Container $c): \AtlasTorrent\Services\TrackerSyncService => new \AtlasTorrent\Services\TrackerSyncService(
            $c->make(\AtlasTorrent\Services\TrackerClient::class),
            $c->make(\AtlasTorrent\Repositories\UserRepository::class),
            $c->make(\AtlasTorrent\Repositories\UserCredentialRepository::class),
            $c->make(\AtlasTorrent\Repositories\TorrentPublishRepository::class),
            $c->make(\AtlasTorrent\Repositories\TrackerSyncStateRepository::class),
            $c->make(Logger::class),
        ),
    );


    // Messagerie privée : MessageService, MessageInboxService,
    // ConversationAccess et ConversationMembershipService s'autowirent
    // intégralement. Seul le service de pièces jointes, qui a besoin de chemins
    // de stockage, est câblé à la main ci-dessus.

    $router = new Router();
    $container->instance(Router::class, $router);

    $application = new Application(
        $container,
        $router,
        $config,
        $container->make(Logger::class),
        $basePath,
    );

    $container->instance(Application::class, $application);

    // Middlewares traversés par toutes les requêtes, dans cet ordre.
    $application->setGlobalMiddleware([
        // Premier verrou : un robot d'indexation ou un aspirateur IA ne doit
        // même pas ouvrir de session ni déclencher le moindre travail.
        BlockIndexingBots::class,
        StartSession::class,
        SecurityHeaders::class,
        VerifyCsrfToken::class,
        // Après la vérification CSRF : inutile de charger l'utilisateur pour
        // une requête qui va être rejetée.
        ShareAuthState::class,
        // Les notifications de la cloche sont lues à chaque page : partagées
        // ici, aucun contrôleur n'a à les charger pour la rendre.
        ShareNotifications::class,
        // Verrou global : le site est privé, rien n'est visible sans compte.
        // Placé en dernier pour que la session soit ouverte et l'état
        // d'authentification déjà résolu.
        RequireAuthentication::class,
        RejectPreviewUser::class,
        // Mode maintenance : après l'authentification pour que les admins
        // puissent entrer et lever le mode.
        CheckMaintenanceMode::class,
    ]);

    require $basePath . '/routes/web.php';
    require $basePath . '/routes/api.php';

    return $application;
})(dirname(__DIR__));
