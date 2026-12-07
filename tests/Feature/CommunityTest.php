<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;

/**
 * Faux client HTTP local à ce fichier : TorrentFakeHttpClient (définie dans
 * TorrentTest.php) charge après ce fichier dans l'ordre alphabétique des
 * tests fonctionnels, donc indisponible ici.
 */
final class CommunityFakeHttpClient implements HttpClientInterface
{
    public function get(string $url, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    /**
     * Les requêtes groupées repassent par `get()` : le double n'a pas à
     * simuler le parallélisme pour que le service se comporte pareil.
     */
    public function getMany(array $urls, array $headers = []): array
    {
        $reponses = [];

        foreach ($urls as $clef => $url) {
            $reponses[$clef] = $this->get($url, $headers);
        }

        return $reponses;
    }

    public function post(string $url, array $payload, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    public function delete(string $url, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }
}
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentCommentRepository;
use AtlasTorrent\Repositories\TorrentCommentVoteRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Repositories\TorrentTagRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\BadgeService;
use AtlasTorrent\Services\Community\RankingsService;
use AtlasTorrent\Services\Community\RewardsService;
use AtlasTorrent\Services\Community\TeamService;
use AtlasTorrent\Services\Forum\ForumRenderer;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Torrent\TorrentBrowser;
use AtlasTorrent\Services\TrackerClient;

/**
 * Pages communautaires : équipes, favoris, récompenses, classements.
 *
 * Vérifie que les services répondent et que les vues rendent leur contenu
 * contre la base réelle (seed 0008). L'utilisateur de test est nettoyé à la
 * fin, y compris son adhésion d'équipe et son favori.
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
        $test->suite('Communauté (ignoré — base injoignable)');

        return;
    }

    $test->suite('Communauté');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
    $roles = new RoleRepository($connection);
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

    $tracker = new TrackerClient($config, new CommunityFakeHttpClient(), $logger);
    $torrents = new TorrentRepository($connection);
    $favorites = new TorrentFavoriteRepository($connection);
    $teams = new TeamRepository($connection);
    $preferences = new \AtlasTorrent\Services\PreferenceService(
        new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
    );

    $registreBonus = new \AtlasTorrent\Repositories\BonusRepository($connection);
    $servicePoints = new \AtlasTorrent\Services\BonusService(
        $registreBonus,
        $users,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
        $connection,
        new \AtlasTorrent\Services\Staff\ModerationLogService(
            new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
            $config,
        ),
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            $preferences,
        ),
    );

    $badges = new BadgeService(
        new \AtlasTorrent\Repositories\BadgeRepository($connection),
        $users,
        new \AtlasTorrent\Repositories\ForumPostRepository($connection),
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            $preferences,
        ),
        new \AtlasTorrent\Repositories\AchievementRepository($connection),
        $registreBonus,
        $servicePoints,
    );

    $teamService = new TeamService($config, $connection, $teams, $torrents, $favorites, $preferences);
    $bonus = new \AtlasTorrent\Services\BonusService(
        new \AtlasTorrent\Repositories\BonusRepository($connection),
        $users,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
        $connection,
        new \AtlasTorrent\Services\Staff\ModerationLogService(
            new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
            $config,
        ),
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            $preferences,
        ),
    );
    $rewards = new RewardsService($badges, $bonus, $users);
    $rankings = new RankingsService($config, new \AtlasTorrent\Repositories\UserRankingRepository($connection));

    $browser = new TorrentBrowser(
        $config, $torrents, new TorrentCategoryRepository($connection),
        new \AtlasTorrent\Repositories\TorrentAttributeRepository($connection),
        new TorrentFileRepository($connection), new TorrentTagRepository($connection),
        new TorrentScreenshotRepository($connection), new TorrentCommentRepository($connection),
        new TorrentCommentVoteRepository($connection),
        $favorites, $tracker,
        new \AtlasTorrent\Services\FreeleechService(new \AtlasTorrent\Repositories\SettingRepository($connection)),
        $preferences,
    );

    try {
        $name = 'communaute_' . bin2hex(random_bytes(3));
        $auth->register($name, 'une-phrase-de-passe-solide');
        $user = $users->findByUsername($name);
        $userId = (int) $user?->id;

        $view = new \AtlasTorrent\Core\View\View($basePath . '/views');
        $view->share('csrfToken', str_repeat('a', 32));
        $view->share('currentUser', $user);
        $view->share('can', fn (string $permission): bool => true);
        $view->share('errors', []);
        $view->share('old', []);
        $view->share('alerts', []);

        // --- Teams --------------------------------------------------------------
        $teamsList = $teamService->all();
        $test->assert('les teams du seed sont listées', $teamsList !== []);

        // Toutes doivent exposer un responsable : le fondateur y entre à la
        // création. Vérifier seulement la première dépendrait de l'ordre
        // alphabétique des noms.
        $sansResponsable = array_filter(
            $teamsList,
            static fn (array $team): bool => $team['leader_name'] === null,
        );

        $test->same('toutes les teams ont un responsable', [], array_values($sansResponsable));

        $html = $view->render('teams.index', [
            'title' => 'Teams',
            'active' => 'teams',
            'teams' => $teamsList,
        ]);
        $test->assert('la vue équipes rend une carte', str_contains($html, 'card--interactive'));

        $slug = (string) $teamsList[0]['slug'];
        $teamData = $teamService->show($slug, $userId, 1);

        $html = $view->render('teams.show', [
            'title' => (string) $teamData['team']['name'],
            'active' => 'teams',
            ...$teamData,
        ]);
        $test->assert('la fiche équipe rend ses membres', str_contains($html, 'Membres'));

        // La personnalisation est réservée au responsable : un simple membre
        // se voit refuser l'accès au formulaire.
        try {
            $teamService->edit($slug, $userId);
            $test->assert('un non-responsable ne personnalise pas une équipe', false);
        } catch (\AtlasTorrent\Core\Exceptions\ForbiddenException) {
            $test->assert('un non-responsable ne personnalise pas une équipe', true);
        }

        // Le responsable met à jour nom, description, couleur et animation.
        $leaderId = (int) $teamData['members'][0]['id'];
        $teamService->update($slug, $leaderId, 'Nom modifié', 'Présentation personnalisée', '#58a6ff', 'pulse');

        $updated = $teamService->show($slug, $userId, 1)['team'];
        $test->same('la personnalisation modifie la team', 'Nom modifié', $updated['name']);
        $test->same('la personnalisation modifie la description', 'Présentation personnalisée', $updated['description']);
        $test->same('la personnalisation modifie la couleur', '#58a6ff', $updated['color']);
        $test->same('la personnalisation modifie l\'animation', 'pulse', $updated['animation']);

        // Restaurer la team du seed pour ne pas fausser les tests suivants.
        $teamService->update(
            $slug,
            $leaderId,
            (string) $teamData['team']['name'],
            $teamData['team']['description'] !== null ? (string) $teamData['team']['description'] : null,
            $teamData['team']['color'] !== null ? (string) $teamData['team']['color'] : null,
            null,
        );

        $html = $view->render('teams.edit', [
            'title' => 'Personnaliser',
            'active' => 'teams',
            'team' => $teamData['team'],
            'animations' => \AtlasTorrent\Services\Community\TeamService::ANIMATIONS,
        ]);
        $test->assert('le formulaire de personnalisation rend', str_contains($html, 'data-color-sync'));
        $test->assert('le formulaire propose les animations', str_contains($html, 'anim-card__mark--pulse'));

        // Adhésion : le membre demande, le responsable accepte.
        $membership = new \AtlasTorrent\Services\Community\TeamMembershipService(
            $teams,
            new \AtlasTorrent\Repositories\TeamJoinRequestRepository($connection),
            new \AtlasTorrent\Services\NotificationService(
                new \AtlasTorrent\Repositories\NotificationRepository($connection),
                $preferences,
            ),
        );
        $membership->requestJoin($slug, $userId);
        $test->assert('demander à rejoindre ne fait pas entrer', !$teamService->show($slug, $userId, 1)['isMember']);
        $membership->accept($slug, $leaderId, $userId);
        $test->assert('un membre rejoint une équipe', $teamService->show($slug, $userId, 1)['isMember']);
        $membership->leave($slug, $userId);
        $test->assert('un membre quitte une équipe', !$teamService->show($slug, $userId, 1)['isMember']);

        $html = $view->render('teams.create', [
            'title' => 'Créer une équipe',
            'active' => 'teams',
        ]);
        $test->assert('le formulaire de création rend', str_contains($html, 'form--narrow'));

        // --- Favoris -----------------------------------------------------------
        // Le catalogue peut être vide : c'est une absence de contenu, pas un
        // défaut du code des favoris.
        $firstTorrent = $torrents->activeIds()[0] ?? null;

        if ($firstTorrent === null) {
            $test->assert('catalogue vide : test des favoris ignoré', true);
        }

        if ($firstTorrent !== null) {
            $favorites->toggle($userId, $firstTorrent);

            $html = $view->render('favorites.index', [
                'title' => 'Favoris',
                'active' => 'favorites',
                'favorites' => $browser->favorites($userId, 1),
            ]);
            $test->assert('la vue favoris rend la liste', str_contains($html, 'torrent'));

            $favorites->toggle($userId, $firstTorrent);
        }

        // --- Récompenses --------------------------------------------------------
        // Un badge est acquis avant le rendu : sans badge, la page ne traversait
        // pas la branche qui affiche la date d'obtention, et une page qui
        // plantait pour tout membre décoré passait le test.
        $badges->evaluate($userId);

        $catalogue = $badges->catalog($userId);
        $acquis = array_values(array_filter($catalogue, static fn (array $b): bool => $b['owned']));

        $test->assert('le membre a au moins un badge', $acquis !== []);

        // --- La prime qui accompagne le badge ---------------------------------
        // Un badge qui ne rapporte rien s'affiche sur un profil et s'arrête là.
        // Ce qui est vérifié ici, c'est que la prime est versée une fois — et
        // une seule, l'évaluation étant rejouée à chaque synchronisation.
        $primeAttendue = (int) $connection->scalar(
            'SELECT COALESCE(SUM(b.`reward_points`), 0)
             FROM `user_badges` ub JOIN `badges` b ON b.`id` = ub.`badge_id`
             WHERE ub.`user_id` = :id',
            ['id' => $userId],
        );

        $versee = static fn (): int => (int) $connection->scalar(
            "SELECT COALESCE(SUM(`delta`), 0) FROM `bonus_events`
             WHERE `user_id` = :id AND `reason` = 'badge'",
            ['id' => $userId],
        );

        $test->assert('les badges obtenus rapportent des points', $primeAttendue > 0);
        $test->same('la prime versée correspond aux badges', $primeAttendue, $versee());

        $badges->evaluate($userId);
        $test->same('une réévaluation ne repaie pas les mêmes badges', $primeAttendue, $versee());
        $test->assert(
            'un badge acquis porte sa date d’obtention',
            $acquis !== [] && ($acquis[0]['awarded_at'] ?? null) !== null,
        );

        foreach ($catalogue as $badge) {
            if (!$badge['owned'] && ($badge['awarded_at'] ?? null) !== null) {
                $test->assert('aucun badge daté n’est marqué non acquis', false);
            }
        }

        $html = $view->render('rewards.index', [
            'title' => 'Récompenses',
            'active' => 'rewards',
            'rewards' => $rewards->forUser($userId),
        ]);
        $test->assert('la vue récompenses rend le catalogue', str_contains($html, 'obtenu'));
        $test->assert('la vue récompenses date les badges acquis', str_contains($html, 'Obtenu le'));
        $test->assert('la date affichée est complète', !str_contains($html, 'Obtenu le —'));

        // --- Classements --------------------------------------------------------
        $html = $view->render('rankings.index', [
            'title' => 'Classements',
            'active' => 'rankings',
            'rankings' => $rankings->index(),
        ]);
        $test->assert('la vue classements rend un tableau', str_contains($html, 'Meilleur seed'));
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId ?? 0]);
    }
};
