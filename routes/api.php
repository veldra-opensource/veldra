<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\AppAuthorizationController;
use AtlasTorrent\Controllers\Api\TorznabController;
use AtlasTorrent\Controllers\Api\OpenRequestsController;
use AtlasTorrent\Controllers\Api\TorrentSubmissionController;
use AtlasTorrent\Controllers\Api\TorrentVersionsController;
use AtlasTorrent\Controllers\Api\TmdbSearchController;
use AtlasTorrent\Controllers\Api\V1Controller;
use AtlasTorrent\Core\Routing\Router;
use AtlasTorrent\Controllers\Api\Mobile\MobileAdminController;
use AtlasTorrent\Controllers\Api\Mobile\MobileWebLoginController;
use AtlasTorrent\Controllers\Api\Mobile\MobileAuthController;
use AtlasTorrent\Controllers\Api\Mobile\MobileBugReportController;
use AtlasTorrent\Controllers\Api\Mobile\MobileCatalogController;
use AtlasTorrent\Controllers\Api\Mobile\MobileChatController;
use AtlasTorrent\Controllers\Api\Mobile\MobileForumController;
use AtlasTorrent\Controllers\Api\Mobile\MobileGameController;
use AtlasTorrent\Controllers\Api\Mobile\MobileHitAndRunController;
use AtlasTorrent\Controllers\Api\Mobile\MobileMessageController;
use AtlasTorrent\Controllers\Api\Mobile\MobileModerationController;
use AtlasTorrent\Controllers\Api\Mobile\MobileNotificationController;
use AtlasTorrent\Controllers\Api\Mobile\MobileReportController;
use AtlasTorrent\Controllers\Api\Mobile\MobileRewardController;
use AtlasTorrent\Middleware\AuthenticateApiToken;
use AtlasTorrent\Middleware\AuthenticateMobileSession;

/**
 * Routes de l'API REST, versionnée (FEATURES.md).
 *
 * Le préfixe /api/internal est réservé à la communication serveur à serveur
 * avec Veldra Tracker : il s'authentifie par clé privée et non par session.
 *
 * @var Router $router
 */

// Authentification par jeton personnel, jamais par session : une API qui
// accepterait le cookie du navigateur serait actionnable depuis un autre site.
$router->group(
    ['prefix' => '/api/v1', 'middleware' => [AuthenticateApiToken::class]],
    static function (Router $router): void {
        $router->get('/moi', [V1Controller::class, 'me'])->setName('api.v1.me');

        // Veldra Upload : code à usage unique pour ouvrir le site dans sa
        // fenêtre (portée `site`, voir AppSiteLoginService).
        $router->post('/application/session-site', [AppAuthorizationController::class, 'siteCode'])->setName('api.v1.app-site');

        $router->get('/derniers', [V1Controller::class, 'latest'])->setName('api.v1.latest');
        $router->get('/categories', [V1Controller::class, 'categories'])->setName('api.v1.categories');

        $router->get('/torrents', [V1Controller::class, 'torrents'])->setName('api.v1.torrents');
        $router->get('/demandes', [OpenRequestsController::class, 'index'])->setName('api.v1.requests');
        $router->get('/torrents/existants', [TorrentVersionsController::class, 'index'])->setName('api.v1.torrents.existing');
        $router->get('/tmdb/recherche', [TmdbSearchController::class, 'index'])->setName('api.v1.tmdb.search');
        $router->post('/torrents/en-attente', [TorrentSubmissionController::class, 'storePending'])->setName('api.v1.torrents.pending');
        $router->post('/torrents', [TorrentSubmissionController::class, 'store'])->setName('api.v1.torrents.store');
        $router->get('/torrents/{id:\d+}', [V1Controller::class, 'torrent'])->setName('api.v1.torrent');

        // Le `.torrent` est servi avec la clé du porteur du jeton : c'est le
        // point d'entrée dont un client a réellement besoin.
        $router->get('/torrents/{id:\d+}/fichier', [V1Controller::class, 'download'])
            ->setName('api.v1.download');

        // Torznab : le point d'entrée qu'utilisent Radarr et Sonarr. Une seule
        // URL, le paramètre `t` décrit l'action (caps, search, movie, tvsearch).
        $router->get('/torznab', [TorznabController::class, 'index'])->setName('api.v1.torznab');
        // Prowlarr (Generic Torznab) ajoute lui-même `/api` à l'adresse saisie.
        $router->get('/torznab/api', [TorznabController::class, 'index'])->setName('api.v1.torznab.prowlarr');
        $router->get('/torznab/download', [TorznabController::class, 'download'])->setName('api.v1.torznab.download');
    },
);

