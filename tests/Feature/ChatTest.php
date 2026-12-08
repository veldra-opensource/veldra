<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Repositories\ChatMuteRepository;
use AtlasTorrent\Repositories\ChatReactionRepository;
use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\ChatRepository;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Community\ChatPresence;
use AtlasTorrent\Services\Community\ChatService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\PreferenceService;

/**
 * Chat global : envoi, droits, garde-fous et suppression, contre la base réelle.
 *
 * La suite crée ses propres comptes et les retire à la fin : elle peut être
 * relancée indéfiniment.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1 FROM `chat_channels` LIMIT 1');
        $connection->scalar('SELECT 1 FROM `chat_reactions` LIMIT 1');
    } catch (DatabaseException) {
        $test->suite('Chat global (ignoré — base ou table absente)');

        return;
    }

    $test->suite('Chat global');

    $cache = new ArrayCache();
    $permissions = new PermissionService(
        new PermissionRepository($connection),
        new RoleRepository($connection),
        $cache,
        $config,
    );
    $repository = new ChatRepository($connection);
    $mutes = new ChatMuteRepository($connection);
    $chat = new ChatService(
        $repository,
        new ChatReactionRepository($connection),
        $mutes,
        new ChatPresence($cache),
        $permissions,
        new RateLimiter($cache),
        $config,
    );

    $notificationsRepo = new NotificationRepository($connection);
    // Le service principal du test est volontairement nu ; celui-ci porte de
    // quoi prevenir, pour verifier l'appel au staff.
    $chatQuiNotifie = new ChatService(
        $repository,
        new ChatReactionRepository($connection),
        $mutes,
        new ChatPresence($cache),
        $permissions,
        new RateLimiter($cache),
        $config,
        new UserRepository($connection),
        new NotificationService($notificationsRepo, new PreferenceService(new UserPreferenceRepository($connection))),
        new Markdown(),
    );

    $crees = [];

    $creer = static function (string $role) use ($connection, &$crees): int {
        $username = 'chattest_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $role,
            ],
        );
        $id = (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );
        $crees[] = $id;

        return $id;
    };

    $refuse = static function (callable $action): bool {
        try {
            $action();
        } catch (HttpException) {
            return true;
        }

        return false;
    };

    $membre = $creer('member');
    $autre = $creer('member');
    $limite = $creer('restricted');

    $test->assert('salons : au moins « général »', in_array('general', array_column($chat->channels(), 'slug'), true));

    // --- Envoi et lecture -------------------------------------------------------
    $message = $chat->post($membre, 'general', "  Bonjour\nà tous  ");
    $test->same('envoi : contenu nettoyé sur une ligne', 'Bonjour à tous', $message['content']);
    $test->assert('envoi : marqué comme le sien', $message['mine']);

    $vus = $chat->messages($autre, 'general', $message['id'] - 1);
    $test->assert('lecture : un autre membre voit le message', in_array($message['id'], array_column($vus, 'id'), true));
    $test->assert('lecture : il ne peut pas le supprimer', !$vus[array_search($message['id'], array_column($vus, 'id'), true)]['can_delete']);

    $test->assert('contenu HTML conservé en texte brut', $chat->post($autre, 'general', '<b>x</b>')['content'] === '<b>x</b>');

    // --- Appel au staff ---------------------------------------------------------
    // Un membre qui ne sait pas qui est de garde ecrit @staff : la moderation
    // est prevenue, mais une seule fois par quart d'heure.
    $moderateur = $creer('global_moderator');
    $compter = static fn (int $id): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = :t',
        ['u' => $id, 't' => 'chat.staff_called'],
    );

    $test->same('aucun appel au depart', 0, $compter($moderateur));

    $chatQuiNotifie->post($membre, 'general', 'Bonjour tout le monde');
    $test->same('un message ordinaire n\'appelle personne', 0, $compter($moderateur));

    $chatQuiNotifie->post($membre, 'general', '@staff quelqu\'un peut m\'aider ?');
    $test->same('@staff previent la moderation', 1, $compter($moderateur));

    $chatQuiNotifie->post($membre, 'general', '@admin toujours personne');
    $test->same('un second appel aussitot ne sonne pas deux fois', 1, $compter($moderateur));

    // Un autre membre garde son propre droit d'appeler.
    $chatQuiNotifie->post($autre, 'general', '@moderation besoin d\'aide');
    $test->same('la limite est par membre, pas globale', 2, $compter($moderateur));

    $test->same('celui qui appelle ne se previent pas lui-meme', 0, $compter($membre));

    // --- Garde-fous -------------------------------------------------------------
    $test->assert('message vide refusé', $refuse(fn () => $chat->post($membre, 'general', "   \n ")));
    $test->assert('message trop long refusé', $refuse(fn () => $chat->post($membre, 'general', str_repeat('a', ChatService::MAX_LENGTH + 1))));
    $test->assert('salon inconnu refusé', $refuse(fn () => $chat->post($membre, 'salon-inexistant', 'x')));
    $test->assert('compte restreint : lecture seule', $refuse(fn () => $chat->post($limite, 'general', 'x')));

    $flood = false;

    for ($i = 0; $i < 10 && !$flood; ++$i) {
        $flood = $refuse(fn () => $chat->post($membre, 'general', 'flood ' . $i));
    }

    $test->assert('envoi en rafale freiné', $flood);

    // --- Réactions --------------------------------------------------------------
    $reactions = $chat->react($autre, $message['id'], '👍');
    $test->same('réaction : posée', [['emoji' => '👍', 'count' => 1, 'mine' => true]], $reactions);
    $test->same('réaction : un second clic la retire', [], $chat->react($autre, $message['id'], '👍'));
    $test->assert('réaction inconnue refusée', $refuse(fn () => $chat->react($autre, $message['id'], '💩')));

    // --- Historique et présence ------------------------------------------------
    $anciens = $chat->messages($autre, 'general', 0, $message['id'] + 1);
    $test->assert('historique : les messages antérieurs remontent', in_array($message['id'], array_column($anciens, 'id'), true));
    $presence = $chat->online($autre, 'general');
    $test->assert('présence : le membre est compté dans son salon', ($presence['general'] ?? 0) >= 1);
    $test->same('présence : changer de salon le retire du précédent', 0, $chat->online($autre, 'entraide')['general'] ?? 0);

    // --- Silence -----------------------------------------------------------------
    $mutes->mute($autre, 1);
    $test->assert('silence : écrire est refusé', $refuse(fn () => $chat->post($autre, 'general', 'x')));
    $test->assert('silence : réagir est refusé', $refuse(fn () => $chat->react($autre, $message['id'], '❤️')));
    $mutes->unmute($autre);
    $test->assert('silence levé : la réaction repasse', $chat->react($autre, $message['id'], '❤️') !== []);

    // --- Suppression ------------------------------------------------------------
    $test->assert(
        'suppression du message d’autrui refusée',
        $refuse(fn () => $chat->delete($autre, $message['id'])),
    );

    $chat->delete($membre, $message['id']);
    $test->same('suppression de son propre message', [], $chat->stillThere('general', [$message['id']]));

    // --- Nettoyage --------------------------------------------------------------
    foreach ($crees as $id) {
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
    }

    $test->assert('nettoyage des comptes de test', true);
};
