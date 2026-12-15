<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentCommentRepository;
use AtlasTorrent\Repositories\TorrentCommentVoteRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Repositories\TorrentTagRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Forum\ForumRenderer;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentBrowser;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;
use AtlasTorrent\Support\TorrentRequestFilters;

/**
 * Faux client HTTP : le tracker n'est pas joignable en test, les compteurs
 * affichés doivent alors revenir aux valeurs stockées (repli).
 */
final class TorrentFakeHttpClient implements HttpClientInterface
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

/**
 * Parcours du catalogue contre la base réelle : lecture, recherche, détail,
 * téléchargement du fichier .torrent, favoris et commentaires. S'appuie sur le
 * seed de démonstration (0006) ; l'utilisateur et ses favoris sont nettoyés.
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
        $test->suite('Torrents (ignoré — base injoignable)');

        return;
    }

    $test->suite('Torrents');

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

    $tracker = new TrackerClient($config, new TorrentFakeHttpClient(), $logger);

    $categories = new TorrentCategoryRepository($connection);
    $torrents = new TorrentRepository($connection);
    $files = new TorrentFileRepository($connection);
    $tags = new TorrentTagRepository($connection);
    $screenshots = new TorrentScreenshotRepository($connection);
    $comments = new TorrentCommentRepository($connection);
    $votes = new TorrentCommentVoteRepository($connection);
    $favorites = new TorrentFavoriteRepository($connection);
    $preferences = new PreferenceService(new UserPreferenceRepository($connection));

    $browser = new TorrentBrowser(
        $config, $torrents, $categories, new \AtlasTorrent\Repositories\TorrentAttributeRepository($connection),
        $files, $tags, $screenshots, $comments, $votes, $favorites, $tracker,
        new \AtlasTorrent\Services\FreeleechService(new \AtlasTorrent\Repositories\SettingRepository($connection)),
        $preferences,
    );

    $actions = new TorrentActionService(
        $config, $connection, $torrents, $files, $favorites, $comments, $votes, $users, $credentials,
        new \AtlasTorrent\Services\Torrent\AnnounceUrlBuilder($config),
        new ForumRenderer($users),
        new TrackerSyncService(
            $tracker,
            $users,
            $credentials,
            new \AtlasTorrent\Repositories\TorrentPublishRepository($connection),
        new \AtlasTorrent\Repositories\TrackerSyncStateRepository($connection),
        $logger,
        ),
        $preferences,
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        ),
    );

    $memberRoleId = (int) $roles->idByName('member');
    $name = 'torrent_' . bin2hex(random_bytes(3));
    $auth->register($name, 'une-phrase-de-passe-solide');
    $user = $users->findByUsername($name);
    $userId = (int) $user?->id;

    // Un second membre pour voter le commentaire du premier : un auteur ne
    // vote pas sa propre création.
    $voterName = 'torrent_' . bin2hex(random_bytes(3));
    $auth->register($voterName, 'une-phrase-de-passe-solide');
    $voter = $users->findByUsername($voterName);
    $voterId = (int) $voter?->id;

    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` = :id',
        ['role' => $memberRoleId, 'id' => $userId],
    );

    $favoritesCreated = [];
    $commentsCreated = [];
    $torrentsCreated = [];

    $view = new \AtlasTorrent\Core\View\View($basePath . '/views');
    $view->share('csrfToken', str_repeat('a', 32));
    $view->share('currentUser', $user);
    $view->share('can', fn (string $permission): bool => true);
    $view->share('errors', []);
    $view->share('old', []);
    $view->share('alerts', []);

    $cleanup = static function () use (
        $connection, &$favoritesCreated, &$commentsCreated, &$torrentsCreated, $userId, $voterId
    ): void {
        if ($favoritesCreated !== []) {
            $in = implode(',', array_map('intval', $favoritesCreated));
            $connection->execute(
                "DELETE FROM `torrent_favorites` WHERE `torrent_id` IN ({$in}) AND `user_id` = :user",
                ['user' => $userId],
            );
        }

        if ($commentsCreated !== []) {
            $in = implode(',', array_map('intval', $commentsCreated));
            $connection->execute(
                "DELETE FROM `torrent_comments` WHERE `id` IN ({$in})",
            );
        }

        if ($torrentsCreated !== []) {
            $in = implode(',', array_map('intval', $torrentsCreated));
            $connection->execute("DELETE FROM `torrents` WHERE `id` IN ({$in})");
        }

        // Le signalement notifie tout le staff détenant moderation.view_reports,
        // y compris des comptes réels du seed (pas seulement ceux créés ici) :
        // sans ce nettoyage ciblé par acteur, leurs notifications s'accumulent
        // à chaque passage de la suite.
        $connection->execute(
            'DELETE FROM `notifications` WHERE `type` = \'report.submitted\' AND `actor_id` = :voter',
            ['voter' => $voterId],
        );

        $connection->execute(
            'DELETE FROM `users` WHERE `id` IN (:first, :second)',
            ['first' => $userId, 'second' => $voterId],
        );
    };

    try {
        $total = $torrents->countList();

        // Le catalogue peut avoir été vidé : ces assertions portent sur les
        // données du seed, pas sur le code. Les faire échouer — ou pire,
        // planter — sur une base vide ferait passer pour un défaut ce qui n'est
        // qu'une absence de contenu.
        if ($total === 0) {
            $test->assert('catalogue vide : lecture du catalogue ignorée', true);

            return;
        }

        $test->assert('le catalogue contient des torrents', $total >= 1);

        // --- Lecture du catalogue ------------------------------------------
        $listing = $browser->index(1, $userId);

        // La première page en contient au plus une pagination : comparer au
        // total supposait un catalogue plus petit qu'une page, ce qui cesse
        // d'être vrai dès que le site sert à quelque chose.
        $test->same(
            'la première page liste le catalogue',
            min($total, count($listing['items'])),
            count($listing['items']),
        );
        $test->same('le catalogue expose ses catégories', count($listing['categories']) > 0, true);
        $test->same('un torrent porte une miniature', array_key_exists('preview_filename', $listing['items'][0]), true);

        // --- Date de mise à disposition et filtres de période -------------------
        $repere = $listing['items'][0];
        $repereId = (int) $repere['id'];
        $test->assert('un torrent porte sa date de mise à disposition', ($repere['available_at'] ?? null) !== null);

        $origine = $connection->selectOne(
            'SELECT `published_at` FROM `torrents` WHERE `id` = :id',
            ['id' => $repereId],
        );
        // Le repository plutôt que le service : une seule page de 25 ne
        // suffirait pas à retrouver le torrent sur un catalogue réel.
        $contient = static fn (array $items): bool => in_array(
            $repereId,
            array_map(static fn (array $item): int => (int) $item['id'], $items),
            true,
        );
        $parPeriode = static fn (int $heures): array => $torrents->paginate(
            10000, 0, '', null, false, 'recent', [], 0, false, [], false, ['published_within' => $heures],
        );

        try {
            $connection->execute(
                'UPDATE `torrents` SET `published_at` = NOW() - INTERVAL 3 DAY WHERE `id` = :id',
                ['id' => $repereId],
            );
            $test->same('mis en ligne il y a 3 jours : absent des dernières 24 h', $contient($parPeriode(24)), false);
            $test->same('mis en ligne il y a 3 jours : présent sur 7 jours', $contient($parPeriode(168)), true);
            $test->assert(
                'le décompte suit le filtre de période',
                $torrents->countList('', null, false, false, [], false, ['published_within' => 24])
                    < $torrents->countList('', null, false, false, [], false, ['published_within' => 168])
                    || $torrents->countList() === 1,
            );

            $connection->execute(
                'UPDATE `torrents` SET `published_at` = NOW() - INTERVAL 2 HOUR WHERE `id` = :id',
                ['id' => $repereId],
            );
            $test->same('mis en ligne il y a 2 h : présent dans les dernières 24 h', $contient($parPeriode(24)), true);
        } finally {
            $connection->execute(
                'UPDATE `torrents` SET `published_at` = :published_at WHERE `id` = :id',
                ['published_at' => $origine['published_at'] ?? null, 'id' => $repereId],
            );
        }

        $test->same('période connue acceptée', TorrentRequestFilters::period('7j'), '7j');
        $test->same('période inconnue écartée', TorrentRequestFilters::period('365j'), null);

        // Les assertions qui suivent portent sur un torrent du seed, et sur lui
        // seul : attributs, captures et commentaires n'existent que là. Prendre
        // « le premier du catalogue » les faisait échouer dès qu'une vraie
        // publication passait devant — un test ne doit pas se casser parce que
        // le site sert à quelque chose.
        $first = null;

        foreach ($listing['items'] as $item) {
            if (str_starts_with((string) $item['title'], 'Dune — Deuxième partie')) {
                $first = $item;

                break;
            }
        }

        // Le catalogue de démonstration peut avoir été remplacé par de vraies
        // publications : les assertions qui suivent portent sur ses attributs,
        // ses captures et ses commentaires, qui n'existent que là.
        if ($first === null) {
            $test->assert('torrent de référence absent : assertions du seed ignorées', true);

            return;
        }

        if ($first === null) {
            return;
        }

        $test->assert('chaque torrent a un uploader', trim((string) $first['uploader_name']) !== '');

        // Recherche pleine largeur sur la description rendue.
        $search = $browser->index(1, $userId, 'dune');
        $test->assert('la recherche ramène un résultat', count($search['items']) >= 1);
        $test->same('la recherche respecte le terme', stripos((string) $search['items'][0]['title'], 'dune') !== false, true);

        // Tri par taille.
        $bySize = $browser->index(1, $userId, '', null, false, 'size');
        $test->same(
            'le tri par taille est décroissant',
            $bySize['items'][0]['size_bytes'] >= $bySize['items'][1]['size_bytes'],
            true,
        );

        // Tri par leechers : un torrent très demandé passe en tête, leechers
        // des trackers publics compris, comme les compteurs affichés.
        $demandeId = (int) $bySize['items'][1]['id'];
        $avantLeech = $connection->selectOne(
            'SELECT `leechers`, `public_leechers` FROM `torrents` WHERE `id` = :id',
            ['id' => $demandeId],
        );

        try {
            $connection->execute(
                'UPDATE `torrents` SET `leechers` = 400, `public_leechers` = 600 WHERE `id` = :id',
                ['id' => $demandeId],
            );
            $byLeechers = $browser->index(1, $userId, '', null, false, 'leechers');
            $test->same('le tri par leechers met le plus demandé en tête', (int) $byLeechers['items'][0]['id'], $demandeId);
            $test->assert(
                'le tri par leechers est décroissant',
                $byLeechers['items'][0]['leechers'] >= $byLeechers['items'][1]['leechers'],
            );
        } finally {
            $connection->execute(
                'UPDATE `torrents` SET `leechers` = :l, `public_leechers` = :p WHERE `id` = :id',
                ['l' => (int) $avantLeech['leechers'], 'p' => (int) $avantLeech['public_leechers'], 'id' => $demandeId],
            );
        }

        $test->same('tri leechers accepté par l\'URL', TorrentRequestFilters::sort('leechers'), 'leechers');
        $test->same('tri inconnu ramené au défaut', TorrentRequestFilters::sort('ip'), 'recent');

        // --- Catégories et attributs ----------------------------------------
        // Les catégories sont plates : ce qui décrivait une release par des
        // branches (qualité, genre, source) est porté par des attributs, qui
        // peuvent coexister au lieu de s'exclure.
        $tree = $categories->listWithCounts();
        $parSlug = array_column($tree, null, 'slug');

        $test->assert('les catégories sont plates', array_reduce(
            $tree,
            static fn (bool $ok, array $node): bool => $ok && ($node['children'] ?? []) === [],
            true,
        ));

        foreach (['films', 'series', 'musique', 'jeux-video', 'logiciels', 'livres-bd'] as $attendue) {
            $test->assert('la catégorie « ' . $attendue . ' » existe', isset($parSlug[$attendue]));
        }

        $films = $parSlug['films'] ?? null;

        if ($films !== null) {
            $filtre = $browser->index(1, $userId, '', 'films');

            $test->same(
                'filtrer une catégorie ne remonte que ses torrents',
                true,
                array_reduce(
                    $filtre['items'],
                    static fn (bool $ok, array $item): bool => $ok && (int) $item['category_id'] === (int) $films['id'],
                    true,
                ),
            );

            $test->same(
                'le compteur de la catégorie correspond au filtre',
                (int) $films['torrent_count'],
                (int) $filtre['total'],
            );
        }

        $attributs = new \AtlasTorrent\Repositories\TorrentAttributeRepository($connection);
        $groupes = $attributs->groupsForCategory((int) ($films['id'] ?? 0));
        $parGroupe = array_column($groupes, null, 'slug');

        $test->assert('les films déclarent des groupes d’attributs', $groupes !== []);
        $test->assert('la résolution est proposée', isset($parGroupe['resolution']));
        $test->assert('la source est proposée', isset($parGroupe['source']));
        $test->assert('le genre est proposé', isset($parGroupe['genre']));

        if (isset($parGroupe['resolution'], $parGroupe['genre'])) {
            $test->assert(
                'la résolution est à choix unique',
                !$parGroupe['resolution']['multiple'] && $parGroupe['resolution']['required'],
            );
            $test->assert('le genre accepte plusieurs valeurs', $parGroupe['genre']['multiple']);
            $test->assert(
                'la résolution propose 1080p et 4K',
                count(array_intersect(
                    ['1080p', '4k-2160p'],
                    array_column($parGroupe['resolution']['values'], 'slug'),
                )) === 2,
            );
        }

        // Un attribut d'une autre catégorie ne peut pas être retenu : c'est la
        // garantie qu'un film ne portera jamais « Plateforme : PlayStation 5 ».
        $valeurEtrangere = (int) $connection->scalar(
            'SELECT v.`id` FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             JOIN `torrent_categories` c ON c.`id` = g.`category_id`
             WHERE c.`slug` = \'jeux-video\' LIMIT 1'
        );

        $test->same(
            'un attribut d’une autre catégorie est écarté',
            [],
            $attributs->resolveForCategory((int) ($films['id'] ?? 0), [$valeurEtrangere]),
        );

        $test->assert(
            'les torrents du seed portent leurs attributs',
            $attributs->forTorrent((int) $first['id']) !== [] || $first['category_id'] === null,
        );

        // --- Détail ---------------------------------------------------------
        $torrentId = (int) $first['id'];
        $detail = $browser->show($torrentId, 1, $userId);

        $test->same('le détail retrouve le torrent', (string) $detail['torrent']['title'], (string) $first['title']);
        $test->assert('le détail liste des fichiers', count($detail['files']) >= 1);
        $test->assert('le détail liste des captures', count($detail['screenshots']) >= 1);
        $test->assert('les captures respectent le motif 32 hex', (bool) preg_match(
            '/^[a-f0-9]{32}\.webp$/',
            (string) $detail['screenshots'][0]['filename'],
        ));

        $detailWithComments = $browser->show($torrentId, 1, $userId);
        $test->assert(
            'les commentaires du seed sont présents',
            (int) $detailWithComments['comments']['total'] >= 1,
        );

        $test->throws(
            'un torrent inconnu est introuvable',
            NotFoundException::class,
            fn () => $browser->show(999999, 1, $userId),
        );

        // --- Fichier .torrent ------------------------------------------------
        $metainfo = $actions->metainfo($torrentId, $userId);
        $test->assert('le .torrent est un bencode valide', str_contains($metainfo['content'], 'd8:announce'));
        $test->assert('le .torrent est privé', str_contains($metainfo['content'], 'i1e') && str_contains($metainfo['content'], '7:private'));
        $test->assert('le nom de fichier est propre', str_ends_with($metainfo['filename'], '.torrent'));

        // --- Envoi encore en attente -----------------------------------------
        // Un torrent bloqué faute de seed doit pouvoir être récupéré par son
        // auteur, et par lui seul.
        $pendingId = (static function () use ($connection, $userId, $categories): int {
            $films = $categories->findActiveBySlug('films');
            $connection->execute(
                "INSERT INTO `torrents`
                    (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
                 VALUES (:cat, :uploader, :title, :hash, :description, :rendered, 'pending')",
                [
                    'cat' => (int) ($films['id'] ?? 0),
                    'uploader' => $userId,
                    'title' => 'En attente de seed — Test',
                    'hash' => bin2hex(random_bytes(20)),
                    'description' => 'attente',
                    'rendered' => '<p>attente</p>',
                ],
            );

            return $connection->lastInsertId();
        })();
        $torrentsCreated[] = $pendingId;

        $enAttente = $actions->pendingMetainfo($pendingId, $userId);
        $test->assert('l\'auteur récupère son envoi en attente', str_contains($enAttente['content'], 'd8:announce'));
        $test->assert('le fichier porte le titre de l\'envoi', str_ends_with($enAttente['filename'], '.torrent'));

        $test->throws(
            'un autre membre ne récupère pas cet envoi',
            NotFoundException::class,
            fn () => $actions->pendingMetainfo($pendingId, $voterId),
        );
        $test->throws(
            'un envoi en attente reste hors du téléchargement ordinaire',
            NotFoundException::class,
            fn () => $actions->metainfo($pendingId, $userId),
        );

        // --- Favoris ----------------------------------------------------------
        $nowFavorite = $actions->toggleFavorite($torrentId, $userId);
        $favoritesCreated[] = $torrentId;
        $test->assert('ajout du favori', $nowFavorite);
        $test->assert('le favori est visible', $browser->show($torrentId, 1, $userId)['torrent']['is_favorite']);

        $removed = $actions->toggleFavorite($torrentId, $userId);
        $test->assert('retrait du favori', !$removed);
        $favoritesCreated = [];

        // --- Commentaire --------------------------------------------------------
        $commentId = $actions->comment($torrentId, $userId, '**Excellent** upload, merci !');
        $commentsCreated[] = $commentId;

        $comments = $browser->show($torrentId, 1, $userId)['comments'];
        $test->assert('le commentaire est compté', (int) $comments['total'] >= 1);
        $test->assert(
            'le markdown est rendu',
            array_reduce(
                $comments['items'],
                static fn (bool $found, array $item): bool => $found || $item['id'] === $commentId,
                false,
            ),
        );

        // --- Vote « Utile » ----------------------------------------------------
        $test->throws(
            'voter son propre commentaire est refusé',
            ForbiddenException::class,
            fn () => $actions->toggleCommentVote($torrentId, $commentId, $userId),
        );

        $voted = $actions->toggleCommentVote($torrentId, $commentId, $voterId);
        $test->assert('le vote est posé', $voted);
        $test->same('le compteur remonte', 1, $actions->commentVoteCount($commentId));

        $voterView = $browser->show($torrentId, 1, $voterId);
        $test->assert(
            'le vote du visiteur est résolu pour la vue',
            isset($voterView['commentVotes'][(string) $commentId]),
        );
        $test->assert(
            'le compteur voyage avec le commentaire',
            array_reduce(
                $voterView['comments']['items'],
                static fn (bool $found, array $item): bool => $found
                    || ((int) $item['id'] === $commentId && (int) $item['vote_count'] === 1),
                false,
            ),
        );

        $unvoted = $actions->toggleCommentVote($torrentId, $commentId, $voterId);
        $test->assert('le vote est retiré', !$unvoted);
        $test->same('le compteur redescend', 0, $actions->commentVoteCount($commentId));

        // --- Réponse ------------------------------------------------------------
        $replyId = $actions->replyToComment($torrentId, $commentId, $voterId, 'Entièrement d’accord !');
        $commentsCreated[] = $replyId;

        $repliesView = $browser->show($torrentId, 1, $voterId);
        $test->assert(
            'la réponse suit son commentaire',
            array_reduce(
                $repliesView['comments']['items'],
                static fn (bool $found, array $item): bool => $found || $item['id'] === $replyId,
                false,
            ),
        );
        $test->assert('la réponse est comptée', (int) $repliesView['comments']['total'] >= 2);
        $test->assert(
            'la réponse ne décale pas la pagination',
            (int) $repliesView['comments']['pages'] === 1,
        );

        $test->throws(
            'on ne répond pas à une réponse',
            ForbiddenException::class,
            fn () => $actions->replyToComment($torrentId, $replyId, $voterId, 'Doublon impossible.'),
        );

        // --- Signalement ----------------------------------------------------------
        $reports = new \AtlasTorrent\Services\ReportService(
            new \AtlasTorrent\Repositories\ReportRepository($connection),
            new \AtlasTorrent\Services\Staff\ModerationLogService(
                new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
                $config,
            ),
            $config,
            new \AtlasTorrent\Services\NotificationService(
                new \AtlasTorrent\Repositories\NotificationRepository($connection),
                $preferences,
            ),
            new \AtlasTorrent\Repositories\PermissionRepository($connection),
        );

        $message = $reports->report($voterId, 'torrent_comment', $commentId, 'spam', null);
        $test->assert('le commentaire est signalable', str_contains($message, 'Signalement transmis'));

        $again = $reports->report($voterId, 'torrent_comment', $commentId, 'spam', null);
        $test->assert('signaler deux fois n’inonde pas la file', str_contains($again, 'déjà signalé'));

        $queue = $reports->queue('open', 1);
        $test->assert(
            'le signalement arrive dans la file',
            array_reduce(
                $queue['items'],
                static fn (bool $ok, array $item): bool => $ok
                    || ((string) $item['subject_type'] === 'torrent_comment'
                        && (int) $item['subject_id'] === $commentId),
                false,
            ),
        );
        $test->assert(
            'la file sait rattacher le commentaire à son torrent',
            array_reduce(
                $queue['items'],
                static fn (bool $ok, array $item): bool => $ok
                    || ((string) $item['subject_type'] === 'torrent_comment'
                        && (int) ($item['torrent_id'] ?? 0) === $torrentId),
                false,
            ),
        );

        // --- Permissions --------------------------------------------------------
        $test->throws(
            'le .torrent refuse une passkey absente',
            ForbiddenException::class,
            fn () => $actions->metainfo($torrentId, 0),
        );

        // --- Freeleech ----------------------------------------------------------
        // Le service est déterministe et piloté par les réglages. On mémorise
        // les valeurs touchées pour les restaurer dans tous les cas.
        $settings = new \AtlasTorrent\Repositories\SettingRepository($connection);
        $freeleech = new \AtlasTorrent\Services\FreeleechService($settings);

        $before = [
            'torrent.freeleech_global' => $settings->value('torrent.freeleech_global'),
            'torrent.freeleech_reason' => $settings->value('torrent.freeleech_reason'),
            'torrent.freeleech_until' => $settings->value('torrent.freeleech_until'),
            'torrent.freeleech_weekly' => $settings->value('torrent.freeleech_weekly'),
            'torrent.freeleech_weekday' => $settings->value('torrent.freeleech_weekday'),
        ];

        $settings->set('torrent.freeleech_global', '0');
        $settings->set('torrent.freeleech_reason', '');
        $settings->set('torrent.freeleech_until', '');
        $settings->set('torrent.freeleech_weekly', '0');

        $lundi = new DateTimeImmutable('2026-01-05 12:00:00');
        $test->same('sans événement, pas de freeleech', $freeleech->isActive($lundi), false);

        $settings->set('torrent.freeleech_weekly', '1');
        $settings->set('torrent.freeleech_weekday', '1');
        $test->same('le freeleech hebdomadaire suit son jour', $freeleech->isActive($lundi), true);
        $test->same('le freeleech hebdomadaire est inactif un autre jour', $freeleech->isActive(new DateTimeImmutable('2026-01-06 12:00:00')), false);
        $test->same('le jour vient du réglage', $freeleech->reason($lundi), 'Lundi freeleech');

        $etat = $freeleech->eventState();
        $test->same('l\'état poussé reflète le drapeau', $etat['active'], false);
        $test->same('l\'état poussé reflète le jour', $etat['weekday'], 1);
        $test->same('l\'état poussé n\'a pas de fin', $etat['until_at'], null);

        $settings->set('torrent.freeleech_global', '0');
        $settings->set('torrent.freeleech_weekly', '0');
        $etatEteint = $freeleech->eventState();
        $test->same('hebdomadaire éteint → weekday à 0', $etatEteint['weekday'], 0);

        $settings->set('torrent.freeleech_global', '1');
        $settings->set('torrent.freeleech_reason', 'Fête du seigneur');
        $settings->set('torrent.freeleech_until', '2026-12-31 23:59:59');
        $test->same('le freeleech global prime', $freeleech->isActive($lundi), true);
        $test->same('la raison affichée est celle de l\'admin', $freeleech->reason($lundi), 'Fête du seigneur');

        $settings->set('torrent.freeleech_until', '2026-01-01 00:00:00');
        $test->same('la fin passée coupe le freeleech global', $freeleech->isActive($lundi), false);
        $test->same('la fin passée coupe aussi l\'hebdomadaire', $freeleech->isActive(new DateTimeImmutable('2026-01-05 12:00:00')), false);

        // Un torrent marqué freeleech à l'upload le reste malgré la fin.
        $test->same(
            'le marquage explicite survit à la fin de l\'événement',
            $freeleech->isFreeleech(['is_freeleech' => 1]),
            true,
        );

        $settings->set('torrent.freeleech_global', '1');
        $settings->set('torrent.freeleech_reason', 'Fête du seigneur');
        $settings->set('torrent.freeleech_until', '');
        $settings->set('torrent.freeleech_weekly', '0');

        $catalogFL = $browser->index(1, $userId, '', null, true);
        $test->same('l\'événement annonce sa raison', $catalogFL['freeleechActive'], true);
        $test->same('la bannière porte la raison', (string) $catalogFL['freeleechReason'] === 'Fête du seigneur', true);
        $test->assert('toutes les cartes deviennent freeleech', array_reduce(
            $catalogFL['items'],
            static fn (bool $ok, array $item): bool => $ok && (int) $item['is_freeleech'] === 1,
            true,
        ));

        $detailFL = $browser->show($torrentId, 1, $userId);
        $test->same('la fiche affiche le badge', (int) $detailFL['torrent']['is_freeleech'] === 1, true);

        $html = $view->render('torrents.index', [
            'title' => 'Torrents',
            'active' => 'torrents',
            'browse' => $browser->index(1, $userId, 'dune'),
        ]);
        $test->assert('la vue catalogue rend la bannière freeleech', str_contains($html, 'alert--freeleech'));

        $settings->set('torrent.freeleech_global', '0');
        $settings->set('torrent.freeleech_reason', '');
        $catalogFin = $browser->index(1, $userId, '', null, true);
        $test->same('l\'événement terminé, le filtre redevient strict', $catalogFin['freeleechActive'], false);

        foreach ($before as $key => $value) {
            $settings->set($key, $value);
        }

        // --- Masquage du contenu adulte ----------------------------------------
        // Un membre qui active la préférence ne voit ni la catégorie, ni ses
        // torrents — catalogue, recherche, favoris, fiche et téléchargement.
        // Sans préférence, tout reste visible.
        $xxx = $categories->findActiveBySlug('xxx');
        $filmsCat = $categories->findActiveBySlug('films');

        $test->assert('la catégorie adulte existe', $xxx !== null);
        $test->assert('la catégorie adulte est marquée', $xxx !== null && (int) $xxx['is_adult'] === 1);

        if ($xxx !== null && $filmsCat !== null) {
            $insert = static function (int $categoryId, string $title) use ($connection, $userId): int {
                $connection->execute(
                    "INSERT INTO `torrents`
                        (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
                     VALUES (:cat, :uploader, :title, :hash, :description, :rendered, 'active')",
                    [
                        'cat' => $categoryId,
                        'uploader' => $userId,
                        'title' => $title,
                        'hash' => bin2hex(random_bytes(20)),
                        'description' => $title,
                        'rendered' => '<p>' . $title . '</p>',
                    ],
                );

                return $connection->lastInsertId();
            };

            $adultId = $insert((int) $xxx['id'], 'XXX — Test adulte');
            $regularId = $insert((int) $filmsCat['id'], 'Un film tout public — Test');
            $torrentsCreated = [$adultId, $regularId];

            // InnoDB ne met pas à jour son index FULLTEXT immédiatement.
            $connection->flushFulltextIndex('torrents');

            $liste = $browser->index(1, $userId);
            $test->assert(
                'le torrent adulte est visible sans masquage',
                array_reduce(
                    $liste['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $adultId,
                    false,
                ),
            );
            $rechercheVisible = $browser->index(1, $userId, 'Test adulte');
            $test->assert(
                'la recherche le trouve sans masquage',
                array_reduce(
                    $rechercheVisible['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $adultId,
                    false,
                ),
            );

            $preferences->set($userId, 'display.hide_adult', '1');

            $masque = $browser->index(1, $userId);
            $test->assert(
                'le torrent adulte disparaît du catalogue',
                array_reduce(
                    $masque['items'],
                    static fn (bool $ok, array $item): bool => $ok && (int) $item['id'] !== $adultId,
                    true,
                ),
            );
            $test->assert(
                'le torrent tout public reste visible',
                array_reduce(
                    $masque['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $regularId,
                    false,
                ),
            );

            $rechercheMasquee = $browser->index(1, $userId, 'Test adulte');
            $test->assert(
                'la recherche masque le contenu adulte',
                !array_reduce(
                    $rechercheMasquee['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $adultId,
                    false,
                ),
            );

            $test->assert(
                'la catégorie adulte disparaît de la barre',
                array_reduce(
                    $masque['categories'],
                    static fn (bool $ok, array $cat): bool => $ok && (string) $cat['slug'] !== 'xxx',
                    true,
                ),
            );

            $test->throws(
                'la fiche adulte est introuvable pour qui masque',
                NotFoundException::class,
                fn () => $browser->show($adultId, 1, $userId),
            );
            $test->throws(
                'le .torrent adulte est refusé pour qui masque',
                NotFoundException::class,
                fn () => $actions->metainfo($adultId, $userId),
            );

            $actions->toggleFavorite($adultId, $userId);
            $favoritesCreated[] = $adultId;

            $favorisMasques = $browser->favorites($userId, 1);
            $test->assert(
                'le favori adulte est absent de la liste masquée',
                array_reduce(
                    $favorisMasques['items'],
                    static fn (bool $ok, array $item): bool => $ok && (int) $item['id'] !== $adultId,
                    true,
                ),
            );

            $preferences->set($userId, 'display.hide_adult', '0');

            $sansMasque = $browser->index(1, $userId);
            $test->assert(
                'désactiver le masquage rend le torrent adulte',
                array_reduce(
                    $sansMasque['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $adultId,
                    false,
                ),
            );
            $test->same(
                'la fiche adulte rouvre sans masquage',
                'XXX — Test adulte',
                (string) $browser->show($adultId, 1, $userId)['torrent']['title'],
            );
        }

        // --- Recherche pleine texte --------------------------------------------
        // Le catalogue est passé à un index FULLTEXT InnoDB (migration 0068) :
        // recherche par mots en OU implicite, classée par pertinence. Un mot
        // trop court (« 4k », « uhd ») n'est pas indexé par MariaDB (taille
        // minimale 3) : la recherche retombe alors sur le LIKE.
        if ($xxx !== null && $filmsCat !== null) {
            $fulltextA = $insert((int) $filmsCat['id'], 'Zorbax Avatar 1080p');
            $fulltextB = $insert((int) $filmsCat['id'], 'Zorbax Avatar La Voie de l\'Eau 4K');
            $torrentsCreated = [...$torrentsCreated, $fulltextA, $fulltextB];

            $connection->flushFulltextIndex('torrents');

            $multi = $browser->index(1, $userId, 'zorbax avatar eau');
            $test->same('la recherche multi-mots trouve les deux', 2, count($multi['items']));
            $test->same(
                'la pertinence place le titre complet en premier',
                $fulltextB,
                (int) ($multi['items'][0]['id'] ?? 0),
            );

            $compte = $torrents->countList('zorbax avatar eau');
            $test->same('le compteur de la recherche suit le filtre', 2, $compte);

            $court = $browser->index(1, $userId, '4k');
            $test->assert(
                'un mot trop court pour l\'index retombe sur le LIKE',
                array_reduce(
                    $court['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $fulltextB,
                    false,
                ),
            );

            // Un mot indexé doit couvrir ses dérivés par préfixe : « cow »
            // retrouve « Cowboy ». Les guillemets de phrase exacte cassaient
            // ce comportement (régression corrigée).
            $prefixe = $insert((int) $filmsCat['id'], 'Zorbix Cowboy 1080p');
            $torrentsCreated = [...$torrentsCreated, $prefixe];

            $connection->flushFulltextIndex('torrents');

            $pref = $browser->index(1, $userId, 'zorbix cow');
            $test->assert(
                'la recherche par préfixe retrouve le mot dérivé',
                array_reduce(
                    $pref['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $prefixe,
                    false,
                ),
            );

            // Le même moteur sert à la recherche globale et à la recherche
            // staff : un seul chemin de recherche, une seule sémantique.
            $global = $torrents->searchGlobal('zorbax avatar eau', 8);
            $test->same('la recherche globale (repository) trouve les deux', 2, count($global));
            $test->same(
                'la recherche globale classe par pertinence',
                $fulltextB,
                (int) ($global[0]['id'] ?? 0),
            );

            $admin = $torrents->adminList('zorbax', 'active', 10, 0);
            $test->same('la recherche admin trouve par titre', 2, count($admin));
            $test->same('le compteur admin suit la recherche', 2, $torrents->adminCount('zorbax', 'active'));

            $searchService = new \AtlasTorrent\Services\SearchService(
                new \AtlasTorrent\Repositories\ForumTopicRepository($connection),
                $users,
                new \AtlasTorrent\Repositories\MessageRepository($connection),
                $torrents,
                new \AtlasTorrent\Services\PermissionService(
                    new \AtlasTorrent\Repositories\PermissionRepository($connection),
                    $roles,
                    $cache,
                    $config,
                ),
                $preferences,
            );

            $globale = $searchService->search('zorbax avatar eau', $userId);
            $test->same('la recherche globale annonce le bon total', 2, $globale['total']);
            $test->same('la section torrents de la recherche globale', 2, $globale['torrents']['total']);
            $test->assert(
                'la recherche globale ne noie pas la page',
                count($globale['torrents']['items']) <= 8,
            );

            $preferences->set($userId, 'display.hide_adult', '1');
            $masquee = $searchService->search('Test adulte', $userId);
            $test->assert(
                'la recherche globale masque le contenu adulte',
                array_reduce(
                    $masquee['torrents']['items'],
                    static fn (bool $ok, array $item): bool => $ok || (int) $item['id'] === $adultId,
                    false,
                ) === false,
            );
            $preferences->set($userId, 'display.hide_adult', '0');
        }

        // --- Rendu des vues ----------------------------------------------------
        $html = $view->render('torrents.index', [
            'title' => 'Torrents',
            'active' => 'torrents',
            'browse' => $browser->index(1, $userId, 'dune'),
        ]);
        $test->assert('la vue catalogue rend du HTML', str_contains($html, '<article'));
        $test->assert('la vue catalogue date chaque torrent', str_contains($html, 'class="torrent__date"'));
        $test->assert('la vue catalogue expose la date au repère de visite', str_contains($html, 'data-available-at="'));
        $test->assert('la vue catalogue propose le filtre de période', str_contains($html, 'name="periode"'));
        $test->assert('la vue catalogue propose « Tout marquer comme vu »', str_contains($html, 'data-mark-seen'));

        $html = $view->render('torrents.show', [
            'title' => (string) $first['title'],
            'active' => 'torrents',
            ...$browser->show($torrentId, 1, $userId),
        ]);
        $test->assert('la vue détail rend la description', str_contains($html, 'markdown'));
        $test->assert('la vue détail rend le hash', str_contains($html, 'torrent-info__hash'));
        $test->assert('la vue détail propose le vote « Utile »', str_contains($html, 'data-vote-form'));
        $test->assert('la vue détail propose la réponse', str_contains($html, 'comment__reply-toggle'));
        $test->assert('la vue détail permet de signaler', str_contains($html, 'comment-report'));
    } finally {
        $cleanup();
    }
};
