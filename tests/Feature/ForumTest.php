<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\ForumCategoryRepository;
use AtlasTorrent\Repositories\ForumAttachmentRepository;
use AtlasTorrent\Repositories\ForumForumRepository;
use AtlasTorrent\Repositories\ForumPostReactionRepository;
use AtlasTorrent\Repositories\ForumPostRepository;
use AtlasTorrent\Repositories\ForumSubscriptionRepository;
use AtlasTorrent\Repositories\ForumTopicRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Forum\ForumAttachmentService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Parcours du forum contre la base réelle : création, réponse, réactions,
 * notifications, modération, suppression. Comme pour l'authentification, tout
 * ce qui est créé est détruit à la fin.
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
        $test->suite('Forum (ignoré — base injoignable)');

        return;
    }

    $test->suite('Forum');

    $cache = new ArrayCache();
    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], $cache);

    $users = new UserRepository($connection);
    $credentials = new \AtlasTorrent\Repositories\UserCredentialRepository($connection);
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
            new \AtlasTorrent\Repositories\SettingRepository($connection),
        ),
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
    );

    $permissionService = new PermissionService($permissions, $roles, $cache, $config);
    $notifications = new NotificationRepository($connection);
    $preferences = new \AtlasTorrent\Services\PreferenceService(
        new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
    );

    $attachmentsDir = sys_get_temp_dir() . '/atlas-forum-attachments-test';
    @mkdir($attachmentsDir, 0700, true);

    $attachments = new ForumAttachmentService(
        new ForumAttachmentRepository($connection),
        new \AtlasTorrent\Core\Media\ImageOptimizer($attachmentsDir, (array) $config->get('site.uploads.forum', [])),
        $config,
        $attachmentsDir,
    );

    $reputationEvents = new \AtlasTorrent\Repositories\ReputationRepository($connection);
    $reputation = new \AtlasTorrent\Services\ReputationService($reputationEvents, $users, $config);

    $badges = new \AtlasTorrent\Repositories\BadgeRepository($connection);
    $badgeService = new \AtlasTorrent\Services\BadgeService(
        $badges, $users, new ForumPostRepository($connection), new NotificationService($notifications, $preferences),
    );
    $promotions = new \AtlasTorrent\Services\PromotionService(
        $users, $roles,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
        new NotificationService($notifications, $preferences),
        $permissionService,
    );
    $recompenses = new \AtlasTorrent\Services\RewardService($badgeService, $promotions);
    $reputation->withRewards($recompenses);

    $categories = new ForumCategoryRepository($connection);
    $forums = new ForumForumRepository($connection);
    $topics = new ForumTopicRepository($connection);
    $posts = new ForumPostRepository($connection);
    $subscriptions = new ForumSubscriptionRepository($connection);
    $reactions = new ForumPostReactionRepository($connection);

    $reads = new \AtlasTorrent\Repositories\ForumTopicReadRepository($connection);
    $renderer = new \AtlasTorrent\Services\Forum\ForumRenderer($users);
    $counters = new \AtlasTorrent\Services\Forum\ForumCounters($forums, $topics);

    $browser = new \AtlasTorrent\Services\Forum\ForumBrowser(
        $config, $categories, $forums, $topics, $posts, $subscriptions, $reactions,
        $reads, $permissionService, $renderer,
    );

    $forumNotifier = new \AtlasTorrent\Services\Forum\ForumNotifier(
        new NotificationService($notifications, $preferences), $subscriptions, $users, $renderer, $browser,
    );

    $moderationLog = new \AtlasTorrent\Services\Staff\ModerationLogService(
        new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
        $config,
    );

    $forum = new \AtlasTorrent\Services\Forum\ForumPostService(
        $connection, $topics, $posts, $reads, $notifications, $attachments,
        $renderer, $forumNotifier, $counters, $reputation,
        new \AtlasTorrent\Services\ReportService(
            new \AtlasTorrent\Repositories\ReportRepository($connection),
            $moderationLog,
            $config,
            new \AtlasTorrent\Services\NotificationService($notifications, $preferences),
            $permissions,
        ),
        $recompenses,
        new \AtlasTorrent\Repositories\ModuleBanRepository($connection),
        $moderationLog,
    );

    $engagement = new \AtlasTorrent\Services\Forum\ForumEngagementService(
        $connection, $reactions, $subscriptions, $topics, $posts, $permissionService, $reputation,
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        ),
    );

    $moderation = new \AtlasTorrent\Services\Forum\ForumModerationService(
        $connection, $topics, $posts, $counters, $forum, $moderationLog,
    );

    $password = 'une-phrase-de-passe-solide';

    $aName = 'forum_a_' . bin2hex(random_bytes(3));
    $bName = 'forum_b_' . bin2hex(random_bytes(3));

    $auth->register($aName, $password);
    $auth->register($bName, $password);

    $author = $users->findByUsername($aName);
    $replier = $users->findByUsername($bName);

    $authorId = (int) $author?->id;
    $replierId = (int) $replier?->id;
    $memberRoleId = (int) $roles->idByName('member');

    $connection->execute(
        'UPDATE `users` SET `primary_role_id` = :role WHERE `id` IN (:a, :b)',
        ['role' => $memberRoleId, 'a' => $authorId, 'b' => $replierId],
    );

    // Nettoyage en cas d'échec en cours de route : on verrouille dans un bloc
    // que chaque assertion n'interrompt pas — le lanceur n'a pas d'afterEach.
    $topicsCreated = [];
    $cleanup = static function () use ($connection, &$topicsCreated, $authorId, $replierId, $attachmentsDir): void {
        foreach ($topicsCreated as $topicId) {
            $connection->execute('DELETE FROM `forum_topics` WHERE `id` = :id', ['id' => $topicId]);
        }

        // Les compteurs des forums sont dénormalisés : supprimer les sujets en
        // SQL les laisse gonflés, et l'accueil du forum affiche ensuite des
        // chiffres faux jusqu'au prochain passage du cron. Un test ne doit pas
        // laisser le site dans un état qu'il prétend vérifier.
        if ($topicsCreated !== []) {
            (new AtlasTorrent\Services\Forum\ForumCounters(
                new AtlasTorrent\Repositories\ForumForumRepository($connection),
                new AtlasTorrent\Repositories\ForumTopicRepository($connection),
            ))->refreshAll();
        }

        $connection->execute(
            'DELETE FROM `forum_attachments` WHERE `user_id` IN (:a, :b)',
            ['a' => $authorId, 'b' => $replierId],
        );

        foreach (glob($attachmentsDir . '/*.webp') ?: [] as $file) {
            @unlink($file);
        }

        $connection->execute(
            'DELETE FROM `notifications`
             WHERE `user_id` IN (:a1, :b1) OR `actor_id` IN (:a2, :b2)',
            [
                'a1' => $authorId, 'b1' => $replierId,
                'a2' => $authorId, 'b2' => $replierId,
            ],
        );
        $connection->execute(
            'DELETE FROM `users` WHERE `id` IN (:a, :b)',
            ['a' => $authorId, 'b' => $replierId],
        );
    };

    try {
        // --- Catalogue ------------------------------------------------------
        $categories = $browser->index();
        $test->assert('l\'accueil expose des catégories', count($categories) >= 3);
        $test->assert('chaque catégorie porte ses forums', array_reduce(
            $categories,
            static fn (bool $carry, array $category): bool => $carry && $category['forums'] !== [],
            true,
        ));

        $presentations = $browser->forumBySlug('presentations');
        $test->assert('forum trouvé par slug', $presentations['name'] !== '');

        $test->throws(
            'slug inconnu : exception',
            NotFoundException::class,
            static fn () => $browser->forumBySlug('absolument-inconnu'),
        );

        $presentationsId = (int) $presentations['id'];
        $counterBefore = (int) $browser->forumTopics($presentations, 1)['total'];

        // --- Création d'un sujet avec mention -------------------------------
        $title = 'Sujet de test ' . bin2hex(random_bytes(3));
        $content = "Bonjour @{$bName}, voici un sujet **important**.\n\n- premier point\n- second point";

        $topicId = $forum->createTopic($authorId, $presentationsId, $title, $content);
        $topicsCreated[] = $topicId;

        $topic = $browser->topicById($topicId);
        $test->same('sujet créé avec le bon titre', $title, $topic['title']);
        $test->same('premier message compté', 1, (int) $topic['post_count']);
        $test->same(
            'compteur du forum incrémenté',
            $counterBefore + 1,
            (int) $browser->forumTopics($presentations, 1)['total'],
        );

        $threadForAuthor = $browser->topic($topic, 1, $authorId);
        $test->same('un seul message au début', 1, count($threadForAuthor['items']));
        $test->assert('l\'auteur peut éditer son propre message', $threadForAuthor['items'][0]['can_edit']);

        $threadForReplier = $browser->topic($topic, 1, $replierId);
        $test->assert('l\'autre membre ne peut pas éditer', !$threadForReplier['items'][0]['can_edit']);

        $mentionCount = $notifications->unreadCount($replierId);
        $test->assert('mention notifiée au membre cité', $mentionCount >= 1);

        // --- Recherche ------------------------------------------------------
        $search = $browser->search('Sujet de test', 1);
        $test->assert(
            'recherche : le sujet remonte',
            in_array($topicId, array_map(static fn (array $t): int => (int) $t['id'], $search['items']), true),
        );

        $test->same('recherche vide : aucun résultat', 0, $browser->search('zzzzz_rien_zzzzz', 1)['total']);

        // --- Réponse et notifications ----------------------------------------
        $postId = $forum->reply($replierId, $replier->username, $topic, 'Ma première réponse.');
        $test->assert('réponse créée', $postId > 0);

        $topic = $browser->topicById($topicId);
        $test->same('compteur de réponses mis à jour', 2, (int) $topic['post_count']);
        $test->assert('auteur notifié de la réponse', $notifications->unreadCount($authorId) >= 1);

        // Le filtre « non lues » : seule facon d'atteindre une notification
        // ancienne derriere des milliers d'autres, et de faire redescendre la
        // pastille de la cloche.
        $nonLues = $notifications->paginate($authorId, 20, 0, true);
        $test->assert('le filtre ne retient que des non lues', array_reduce(
            $nonLues,
            static fn (bool $porte, array $item): bool => $porte && (int) $item['is_read'] === 0,
            true,
        ));
        $test->assert('le filtre remonte la notification non lue', $nonLues !== []);
        $test->assert(
            'sans filtre, la liste est au moins aussi longue',
            count($notifications->paginate($authorId, 20, 0)) >= count($nonLues),
        );

        $notifications->markAllRead($authorId);
        $test->same('tout marquer comme lu vide le filtre', [], $notifications->paginate($authorId, 20, 0, true));
        $test->same('et remet la pastille a zero', 0, $notifications->unreadCount($authorId));

        $thread = $browser->topic($topic, 1, $replierId);
        $test->same('deux messages visibles', 2, count($thread['items']));
        $test->assert('réponse de l\'autre membre éditable par personne sauf l\'auteur', $thread['items'][1]['can_edit']);

        // --- Réactions et réputation -----------------------------------------
        $reactionPost = $thread['items'][1];
        $reputationBefore = (int) $users->findByUsername($bName)?->reputation;

        $test->assert('réaction posée', $engagement->toggleReaction($authorId, $reactionPost, 'like'));
        $test->same('compteur de réactions', 1, $browser->postLikeCount((int) $reactionPost['id']));
        $test->same('réputation augmentée', $reputationBefore + 1, (int) $users->findByUsername($bName)?->reputation);

        $test->assert('réaction retirée', !$engagement->toggleReaction($authorId, $reactionPost, 'like'));
        $test->same('réputation redescendue', $reputationBefore, (int) $users->findByUsername($bName)?->reputation);

        // Les trois réactions sont indépendantes : « J'aime » ne compte ni
        // dans « Utile » ni dans « Merci ».
        $reactionPostId = (int) $reactionPost['id'];

        $engagement->toggleReaction($authorId, $reactionPost, 'like');
        $test->same('« J’aime » seul compté', ['like' => 1], $browser->postReactionCounts($reactionPostId));

        $engagement->toggleReaction($authorId, $reactionPost, 'thanks');
        $counts = $browser->postReactionCounts($reactionPostId);
        $test->same('« Merci » compté à part', 1, $counts['thanks'] ?? 0);
        $test->same('« Utile » reste à zéro', 0, $counts['helpful'] ?? 0);
        $test->same('total tous types confondus', 2, $browser->postLikeCount($reactionPostId));

        $mine = $reactions->mineForPosts([$reactionPostId], $authorId)[(string) $reactionPostId] ?? [];
        sort($mine);
        $test->same('les deux réactions sont mémorisées', ['like', 'thanks'], $mine);

        $engagement->toggleReaction($authorId, $reactionPost, 'thanks');
        $test->same('retirer « Merci » laisse « J’aime »', ['like' => 1], $browser->postReactionCounts($reactionPostId));
        $test->same(
            'retirer « Merci » ne reprend pas le point du « J’aime »',
            $reputationBefore + 1,
            (int) $users->findByUsername($bName)?->reputation,
        );

        $engagement->toggleReaction($authorId, $reactionPost, 'like');
        $test->same('plus aucune réaction', [], $browser->postReactionCounts($reactionPostId));
        $test->same('réputation revenue au départ', $reputationBefore, (int) $users->findByUsername($bName)?->reputation);

        $test->throws(
            'se récompenser soi-même est refusé',
            ForbiddenException::class,
            fn () => $engagement->toggleReaction($authorId, $thread['items'][0], 'like'),
        );

        $test->throws(
            'réaction inconnue refusée',
            ForbiddenException::class,
            fn () => $engagement->toggleReaction($authorId, $reactionPost, 'wow'),
        );

        // Retrouve un sujet précis dans une liste paginée.
        $sujetDansListe = static function (array $liste, int $topicId): array {
            foreach ($liste['items'] as $row) {
                if ((int) $row['id'] === $topicId) {
                    return $row;
                }
            }

            return ['has_unread' => -1];
        };

        // --- Suivi de lecture --------------------------------------------------
        // Sujet dédié : le marquage modifie l'état de lecture et le nombre de
        // messages, ce qui fausserait le reste du parcours.
        $lectureId = $forum->createTopic($authorId, $presentationsId, 'Sujet de lecture ' . bin2hex(random_bytes(3)), 'Premier message.');
        $topicsCreated[] = $lectureId;
        $lecture = $browser->topicById($lectureId);

        $test->same(
            'son propre sujet est déjà lu par son auteur',
            0,
            (int) $sujetDansListe($browser->forumTopics($presentations, 1, $authorId), $lectureId)['has_unread'],
        );

        $test->same(
            'sujet jamais ouvert : non lu pour les autres',
            1,
            (int) $sujetDansListe($browser->forumTopics($presentations, 1, $replierId), $lectureId)['has_unread'],
        );

        $test->assert(
            'un premier message non lu est désigné',
            $browser->topic($lecture, 1, $replierId)['first_unread_id'] !== null,
        );

        // La consultation vaut lecture.
        $test->same(
            'sujet consulté : plus rien de neuf',
            0,
            (int) $sujetDansListe($browser->forumTopics($presentations, 1, $replierId), $lectureId)['has_unread'],
        );

        $test->same(
            'plus de premier non lu à désigner',
            null,
            $browser->topic($lecture, 1, $replierId)['first_unread_id'],
        );

        // Une nouvelle réponse le remet en non lu pour les autres, pas pour son auteur.
        $forum->reply($authorId, $aName, $browser->topicById($lectureId), 'Encore un message.');

        $test->same(
            'nouvelle réponse : non lu pour les autres',
            1,
            (int) $sujetDansListe($browser->forumTopics($presentations, 1, $replierId), $lectureId)['has_unread'],
        );

        $test->same(
            'sa propre réponse ne rend pas le sujet non lu',
            0,
            (int) $sujetDansListe($browser->forumTopics($presentations, 1, $authorId), $lectureId)['has_unread'],
        );

        $test->assert(
            'compteur de non-lus par forum',
            ($reads->unreadCountByForum($replierId)[$presentationsId] ?? 0) >= 1,
        );

        // --- Meilleure réponse -------------------------------------------------
        $sujetSolution = $browser->topicById($lectureId);
        $reponseId = $forum->reply($replierId, $bName, $sujetSolution, 'Voici la solution.');
        $reponse = $browser->postById($reponseId);
        $premier = $browser->postById((int) $browser->topic($sujetSolution, 1, $authorId)['items'][0]['id']);

        // Le cas le plus tentant : l'auteur de la réponse se décernant lui-même
        // la distinction et ses points.
        $test->throws(
            'l’auteur de la réponse ne se décerne pas la solution',
            ForbiddenException::class,
            fn () => $engagement->toggleSolution($replierId, $browser->topicById($lectureId), $reponse),
        );

        $test->throws(
            'le message d’ouverture ne peut pas être la solution',
            ForbiddenException::class,
            fn () => $engagement->toggleSolution($authorId, $browser->topicById($lectureId), $premier),
        );

        $scoreAvant = (int) $users->findByUsername($bName)?->reputation;

        $test->assert(
            'l’auteur du sujet désigne la solution',
            $engagement->toggleSolution($authorId, $browser->topicById($lectureId), $reponse),
        );

        $test->same(
            'la solution est enregistrée sur le sujet',
            $reponseId,
            (int) $browser->topicById($lectureId)['solution_post_id'],
        );

        $test->same(
            'la solution rapporte plus qu’une réaction',
            $scoreAvant + 5,
            (int) $users->findByUsername($bName)?->reputation,
        );

        $test->assert(
            'la distinction se retire',
            !$engagement->toggleSolution($authorId, $browser->topicById($lectureId), $reponse),
        );

        $test->same(
            'les points de solution sont repris',
            $scoreAvant,
            (int) $users->findByUsername($bName)?->reputation,
        );

        // --- Badges et promotion -----------------------------------------------
        $beneficiaire = (int) $users->findByUsername($bName)?->id;

        $badgeService->evaluate($beneficiaire);
        $listeBadges = array_column($badgeService->forUser($beneficiaire), 'slug');
        $test->assert('le badge de bienvenue est acquis', in_array('newcomer', $listeBadges, true));
        $test->assert('un badge hors de portée n’est pas donné', !in_array('veteran', $listeBadges, true));

        $avant = count($badgeService->forUser($beneficiaire));
        $badgeService->evaluate($beneficiaire);
        $test->same('l’évaluation est rejouable sans doublon', $avant, count($badgeService->forUser($beneficiaire)));

        // La promotion demande réputation ET ancienneté : un compte du jour ne
        // franchit aucun palier, même avec des points.
        $test->same(
            'pas de promotion sans ancienneté',
            null,
            $promotions->evaluate($beneficiaire),
        );

        // --- Registre de réputation -------------------------------------------
        // Le score n'est plus un compteur aveugle : il se recalcule depuis les
        // mouvements, et se reprend quand ce qui le justifiait disparaît.
        $postId = (int) $reactionPost['id'];
        $beneficiaireId = (int) $users->findByUsername($bName)?->id;

        $test->same('« utile » vaut plus qu’un simple accord', 2, $reputation->weightOf('helpful'));
        $test->same('« j’aime » vaut un point', 1, $reputation->weightOf('like'));

        $engagement->toggleReaction($authorId, $reactionPost, 'helpful');
        $test->same(
            'la réaction « utile » rapporte son poids',
            $reputationBefore + 2,
            (int) $users->findByUsername($bName)?->reputation,
        );

        $test->same(
            'le registre et le compteur concordent',
            (int) $users->findByUsername($bName)?->reputation,
            $reputationEvents->totalFor($beneficiaireId),
        );

        $detail = $reputation->summaryFor($beneficiaireId);
        $test->same('le score s’explique par motif', 'forum.reaction', (string) ($detail['breakdown'][0]['reason'] ?? ''));

        // Le point sensible : supprimer un message doit reprendre ses points.
        // Le test crée son propre message pour ne pas amputer le fil dont la
        // suite du parcours a besoin.
        $jetableId = $forum->reply($replierId, $bName, $browser->topicById((int) $topic['id']), 'Message éphémère.');
        $jetable = $browser->postById($jetableId);

        $engagement->toggleReaction($authorId, $jetable, 'like');
        $avantSuppression = (int) $users->findByUsername($bName)?->reputation;

        $forum->deletePost($browser->topicById((int) $topic['id']), $jetable, $authorId);

        $test->same(
            'la suppression du message reprend ses points',
            $avantSuppression - 1,
            (int) $users->findByUsername($bName)?->reputation,
        );

        $test->same(
            'aucun mouvement orphelin ne subsiste',
            0,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `reputation_events`
                 WHERE `subject_type` = :t AND `subject_id` = :id',
                ['t' => 'forum_post', 'id' => $jetableId],
            ),
        );

        $test->same(
            'le score reste cohérent après recalcul',
            (int) $users->findByUsername($bName)?->reputation,
            $reputation->refresh($beneficiaireId),
        );

        // On rend le fil à son état d'origine pour la suite du parcours.
        $engagement->toggleReaction($authorId, $reactionPost, 'helpful');

        // --- Abonnement -------------------------------------------------------
        $test->assert('abonnement souscrit', $engagement->toggleSubscription($authorId, $topicId));
        $test->assert('abonnement visible', $engagement->toggleSubscription($authorId, $topicId) === false);

        // --- Pièces jointes ------------------------------------------------------
        $attachmentFilename = bin2hex(random_bytes(16)) . '.webp';
        $attachmentPath = $attachmentsDir . '/' . $attachmentFilename;
        file_put_contents($attachmentPath, 'fausse image');

        $attachmentsRepository = new ForumAttachmentRepository($connection);
        $attachmentsRepository->create($authorId, [
            'filename' => $attachmentFilename,
            'mime' => 'image/webp',
            'size_bytes' => 11,
            'width' => 1,
            'height' => 1,
        ], 'photo.webp');

        $test->assert('pièce servie depuis le disque', $attachments->pathFor($attachmentFilename) !== null);
        $test->same('chemin arbitraire refusé', null, $attachments->pathFor('../../etc/passwd'));
        $test->same('mauvais format de nom refusé', null, $attachments->pathFor('photo.jpg'));

        $imagePostId = $forum->reply(
            $authorId,
            $author->username,
            $topic,
            'Une image : ![' . $attachmentFilename . '](/uploads/forum/' . $attachmentFilename . ')',
        );
        $test->same(
            'pièce rattachée à la publication',
            1,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `forum_attachments`
                 WHERE `post_id` = :post_id AND `user_id` = :user_id',
                ['post_id' => $imagePostId, 'user_id' => $authorId],
            ),
        );

        $forum->deletePost($browser->topicById($topicId), $browser->postById($imagePostId), $authorId);
        $test->assert('fichier supprimé avec le message', !is_file($attachmentPath));

        // --- Édition ----------------------------------------------------------
        $firstPost = $thread['items'][0];
        $forum->editPost($firstPost, 'Version corrigée avec un @' . $bName . ' dedans.', $authorId);

        $edited = $browser->postById((int) $firstPost['id']);
        $test->same('contenu édité', 'Version corrigée avec un @' . $bName . ' dedans.', $edited['content']);
        $test->same('marqueur d\'édition posé', 1, (int) $edited['is_edited']);

        $test->assert('auteur peut éditer son message', $browser->canEditPost($edited, $authorId));
        $test->assert('autre membre ne peut pas éditer', !$browser->canEditPost($edited, $replierId));

        // --- Modération --------------------------------------------------------
        $moderation->setPinned($topicId, true, $authorId);
        $moderation->setLocked($topicId, true, $authorId);

        $locked = $browser->topicById($topicId);
        $test->same('sujet épinglé', 1, (int) $locked['is_pinned']);
        $test->same('sujet verrouillé', 1, (int) $locked['is_locked']);

        $test->throws(
            'réponse refusée sur un sujet verrouillé',
            ForbiddenException::class,
            fn () => $forum->reply($replierId, $replier->username, $locked, 'Encore une réponse.'),
        );

        $aideId = (int) $browser->forumBySlug('aide')['id'];
        $moderation->move($locked, $aideId, $authorId);

        $moved = $browser->topicById($topicId);
        $test->same('sujet déplacé', $aideId, (int) $moved['forum_id']);

        // --- Suppression ---------------------------------------------------------
        $forum->deletePost($moved, $browser->postById($postId), $authorId);

        $afterDelete = $browser->topicById($topicId);
        $test->same('un message supprimé', 1, (int) $afterDelete['post_count']);

        $forum->deletePost($afterDelete, $browser->postById((int) $firstPost['id']), $authorId);

        $test->throws(
            'supprimer le premier message supprime le sujet',
            NotFoundException::class,
            fn () => $browser->topicById($topicId),
        );
    } finally {
        $cleanup();
    }
};
