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
use AtlasTorrent\Repositories\MessageAttachmentRepository;
use AtlasTorrent\Repositories\MessageConversationRepository;
use AtlasTorrent\Repositories\MessageMemberRepository;
use AtlasTorrent\Repositories\MessageRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Messages\ConversationAccess;
use AtlasTorrent\Services\Messages\ConversationMembershipService;
use AtlasTorrent\Services\Messages\MessageAttachmentService;
use AtlasTorrent\Services\Messages\MessageInboxService;
use AtlasTorrent\Services\Messages\MessageService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Parcours de la messagerie privée contre la base réelle.
 *
 * Couvre les échanges à deux, la correction des messages (qui remplace la
 * suppression), et la vie d'un groupe : ajout, retrait, renommage, transfert
 * de gestion, départ. Tout ce qui est créé est détruit à la fin.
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
        $test->suite('Messagerie (ignoré — base injoignable)');

        return;
    }

    $test->suite('Messagerie');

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

    $attachmentsDir = sys_get_temp_dir() . '/atlas-message-attachments-test';
    @mkdir($attachmentsDir, 0700, true);

    $conversations = new MessageConversationRepository($connection);
    $members = new MessageMemberRepository($connection);
    $messageRepo = new MessageRepository($connection);
    $notifications = new NotificationRepository($connection);
    $preferences = new \AtlasTorrent\Services\PreferenceService(
        new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
    );
    $notifier = new NotificationService($notifications, $preferences);

    $attachments = new MessageAttachmentService(
        new MessageAttachmentRepository($connection),
        new \AtlasTorrent\Core\Media\ImageOptimizer($attachmentsDir, (array) $config->get('site.uploads.messages', [])),
        $config,
        $attachmentsDir,
    );

    $access = new ConversationAccess($conversations, $members);

    $blockRepo = new \AtlasTorrent\Repositories\UserBlockRepository($connection);
    $blocks = new \AtlasTorrent\Services\BlockService($blockRepo, $users, $preferences);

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
        new \AtlasTorrent\Repositories\ModuleBanRepository($connection),
    );

    $inbox = new MessageInboxService($config, $access, $members, $messageRepo);

    $membership = new ConversationMembershipService(
        $connection,
        $access,
        $conversations,
        $members,
        $messageRepo,
        $attachments,
        $notifications,
        $notifier,
        $users,
        $blocks,
    );

    $password = 'une-phrase-de-passe-solide';

    $names = [];
    $ids = [];

    foreach (['a', 'b', 'c', 'd'] as $suffix) {
        $name = 'msg_' . $suffix . '_' . bin2hex(random_bytes(3));
        $auth->register($name, $password);
        $names[$suffix] = $name;
        $ids[$suffix] = (int) $users->findByUsername($name)?->id;
    }

    [$authorId, $partnerId, $thirdId, $strangerId] = [$ids['a'], $ids['b'], $ids['c'], $ids['d']];

    $cleanup = static function () use ($connection, $ids, $attachmentsDir): void {
        $list = array_values($ids);
        $placeholders = implode(', ', array_map(static fn (int $i): string => ':u' . $i, array_keys($list)));
        $bindings = [];

        foreach ($list as $index => $id) {
            $bindings['u' . $index] = $id;
        }

        $connection->execute(
            'DELETE m FROM `messages` m
             JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id`
             WHERE cm.`user_id` IN (' . $placeholders . ')',
            $bindings,
        );
        $connection->execute(
            'DELETE FROM `conversations`
             WHERE `id` IN (
                 SELECT `conversation_id` FROM `conversation_members` WHERE `user_id` IN (' . $placeholders . ')
             )',
            $bindings,
        );
        $connection->execute('DELETE FROM `users` WHERE `id` IN (' . $placeholders . ')', $bindings);

        foreach (glob($attachmentsDir . '/*.webp') ?: [] as $file) {
            @unlink($file);
        }
    };

    try {
        // --- Échange à deux --------------------------------------------------
        $test->throws(
            's’écrire à soi-même est refusé',
            ForbiddenException::class,
            fn () => $messages->start($authorId, [$authorId], 'Test', 'Contenu.'),
        );

        $resolved = $messages->resolveRecipients([$names['b'], 'personne_n_existe_pas']);
        $test->same('pseudo connu résolu', [$partnerId], $resolved['ids']);
        $test->same('pseudo inconnu signalé', ['personne_n_existe_pas'], $resolved['unknown']);

        $directId = $messages->start($authorId, [$partnerId], 'Bonjour !', 'Un **premier** message.');
        $test->assert('conversation créée', $directId > 0);
        $test->same('type privé', 'direct', (string) $conversations->find($directId)['type']);

        $test->same('destinataire a un non lu', 1, $inbox->unreadCount($partnerId));

        // --- Notification à l'ouverture (échange à deux) ----------------------
        $test->same('le destinataire est notifié', 1, $notifier->unreadCount($partnerId));
        $test->same('l’expéditeur ne se notifie pas lui-même', 0, $notifier->unreadCount($authorId));

        $recue = $notifier->recent($partnerId, 1)[0] ?? [];
        $test->same('type « message privé »', 'message', (string) ($recue['type'] ?? ''));
        $test->assert('le titre nomme l’expéditeur', str_contains((string) ($recue['title'] ?? ''), $names['a']));
        $test->same('le lien mène à la conversation', '/messages/' . $directId, (string) ($recue['url'] ?? ''));
        // La cloche affiche le pseudo de l'auteur : c'est la jointure sur
        // actor_id qui le fournit, on vérifie donc les deux.
        $test->same('la cloche connaît l’auteur', $names['a'], (string) ($recue['actor_name'] ?? ''));
        $test->same(
            'l’auteur est bien enregistré en base',
            $authorId,
            (int) $connection->scalar(
                'SELECT `actor_id` FROM `notifications` WHERE `id` = :id',
                ['id' => (int) $recue['id']],
            ),
        );

        // --- Notification à la réponse ----------------------------------------
        $messages->reply($directId, $partnerId, 'Une réponse.');
        $test->same('la réponse notifie en retour', 1, $notifier->unreadCount($authorId));
        $test->same('le répondant reste à son compte', 1, $notifier->unreadCount($partnerId));

        // --- Une conversation privée ne se quitte pas ---------------------------
        // Elle s'archive : quitter n'aurait de sens que dans un groupe, et
        // supprimerait l'historique partagé avec le correspondant.
        $test->throws(
            'quitter un échange privé est refusé',
            ForbiddenException::class,
            fn () => $membership->leave($directId, $authorId),
        );

        $test->same(
            'le refus laisse le membre en place',
            2,
            count($membership->members($directId, $authorId)),
        );

        $membership->archive($directId, $authorId);
        $test->same('l’archivage retire bien la conversation de la boîte', 0, $inbox->inbox($authorId, 1, 1)['direct']['total']);
        $membership->unarchive($directId, $authorId);

        $lists = $inbox->inbox($authorId, 1, 1);
        $test->same('rangée dans les conversations privées', 1, $lists['direct']['total']);
        $test->same('aucun groupe pour l’instant', 0, $lists['group']['total']);

        // --- Correction d'un message ------------------------------------------
        $thread = $inbox->thread($directId, $authorId, 1);
        $firstId = (int) $thread['items'][0]['id'];

        $test->assert('message non marqué comme modifié', !$thread['items'][0]['is_edited']);
        $test->assert('l’auteur peut corriger son message', $thread['items'][0]['can_edit']);

        $test->assert(
            'suppression de message absente de l’API',
            !method_exists($messages, 'deleteMessage'),
        );

        $messages->editMessage($directId, $firstId, $authorId, 'Un message **corrigé**.');

        $thread = $inbox->thread($directId, $authorId, 1);
        $test->assert('contenu remplacé', str_contains((string) $thread['items'][0]['content_rendered'], 'corrigé'));
        $test->assert('correction signalée', $thread['items'][0]['is_edited']);

        $test->throws(
            'corriger le message d’autrui est refusé',
            ForbiddenException::class,
            fn () => $messages->editMessage($directId, $firstId, $partnerId, 'Détourné.'),
        );

        $test->throws(
            'corriger un message inexistant',
            NotFoundException::class,
            fn () => $messages->editMessage($directId, 999999, $authorId, 'Rien.'),
        );

        $test->throws(
            'étranger à la conversation exclu',
            NotFoundException::class,
            fn () => $inbox->thread($directId, $strangerId, 1),
        );

        // --- Passage en groupe -------------------------------------------------
        $membership->addMember($directId, $authorId, $names['c']);

        $test->same('l’échange est devenu un groupe', 'group', (string) $conversations->find($directId)['type']);
        $test->same('trois participants', 3, count($membership->members($directId, $authorId)));
        $test->assert('celui qui invite devient gestionnaire', $access->isOwner($directId, $authorId));
        $test->assert('l’invité n’est pas gestionnaire', !$access->isOwner($directId, $thirdId));

        $test->assert(
            'l’invité est notifié de son ajout',
            $notifier->unreadCount($thirdId) >= 1,
        );

        $ajout = $notifier->recent($thirdId, 1)[0] ?? [];
        $test->assert(
            'la notification d’ajout nomme celui qui invite',
            str_contains((string) ($ajout['title'] ?? ''), $names['a']),
        );

        $lists = $inbox->inbox($authorId, 1, 1);
        $test->same('déplacé dans la colonne des groupes', 1, $lists['group']['total']);
        $test->same('plus rien dans les conversations privées', 0, $lists['direct']['total']);
        $test->same('effectif affiché', 3, (int) $lists['group']['items'][0]['member_count']);

        $thread = $inbox->thread($directId, $authorId, 1);
        $systemMessages = array_values(array_filter(
            $thread['items'],
            static fn (array $m): bool => $m['is_system'],
        ));

        $test->same('un message de service relate l’ajout', 1, count($systemMessages));
        $test->assert('le message de service nomme l’invité', str_contains((string) $systemMessages[0]['content'], $names['c']));
        $test->assert('un message de service n’est pas modifiable', !$systemMessages[0]['can_edit']);

        // Le site lit le fil à rebours : le plus récent (ici l'ajout) en haut.
        $recent = $inbox->thread($directId, $authorId, 1, newestFirst: true);
        $test->assert('le plus récent est en haut côté site', $recent['items'][0]['is_system']);
        $test->same(
            'ordre exactement inversé',
            array_reverse(array_column($thread['items'], 'id')),
            array_column($recent['items'], 'id'),
        );

        $test->throws(
            'un message de service ne se corrige pas',
            ForbiddenException::class,
            fn () => $messages->editMessage($directId, (int) $systemMessages[0]['id'], $authorId, 'Réécrit.'),
        );

        $test->throws(
            'ajouter un membre déjà présent est refusé',
            ForbiddenException::class,
            fn () => $membership->addMember($directId, $authorId, $names['c']),
        );

        $test->throws(
            'ajouter un pseudo inconnu est refusé',
            NotFoundException::class,
            fn () => $membership->addMember($directId, $authorId, 'personne_n_existe_pas'),
        );

        // --- Droits de gestion --------------------------------------------------
        $test->throws(
            'un simple membre ne retire personne',
            ForbiddenException::class,
            fn () => $membership->removeMember($directId, $thirdId, $partnerId),
        );

        $test->throws(
            'un simple membre ne renomme pas le groupe',
            ForbiddenException::class,
            fn () => $membership->rename($directId, $thirdId, 'Détourné'),
        );

        $test->throws(
            'le gestionnaire ne se retire pas lui-même',
            ForbiddenException::class,
            fn () => $membership->removeMember($directId, $authorId, $authorId),
        );

        $membership->rename($directId, $authorId, 'Notre groupe');
        $test->same('groupe renommé', 'Notre groupe', (string) $conversations->find($directId)['subject']);

        // Tout membre peut inviter : une conversation n'est pas un espace administré.
        $membership->addMember($directId, $thirdId, $names['d']);
        $test->same('un membre peut inviter', 4, count($membership->members($directId, $authorId)));

        $membership->removeMember($directId, $authorId, $strangerId);
        $test->same('le gestionnaire peut retirer', 3, count($membership->members($directId, $authorId)));

        // --- Transfert de gestion ------------------------------------------------
        $membership->transferOwnership($directId, $authorId, $partnerId);
        $test->assert('nouveau gestionnaire désigné', $access->isOwner($directId, $partnerId));
        $test->assert('ancien gestionnaire redevenu membre', !$access->isOwner($directId, $authorId));

        // --- Départ ---------------------------------------------------------------
        $membership->leave($directId, $partnerId);
        $test->assert('la gestion passe au membre restant le plus ancien', $access->isOwner($directId, $authorId));
        $test->same('deux participants restants', 2, count($membership->members($directId, $authorId)));

        $test->throws(
            'départ déjà effectué refusé',
            NotFoundException::class,
            fn () => $membership->leave($directId, $partnerId),
        );

        // --- Archivage --------------------------------------------------------------
        $membership->archive($directId, $authorId);
        $test->same('groupe retiré de la boîte', 0, $inbox->inbox($authorId, 1, 1)['group']['total']);
        $test->same('groupe présent dans les archives', 1, $inbox->archived($authorId, 1, 1)['group']['total']);

        $messages->reply($directId, $thirdId, 'Un message qui doit réapparaître.');
        $test->same('un message non lu désarchive', 1, $inbox->inbox($authorId, 1, 1)['group']['total']);

        // --- Purge au dernier départ ---------------------------------------------
        $membership->leave($directId, $authorId);
        $membership->leave($directId, $thirdId);

        $test->throws(
            'dernier départ : conversation purgée',
            NotFoundException::class,
            fn () => $inbox->thread($directId, $thirdId, 1),
        );

        // --- Groupe créé d'emblée et notifications associées ---------------------
        $notifier->markAllRead($authorId);
        $notifier->markAllRead($partnerId);
        $notifier->markAllRead($thirdId);

        $groupId = $messages->start($authorId, [$partnerId, $thirdId], 'Projet', 'Bonjour à tous.');

        $test->same('groupe dès la création', 'group', (string) $conversations->find($groupId)['type']);
        $test->assert('le créateur en est gestionnaire', $access->isOwner($groupId, $authorId));
        $test->same('trois membres', 3, count($membership->members($groupId, $authorId)));

        // Chaque destinataire d'un groupe doit être notifié, pas seulement le
        // premier : c'est la boucle sur les membres qui le garantit.
        $test->same('chaque destinataire du groupe est notifié', 1, $notifier->unreadCount($partnerId));
        $test->same('le second destinataire aussi', 1, $notifier->unreadCount($thirdId));
        $test->same('le créateur du groupe n’est pas notifié', 0, $notifier->unreadCount($authorId));
        $test->same('les deux ont un message non lu', 1, $inbox->unreadCount($partnerId));

        // Une réponse dans un groupe notifie tous les autres membres.
        $messages->reply($groupId, $thirdId, 'Bien reçu.');

        $test->same('la réponse de groupe notifie le créateur', 1, $notifier->unreadCount($authorId));
        $test->same('le répondant n’est pas notifié', 1, $notifier->unreadCount($thirdId));

        // Regroupement : deux messages dans la même conversation ne produisent
        // qu'une entrée. Sans cela, un groupe actif noierait la cloche.
        $test->same(
            'une seule entrée malgré deux messages',
            1,
            $notifier->unreadCount($partnerId),
        );

        $test->same(
            'le cumul est compté',
            2,
            (int) $connection->scalar(
                'SELECT `occurrences` FROM `notifications`
                 WHERE `user_id` = :u AND `is_read` = 0 AND `subject_type` = "conversation"
                 ORDER BY `id` DESC LIMIT 1',
                ['u' => $partnerId],
            ),
        );

        // Une fois lue, la suivante repart à un.
        $notifier->markAllRead($partnerId);
        $messages->reply($groupId, $thirdId, 'Un message de plus.');

        $test->same(
            'après lecture, le compteur repart à un',
            1,
            (int) $connection->scalar(
                'SELECT `occurrences` FROM `notifications`
                 WHERE `user_id` = :u AND `is_read` = 0 ORDER BY `id` DESC LIMIT 1',
                ['u' => $partnerId],
            ),
        );

        // --- Blocage ------------------------------------------------------------
        // Unilatéral, mais réciproque dans ses effets : sinon la personne
        // écartée garderait un moyen d'atteindre celle qui l'a bloquée.
        $blocks->block($partnerId, $names['d']);

        $test->assert('le blocage est enregistré', $blocks->isBlocked($partnerId, $strangerId));

        $test->throws(
            'le bloqué ne peut plus écrire',
            ForbiddenException::class,
            fn () => $messages->start($strangerId, [$partnerId], 'Test', 'Bonjour.'),
        );

        $test->throws(
            'et celui qui bloque non plus',
            ForbiddenException::class,
            fn () => $messages->start($partnerId, [$strangerId], 'Test', 'Bonjour.'),
        );

        $test->throws(
            'se bloquer soi-même est refusé',
            ForbiddenException::class,
            fn () => $blocks->block($partnerId, $names['b']),
        );

        $test->same('la liste des blocages est consultable', 1, count($blocks->listFor($partnerId)));

        $blocks->unblock($partnerId, $strangerId);
        $test->assert('le déblocage rétablit l’échange', !$blocks->isBlocked($partnerId, $strangerId));

        $test->assert(
            'un message repasse après déblocage',
            $messages->start($strangerId, [$partnerId], 'Test', 'Bonjour.') > 0,
        );

        $test->assert('aperçu Markdown rendu', str_contains($messages->preview('**gras**'), '<strong>'));
    } finally {
        $cleanup();
    }
};