// Échange du code « Se connecter avec Veldra » contre un jeton : sans jeton ni
// session, la preuve est le code à usage unique et le secret PKCE de
// l'application qui a lancé la demande (AppAuthorizationService).
$router->post('/api/v1/application/jeton', [AppAuthorizationController::class, 'exchange'])->setName('api.v1.app-token');

// Application mobile (docs/API_MOBILE.md). La connexion est le seul point
// d'entrée sans jeton : elle exige les trois facteurs, sous les mêmes limites
// que le formulaire du site. Tout le reste exige une session mobile, dont la
// portée `mobile` n'est jamais accordée à un jeton personnel.
$router->post('/api/mobile/v1/connexion', [MobileAuthController::class, 'login'])->setName('api.mobile.login');
$router->post('/api/mobile/v1/connexion/qr/apercu', [MobileAuthController::class, 'qrPreview'])->setName('api.mobile.login.qr.preview');
$router->post('/api/mobile/v1/connexion/qr', [MobileAuthController::class, 'qrLogin'])->setName('api.mobile.login.qr');

$router->group(
    ['prefix' => '/api/mobile/v1', 'middleware' => [AuthenticateMobileSession::class]],
    static function (Router $router): void {
        $router->get('/moi', [MobileAuthController::class, 'me'])->setName('api.mobile.me');
        $router->post('/deconnexion', [MobileAuthController::class, 'logout'])->setName('api.mobile.logout');
        $router->post('/connexion-web/approuver', [MobileWebLoginController::class, 'approve'])->setName('api.mobile.web-login.approve');
        $router->get('/sessions', [MobileAuthController::class, 'sessions'])->setName('api.mobile.sessions');
        $router->post('/sessions/{id:\d+}/revoquer', [MobileAuthController::class, 'revoke'])
            ->setName('api.mobile.sessions.revoke');

        $router->get('/chat/salons', [MobileChatController::class, 'channels'])->setName('api.mobile.chat.channels');
        $router->get('/chat/{channel:[a-z0-9-]+}/messages', [MobileChatController::class, 'messages'])
            ->setName('api.mobile.chat.messages');
        $router->post('/chat/{channel:[a-z0-9-]+}', [MobileChatController::class, 'send'])->setName('api.mobile.chat.send');
        $router->post('/chat/messages/{id:\d+}/reaction', [MobileChatController::class, 'react'])
            ->setName('api.mobile.chat.react');
        $router->post('/chat/messages/{id:\d+}/supprimer', [MobileChatController::class, 'destroy'])
            ->setName('api.mobile.chat.delete');
        $router->post('/chat/messages/{id:\d+}/signaler', [MobileChatController::class, 'report'])
            ->setName('api.mobile.chat.report');
        $router->post('/chat/membres/{userId:\d+}/silence', [MobileChatController::class, 'mute'])
            ->setName('api.mobile.chat.mute');
        $router->post('/chat/membres/{userId:\d+}/silence/lever', [MobileChatController::class, 'unmute'])
            ->setName('api.mobile.chat.unmute');

        $router->get('/notifications', [MobileNotificationController::class, 'index'])->setName('api.mobile.notifications');
        $router->get('/notifications/nouvelles', [MobileNotificationController::class, 'news'])->setName('api.mobile.notifications.news');
        $router->post('/notifications/tout-lu', [MobileNotificationController::class, 'markAllRead'])
            ->setName('api.mobile.notifications.all-read');
        $router->post('/notifications/{id:\d+}/lu', [MobileNotificationController::class, 'markRead'])
            ->setName('api.mobile.notifications.read');

        $router->get('/hit-and-run', [MobileHitAndRunController::class, 'index'])->setName('api.mobile.hit-and-run');

        $router->get('/accueil', [MobileCatalogController::class, 'home'])->setName('api.mobile.home');
        $router->get('/torrents', [MobileCatalogController::class, 'torrents'])->setName('api.mobile.torrents');
        $router->get('/categories', [MobileCatalogController::class, 'categories'])->setName('api.mobile.categories');
        $router->get('/torrents/{id:\d+}/nfo', [MobileCatalogController::class, 'nfo'])->setName('api.mobile.torrent.nfo');
        $router->post('/torrents/{id:\d+}/commentaires/{commentId:\d+}/reponse', [MobileCatalogController::class, 'replyComment'])
            ->setName('api.mobile.torrent.comment.reply');
        $router->post('/torrents/{id:\d+}/commentaires/{commentId:\d+}/vote', [MobileCatalogController::class, 'voteComment'])
            ->setName('api.mobile.torrent.comment.vote');
        $router->get('/torrents/{id:\d+}', [MobileCatalogController::class, 'torrent'])->setName('api.mobile.torrent');
        $router->post('/torrents/{id:\d+}/favori', [MobileCatalogController::class, 'favorite'])
            ->setName('api.mobile.torrent.favorite');
        $router->post('/torrents/{id:\d+}/commentaires', [MobileCatalogController::class, 'comment'])
            ->setName('api.mobile.torrent.comment');
        $router->get('/torrents/{id:\d+}/fichier', [MobileCatalogController::class, 'download'])
            ->setName('api.mobile.torrent.download');
        $router->get('/captures/{file}', [MobileCatalogController::class, 'screenshot'])->setName('api.mobile.screenshot');
        $router->get('/favoris', [MobileCatalogController::class, 'favorites'])->setName('api.mobile.favorites');

        $router->get('/messages', [MobileMessageController::class, 'index'])->setName('api.mobile.messages');
        $router->post('/messages', [MobileMessageController::class, 'store'])->setName('api.mobile.messages.store');
        $router->get('/messages/{id:\d+}', [MobileMessageController::class, 'show'])->setName('api.mobile.messages.show');
        $router->post('/messages/{id:\d+}/repondre', [MobileMessageController::class, 'reply'])
            ->setName('api.mobile.messages.reply');
        $router->get('/messages/recherche', [MobileMessageController::class, 'search'])->setName('api.mobile.messages.search');
        $router->post('/messages/{id:\d+}/messages/{messageId:\d+}/modifier', [MobileMessageController::class, 'edit'])
            ->setName('api.mobile.messages.edit');
        $router->post(
            '/messages/{id:\d+}/{action:epingler|non-lu|archiver|desarchiver|quitter|renommer|ajouter|retirer|transferer}',
            [MobileMessageController::class, 'action'],
        )->setName('api.mobile.messages.action');

        $router->get('/signaler', [MobileReportController::class, 'reasons'])->setName('api.mobile.report.reasons');
        $router->post('/signaler', [MobileReportController::class, 'store'])->setName('api.mobile.report');

        $router->get('/forum', [MobileForumController::class, 'index'])->setName('api.mobile.forum');
        $router->get('/forum/recherche', [MobileForumController::class, 'search'])->setName('api.mobile.forum.search');
        $router->post('/forum/sujets/{id:\d+}/messages/{postId:\d+}/modifier', [MobileForumController::class, 'update'])
            ->setName('api.mobile.forum.post.update');
        $router->post('/forum/sujets/{id:\d+}/messages/{postId:\d+}/supprimer', [MobileForumController::class, 'destroy'])
            ->setName('api.mobile.forum.post.destroy');
        $router->post('/forum/sujets/{id:\d+}/messages/{postId:\d+}/solution', [MobileForumController::class, 'solution'])
            ->setName('api.mobile.forum.solution');
        $router->post('/forum/sujets/{id:\d+}/suivre', [MobileForumController::class, 'subscribe'])->setName('api.mobile.forum.subscribe');
        $router->post('/forum/sujets/{id:\d+}/epingler', [MobileForumController::class, 'pin'])->setName('api.mobile.forum.pin');
        $router->post('/forum/sujets/{id:\d+}/verrouiller', [MobileForumController::class, 'lock'])->setName('api.mobile.forum.lock');
        $router->post('/forum/sujets/{id:\d+}/deplacer', [MobileForumController::class, 'move'])->setName('api.mobile.forum.move');
        $router->post('/forum/sujets/{id:\d+}/supprimer', [MobileForumController::class, 'deleteTopic'])
            ->setName('api.mobile.forum.topic.delete');
        $router->get('/forum/sujets/{id:\d+}', [MobileForumController::class, 'topic'])->setName('api.mobile.forum.topic');
        $router->post('/forum/sujets/{id:\d+}/repondre', [MobileForumController::class, 'reply'])
            ->setName('api.mobile.forum.reply');
        $router->post('/forum/sujets/{id:\d+}/messages/{postId:\d+}/aime', [MobileForumController::class, 'like'])
            ->setName('api.mobile.forum.like');
        $router->post('/forum/sujets/{id:\d+}/messages/{postId:\d+}/reaction', [MobileForumController::class, 'react'])
            ->setName('api.mobile.forum.react');
        $router->get('/forum/{slug:[a-z0-9-]+}', [MobileForumController::class, 'forum'])->setName('api.mobile.forum.show');
        $router->post('/forum/{slug:[a-z0-9-]+}/sujets', [MobileForumController::class, 'store'])
            ->setName('api.mobile.forum.store');

        $router->get('/jeux', [MobileGameController::class, 'index'])->setName('api.mobile.games');
        $router->post('/jeux/jouer', [MobileGameController::class, 'play'])->setName('api.mobile.games.play');
        $router->post('/jeux/{game:mines|tower}/reveler', [MobileGameController::class, 'reveal'])
            ->setName('api.mobile.games.reveal');
        $router->post('/jeux/{game:mines|tower}/encaisser', [MobileGameController::class, 'cashout'])
            ->setName('api.mobile.games.cashout');

        $router->get('/roue', [MobileRewardController::class, 'wheel'])->setName('api.mobile.wheel');
        $router->post('/roue/tourner', [MobileRewardController::class, 'spin'])->setName('api.mobile.wheel.spin');
        $router->get('/succes', [MobileRewardController::class, 'achievements'])->setName('api.mobile.achievements');
        $router->get('/rapport-bug', [MobileBugReportController::class, 'status'])->setName('api.mobile.bug-report');
        $router->post('/rapport-bug', [MobileBugReportController::class, 'store'])->setName('api.mobile.bug-report.store');

        // Administration : chaque action revérifie permission et code secret
        // ressaisi (MobileGuard::requireAdmin), voir docs/api-mobile.md.
        $router->get('/admin', [MobileAdminController::class, 'index'])->setName('api.mobile.admin');
        $router->post('/admin/verifier', [MobileAdminController::class, 'verify'])->setName('api.mobile.admin.verify');
        $router->post('/admin/verrouiller', [MobileAdminController::class, 'lock'])->setName('api.mobile.admin.lock');
        $router->get('/admin/chat', [MobileAdminController::class, 'staffChat'])->setName('api.mobile.admin.chat');
        $router->post('/admin/chat', [MobileAdminController::class, 'staffChatSend'])->setName('api.mobile.admin.chat.send');
        $router->post('/admin/chat/{id:\d+}/supprimer', [MobileAdminController::class, 'staffChatDelete'])
            ->setName('api.mobile.admin.chat.delete');
        $router->get('/admin/annonces', [MobileAdminController::class, 'announcements'])->setName('api.mobile.admin.announcements');
        $router->post('/admin/annonces', [MobileAdminController::class, 'announcementStore'])
            ->setName('api.mobile.admin.announcements.store');
        $router->post('/admin/annonces/{id:\d+}/basculer', [MobileAdminController::class, 'announcementToggle'])
            ->setName('api.mobile.admin.announcements.toggle');
        $router->post('/admin/annonces/{id:\d+}/supprimer', [MobileAdminController::class, 'announcementDelete'])
            ->setName('api.mobile.admin.announcements.delete');
        $router->get('/admin/parametres', [MobileAdminController::class, 'settings'])->setName('api.mobile.admin.settings');
        $router->post('/admin/parametres', [MobileAdminController::class, 'settingsUpdate'])
            ->setName('api.mobile.admin.settings.update');

        $router->get('/admin/torrents', [MobileModerationController::class, 'torrents'])->setName('api.mobile.admin.torrents');
        $router->get('/admin/torrents/{id:\d+}', [MobileModerationController::class, 'torrent'])
            ->setName('api.mobile.admin.torrent');
        $router->post('/admin/torrents/{id:\d+}/valider', [MobileModerationController::class, 'approve'])
            ->setName('api.mobile.admin.torrents.approve');
        $router->post('/admin/torrents/{id:\d+}/refuser', [MobileModerationController::class, 'reject'])
            ->setName('api.mobile.admin.torrents.reject');
        $router->get('/admin/signalements', [MobileModerationController::class, 'reports'])->setName('api.mobile.admin.reports');
        $router->get('/admin/signalements/{id:\d+}', [MobileModerationController::class, 'report'])->setName('api.mobile.admin.report');
        $router->post('/admin/signalements/{id:\d+}/cloturer', [MobileModerationController::class, 'closeReport'])
            ->setName('api.mobile.admin.report.close');
        $router->post('/admin/signalements/{id:\d+}/notes', [MobileModerationController::class, 'addReportNote'])
            ->setName('api.mobile.admin.report.note');
        $router->get('/admin/avertissements', [MobileModerationController::class, 'warnings'])->setName('api.mobile.admin.warnings');
        $router->post('/admin/avertissements', [MobileModerationController::class, 'issueWarning'])
            ->setName('api.mobile.admin.warnings.issue');
        $router->post('/admin/avertissements/{id:\d+}/lever', [MobileModerationController::class, 'revokeWarning'])
            ->setName('api.mobile.admin.warnings.revoke');
        $router->get('/admin/membres', [MobileModerationController::class, 'users'])->setName('api.mobile.admin.users');
        $router->get('/admin/membres/{id:\d+}', [MobileModerationController::class, 'user'])->setName('api.mobile.admin.user');
        $router->post('/admin/membres/{id:\d+}/restriction', [MobileModerationController::class, 'restrict'])
            ->setName('api.mobile.admin.user.restrict');
        $router->post('/admin/membres/{id:\d+}/role', [MobileModerationController::class, 'role'])
            ->setName('api.mobile.admin.user.role');
        $router->post('/admin/membres/{id:\d+}/module', [MobileModerationController::class, 'moduleBan'])
            ->setName('api.mobile.admin.user.module');
        $router->post('/admin/membres/{id:\d+}/notes', [MobileModerationController::class, 'addUserNote'])
            ->setName('api.mobile.admin.user.note');
    },
);
