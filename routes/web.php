<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\AccessSettingsController;
use AtlasTorrent\Controllers\AdminCatalogController;
use AtlasTorrent\Controllers\AdminController;
use AtlasTorrent\Controllers\AdminDonationController;
use AtlasTorrent\Controllers\AdminDonationOfferController;
use AtlasTorrent\Controllers\AdminSettingsController;
use AtlasTorrent\Controllers\AdminUsersController;
use AtlasTorrent\Controllers\AnnouncementController;
use AtlasTorrent\Controllers\AppAuthorizationController;
use AtlasTorrent\Controllers\BlockController;
use AtlasTorrent\Controllers\DashboardController;
use AtlasTorrent\Controllers\DonationController;
use AtlasTorrent\Controllers\DonationWebhookController;
use AtlasTorrent\Controllers\EventsController;
use AtlasTorrent\Controllers\Forum\AttachmentController as ForumAttachmentController;
use AtlasTorrent\Controllers\Forum\ForumController;
use AtlasTorrent\Controllers\Forum\ForumModerationController;
use AtlasTorrent\Controllers\HitAndRunController;
use AtlasTorrent\Controllers\HomeController;
use AtlasTorrent\Controllers\MaintenanceController;
use AtlasTorrent\Controllers\Migration\DeferredMigrationController;
use AtlasTorrent\Controllers\Migration\MigrationHelpController;
use AtlasTorrent\Controllers\Messages\AttachmentController as MessageAttachmentController;
use AtlasTorrent\Controllers\Messages\GroupController;
use AtlasTorrent\Controllers\Messages\MessageController;
use AtlasTorrent\Controllers\ModerationController;
use AtlasTorrent\Controllers\ModerationLogController;
use AtlasTorrent\Controllers\NotificationController;
use AtlasTorrent\Controllers\ProfileSettingsController;
use AtlasTorrent\Controllers\PublicAnnouncementController;
use AtlasTorrent\Controllers\PushController;
use AtlasTorrent\Controllers\RatioController;
use AtlasTorrent\Controllers\ReportController;
use AtlasTorrent\Controllers\ReportQueueController;
use AtlasTorrent\Controllers\RssController;
use AtlasTorrent\Controllers\SearchController;
use AtlasTorrent\Controllers\SettingsController;
use AtlasTorrent\Controllers\Staff\AdminTorrentController;
use AtlasTorrent\Controllers\Staff\BonusController;
use AtlasTorrent\Controllers\Staff\CommentModerationController;
use AtlasTorrent\Controllers\Staff\DonationStaffController;
use AtlasTorrent\Controllers\Staff\EventController as StaffEventController;
use AtlasTorrent\Controllers\Staff\FreeleechController;
use AtlasTorrent\Controllers\Staff\GoalController;
use AtlasTorrent\Controllers\Staff\HitAndRunStaffController;
use AtlasTorrent\Controllers\Staff\RolesController;
use AtlasTorrent\Controllers\Staff\StatisticsController;
use AtlasTorrent\Controllers\Staff\SupportController;
use AtlasTorrent\Controllers\Staff\TeamModerationController;
use AtlasTorrent\Controllers\Staff\TeamRequestModerationController;
use AtlasTorrent\Controllers\Staff\TorrentDiagnosticController;
use AtlasTorrent\Controllers\Staff\OwnerConsoleController;
use AtlasTorrent\Controllers\StaffChatController;
use AtlasTorrent\Controllers\StaffNoteController;
use AtlasTorrent\Controllers\Auth\AccountSwitchController;
use AtlasTorrent\Controllers\Auth\LoginController;
use AtlasTorrent\Controllers\Auth\PhoneLoginController;
use AtlasTorrent\Controllers\PhoneLoginSettingsController;
use AtlasTorrent\Controllers\Auth\RecoveryController;
use AtlasTorrent\Controllers\Auth\RegisterController;
use AtlasTorrent\Controllers\Community\ChatController;
use AtlasTorrent\Controllers\Community\ContentRequestCommunityController;
use AtlasTorrent\Controllers\Community\ContentRequestController;
use AtlasTorrent\Controllers\Community\FavoriteController;
use AtlasTorrent\Controllers\Community\InvitationController;
use AtlasTorrent\Controllers\Community\GameController;
use AtlasTorrent\Controllers\Community\ProfileController;
use AtlasTorrent\Controllers\Community\RankingController;
use AtlasTorrent\Controllers\Community\RewardController;
use AtlasTorrent\Controllers\Community\ShopController;
use AtlasTorrent\Controllers\Community\TeamController;
use AtlasTorrent\Controllers\Community\TeamMembershipController;
use AtlasTorrent\Controllers\Community\TeamRequestController;
use AtlasTorrent\Controllers\Community\TeamUpcomingController;
use AtlasTorrent\Controllers\Torrent\TorrentController;
use AtlasTorrent\Controllers\Torrent\TitleAdviceController;
use AtlasTorrent\Controllers\Torrent\CorrectionRequestController;
use AtlasTorrent\Controllers\Torrent\PublishedSheetController;
use AtlasTorrent\Controllers\Torrent\UnconvertedTitleController;
use AtlasTorrent\Controllers\Torrent\RefusedTorrentController;
use AtlasTorrent\Controllers\Torrent\SheetSourceController;
use AtlasTorrent\Controllers\Torrent\TorrentQueueController;
use AtlasTorrent\Controllers\Torrent\TorrentScreenshotController;
use AtlasTorrent\Controllers\Torrent\MyUploadsController;
use AtlasTorrent\Controllers\Torrent\PendingTorrentDownloadController;
use AtlasTorrent\Controllers\Torrent\TorrentEditController;
use AtlasTorrent\Controllers\Torrent\UploadAssistController;
use AtlasTorrent\Controllers\Torrent\UploadController;
use AtlasTorrent\Controllers\Torrent\UploadVersionsController;
use AtlasTorrent\Controllers\TotpSettingsController;
use AtlasTorrent\Controllers\TwoFactorController;
use AtlasTorrent\Controllers\WarningsController;
use AtlasTorrent\Controllers\WikiController;
use AtlasTorrent\Core\Routing\Router;
use AtlasTorrent\Middleware\RedirectIfAuthenticated;
use AtlasTorrent\Middleware\RequireAdminAccess;
use AtlasTorrent\Middleware\RequireAdminAnnouncements;
use AtlasTorrent\Middleware\RequireAdminCatalog;
use AtlasTorrent\Middleware\RequireAdminMaintenance;
use AtlasTorrent\Middleware\RequireOwnerConsole;
use AtlasTorrent\Middleware\RequireAdminRoles;
use AtlasTorrent\Middleware\RequireAdminSettings;
use AtlasTorrent\Middleware\RequireAdminStatistics;
use AtlasTorrent\Middleware\RequireForumCreateTopic;
use AtlasTorrent\Middleware\RequireForumDelete;
use AtlasTorrent\Middleware\RequireForumModerate;
use AtlasTorrent\Middleware\RequireForumReply;
use AtlasTorrent\Middleware\RequireForumView;
use AtlasTorrent\Middleware\RequireMessageSend;
use AtlasTorrent\Middleware\RequireModerationEvents;
use AtlasTorrent\Middleware\RequireModerationGoals;
use AtlasTorrent\Middleware\RequireModerationNotes;
use AtlasTorrent\Middleware\RequireModerationWarn;
use AtlasTorrent\Middleware\RequireReportsHandle;
use AtlasTorrent\Middleware\RequireReportsView;
use AtlasTorrent\Middleware\RequireStaffChat;
use AtlasTorrent\Middleware\RequireTeamManage;
use AtlasTorrent\Middleware\RequireTeamView;
use AtlasTorrent\Middleware\RequireTorrentComment;
use AtlasTorrent\Middleware\RequireTorrentDownload;
use AtlasTorrent\Middleware\RequireTorrentEditOrUpload;
use AtlasTorrent\Middleware\RequireTorrentUpload;
use AtlasTorrent\Middleware\RequireTorrentValidate;
use AtlasTorrent\Middleware\RequireTorrentView;
use AtlasTorrent\Middleware\RequireUserManageRoles;
use AtlasTorrent\Middleware\RequireUserRestrict;
use AtlasTorrent\Middleware\RequireAuthentication;
use AtlasTorrent\Middleware\RequireDeferredMigration;
use AtlasTorrent\Middleware\RequireUserViewProfile;
use AtlasTorrent\Middleware\ThrottleCatalog;

/**
 * Routes du site web (FEATURES.md).
 *
 * Les routes RSS et le webhook Stripe vivent ici mais ne sont pas protégées
 * par le middleware global de session : leur authenticité est prouvée autrement
 * (clé personnelle dans l'URL, signature Stripe). Leur préfixe figure dans la
 * liste blanche de RequireAuthentication.
 *
 * @var Router $router
 */

// ─── Authentification ────────────────────────────────────────────────

$router->group(
    ['middleware' => [RedirectIfAuthenticated::class]],
    static function (Router $router): void {
        $router->get('/connexion', [LoginController::class, 'show'])->setName('login');
        $router->post('/connexion', [LoginController::class, 'authenticate'])->setName('login.store');
        $router->get('/connexion/telephone', [PhoneLoginController::class, 'show'])->setName('login.phone');
        $router->get('/connexion/telephone/etat', [PhoneLoginController::class, 'status'])->setName('login.phone.status');
    },
);

$router->post('/connexion/deconnexion', [LoginController::class, 'logout'])->setName('logout');

// Bouton « Switch » : plusieurs comptes connectés dans le même navigateur.
$router->get('/comptes', [AccountSwitchController::class, 'index'])->setName('accounts');
$router->post('/comptes/ajouter', [AccountSwitchController::class, 'add'])->setName('accounts.add');
$router->post('/comptes/basculer', [AccountSwitchController::class, 'switch'])->setName('accounts.switch');
$router->post('/comptes/retirer', [AccountSwitchController::class, 'remove'])->setName('accounts.remove');

$router->group(
    ['middleware' => [RedirectIfAuthenticated::class]],
    static function (Router $router): void {
        $router->get('/inscription', [RegisterController::class, 'show'])->setName('register');
        $router->post('/inscription', [RegisterController::class, 'store'])->setName('register.store');
        $router->get('/inscription/codes-de-recuperation', [RegisterController::class, 'recoveryCodes'])->setName('register.recovery-codes');
        $router->post('/inscription/codes-de-recuperation', [RegisterController::class, 'confirmRecoveryCodes'])->setName('register.recovery-codes.confirm');
    },
);

// Récupération de compte.
$router->get('/compte-inaccessible', [RecoveryController::class, 'choose'])->setName('recovery.choose');
$router->get('/mot-de-passe-oublie', [RecoveryController::class, 'showPasswordReset'])->setName('recovery.password');
$router->post('/mot-de-passe-oublie', [RecoveryController::class, 'resetPassword'])->setName('recovery.password.store');
$router->get('/contacter-le-staff', [RecoveryController::class, 'showSupport'])->setName('recovery.support');
$router->post('/contacter-le-staff', [RecoveryController::class, 'support'])->setName('recovery.support.store');

// ─── Accueil ─────────────────────────────────────────────────────────

$router->get('/', [HomeController::class, 'index'])->setName('home');

// ─── Tableau de bord & ratio ─────────────────────────────────────────

$router->get('/tableau-de-bord', [DashboardController::class, 'index'])->setName('dashboard');
$router->get('/ratio', [RatioController::class, 'index'])->setName('ratio');

// ─── Wiki ────────────────────────────────────────────────────────────

$router->get('/wiki', [WikiController::class, 'index'])->setName('wiki');
// Avant `/wiki/{section}`, sinon « jackett.yml » serait lu comme une page du wiki.
$router->get('/wiki/jackett.yml', [WikiController::class, 'jackettDefinition'])->setName('wiki.jackett');
$router->get('/wiki/{section}', [WikiController::class, 'show'])->setName('wiki.section');

// ─── Notifications ───────────────────────────────────────────────────

$router->get('/notifications', [NotificationController::class, 'index'])->setName('notifications');
$router->post('/notifications/{id:\d+}/marquer-lu', [NotificationController::class, 'markRead'])->setName('notifications.mark-read');
$router->post('/notifications/marquer-tout-lu', [NotificationController::class, 'markAllRead'])->setName('notifications.mark-all-read');
$router->post('/notifications/supprimer-tout', [NotificationController::class, 'deleteAll'])->setName('notifications.delete-all');
$router->get('/notifications/{id:\d+}/lire', [NotificationController::class, 'readAndGo'])->setName('notifications.read-and-go');

// ─── Réglages du compte ──────────────────────────────────────────────

$router->get('/parametres', static fn () => new \AtlasTorrent\Core\Http\RedirectResponse('/parametres/profil'))->setName('settings');

// Sécurité.
$router->get('/parametres/securite', [SettingsController::class, 'security'])->setName('settings.security');
$router->post('/parametres/mot-de-passe', [SettingsController::class, 'changePassword'])->setName('settings.password');
$router->post('/parametres/codes-recuperation', [SettingsController::class, 'regenerateRecoveryCodes'])->setName('settings.recovery-codes');
$router->get('/parametres/double-authentification', [TotpSettingsController::class, 'index'])->setName('settings.totp');
$router->post('/parametres/double-authentification/demarrer', [TotpSettingsController::class, 'start'])->setName('settings.totp.start');
$router->post('/parametres/double-authentification/confirmer', [TotpSettingsController::class, 'confirm'])->setName('settings.totp.confirm');
$router->post('/parametres/double-authentification/desactiver', [TotpSettingsController::class, 'disable'])->setName('settings.totp.disable');

// Préférences.
$router->get('/parametres/notifications', [SettingsController::class, 'notifications'])->setName('settings.notifications');
$router->get('/parametres/confidentialite', [SettingsController::class, 'privacy'])->setName('settings.privacy');
$router->post('/parametres/preferences', [SettingsController::class, 'savePreferences'])->setName('settings.preferences');
$router->post('/parametres/preferences-rapide', [SettingsController::class, 'quickSet'])->setName('settings.quick-set');

// Profil.
$router->get('/parametres/profil', [ProfileSettingsController::class, 'profile'])->setName('settings.profile');
$router->post('/parametres/profil/pseudo', [ProfileSettingsController::class, 'changeUsername'])->setName('settings.username');
$router->post('/parametres/profil/modifier', [ProfileSettingsController::class, 'updateProfile'])->setName('settings.profile.update');
$router->post('/parametres/profil/avatar', [ProfileSettingsController::class, 'updateAvatar'])->setName('settings.avatar');
$router->post('/parametres/profil/avatar/supprimer', [ProfileSettingsController::class, 'removeAvatar'])->setName('settings.avatar.remove');
$router->post('/parametres/profil/banniere', [ProfileSettingsController::class, 'updateBanner'])->setName('settings.banner');
$router->post('/parametres/profil/banniere/supprimer', [ProfileSettingsController::class, 'removeBanner'])->setName('settings.banner.remove');
$router->post('/parametres/supprimer', [ProfileSettingsController::class, 'destroy'])->setName('settings.destroy');

// Accès (clés et jetons).
$router->get('/parametres/acces', [AccessSettingsController::class, 'index'])->setName('settings.access');
$router->post('/parametres/acces/passkey', [AccessSettingsController::class, 'regeneratePasskey'])->setName('settings.passkey');
$router->post('/parametres/acces/rss', [AccessSettingsController::class, 'regenerateRssKey'])->setName('settings.rss-key');
$router->post('/parametres/connexion-telephone', [PhoneLoginSettingsController::class, 'toggle'])->setName('settings.phone-login');
$router->post('/parametres/acces/qr-mobile', [AccessSettingsController::class, 'createMobileQr'])->setName('settings.mobile-qr');
$router->post('/parametres/acces/jetons', [AccessSettingsController::class, 'createToken'])->setName('settings.token.create');
$router->post('/parametres/acces/jetons/{id:\d+}/publication', [AccessSettingsController::class, 'toggleUploadScope'])->setName('settings.token.upload');
$router->post('/parametres/acces/jetons/{id:\d+}/site', [AccessSettingsController::class, 'toggleSiteScope'])->setName('settings.token.site');
$router->post('/parametres/acces/jetons/{id:\d+}/revoquer', [AccessSettingsController::class, 'revokeToken'])->setName('settings.token.revoke');

// « Se connecter avec Veldra » : une application de bureau (Veldra Upload)
// obtient un jeton après le consentement du membre, connecté ici même.
$router->get('/application/{client:[a-z-]+}/autoriser/{challenge:[A-Za-z0-9_-]+}', [AppAuthorizationController::class, 'show'])->setName('app-auth.show');
$router->post('/application/{client:[a-z-]+}/autoriser/{challenge:[A-Za-z0-9_-]+}', [AppAuthorizationController::class, 'decide'])->setName('app-auth.decide');
$router->post('/application/ouvrir-session', [AppAuthorizationController::class, 'openSession'])->setName('app-auth.open-session');
$router->get('/application/autorisee', [AppAuthorizationController::class, 'granted'])->setName('app-auth.granted');
$router->get('/application/refusee', [AppAuthorizationController::class, 'denied'])->setName('app-auth.denied');

// Blocages.
$router->get('/parametres/blocages', [BlockController::class, 'index'])->setName('settings.blocks');
$router->post('/parametres/blocages', [BlockController::class, 'store'])->setName('settings.blocks.store');
$router->post('/parametres/blocages/{id:\d+}/supprimer', [BlockController::class, 'destroy'])->setName('settings.blocks.destroy');

// Invitations.
$router->get('/parametres/invitations', [InvitationController::class, 'index'])->setName('settings.invitations');
$router->post('/parametres/invitations/creer', [InvitationController::class, 'store'])->setName('settings.invitations.create');
$router->post('/parametres/invitations/{id:\d+}/retirer', [InvitationController::class, 'revoke'])->setName('settings.invitations.revoke');

// Hit & Run personnel.
$router->get('/parametres/hit-and-run', [HitAndRunController::class, 'index'])->setName('settings.hit-and-run');

// ─── Actualités (lecture publique) ───────────────────────────────────

$router->get('/actualites', [PublicAnnouncementController::class, 'index'])->setName('announcements.list');
$router->get('/actualites/{id:\d+}', [PublicAnnouncementController::class, 'show'])->setName('announcements.show');

// ─── Événements, classements, récompenses, boutique, jeux ────────────

$router->get('/evenements', [EventsController::class, 'index'])->setName('events');
$router->get('/classements', [RankingController::class, 'index'])->setName('rankings');
$router->get('/recompenses', [RewardController::class, 'index'])->setName('rewards');
$router->get('/recompenses/historique', [RewardController::class, 'history'])->setName('rewards.history');
$router->get('/favoris', [FavoriteController::class, 'index'])->setName('favorites');

// Demandes de contenu.
// Voyant d'état du tracker (barre du haut), rafraîchi en arrière-plan.
$router->get('/tracker/etat', [\AtlasTorrent\Controllers\TrackerStatusController::class, 'show'])->setName('tracker.status');

// Chat global des membres : le panneau en bas de chaque page.
$router->get('/chat/salons', [ChatController::class, 'channels'])->setName('chat.channels');
$router->get('/chat/nouveaux', [ChatController::class, 'news'])->setName('chat.news');
$router->get('/chat/{channel:[a-z0-9-]+}/messages', [ChatController::class, 'messages'])->setName('chat.messages');
$router->post('/chat/{channel:[a-z0-9-]+}', [ChatController::class, 'send'])->setName('chat.send');
$router->get('/chat/image/{file:[a-f0-9]+\.webp}', [ChatController::class, 'image'])->setName('chat.image');
$router->post('/chat/messages/{id:\d+}/supprimer', [ChatController::class, 'destroy'])->setName('chat.delete');
$router->post('/chat/messages/{id:\d+}/reaction', [ChatController::class, 'react'])->setName('chat.react');
$router->post('/chat/messages/{id:\d+}/signaler', [ChatController::class, 'report'])->setName('chat.report');
$router->post('/chat/membres/{userId:\d+}/silence', [ChatController::class, 'mute'])->setName('chat.mute');
$router->post('/chat/membres/{userId:\d+}/silence/lever', [ChatController::class, 'unmute'])->setName('chat.unmute');

$router->get('/demandes', [ContentRequestController::class, 'index'])->setName('requests');
$router->get('/demandes/creer', [ContentRequestController::class, 'create'])->setName('requests.create');
$router->get('/demandes/{id:\d+}', [ContentRequestController::class, 'show'])->setName('requests.show');
$router->post('/demandes', [ContentRequestController::class, 'store'])->setName('requests.store');
$router->post('/demandes/{id:\d+}/prime', [ContentRequestController::class, 'bounty'])->setName('requests.bounty');
$router->post('/demandes/{id:\d+}/vote', [ContentRequestCommunityController::class, 'vote'])->setName('requests.vote');
$router->post('/demandes/{id:\d+}/commentaires', [ContentRequestCommunityController::class, 'comment'])->setName('requests.comment');
$router->post('/demandes/{id:\d+}/commentaires/{commentId:\d+}/supprimer', [ContentRequestCommunityController::class, 'deleteComment'])->setName('requests.comment.delete');
$router->post('/demandes/{id:\d+}/annuler', [ContentRequestController::class, 'cancel'])->setName('requests.cancel');

$router->group(
    ['middleware' => [RequireTorrentValidate::class]],
    static function (Router $router): void {
        $router->post('/demandes/{id:\d+}/remplir', [ContentRequestController::class, 'fill'])->setName('requests.fill');
    },
);

$router->get('/boutique', [ShopController::class, 'index'])->setName('shop');
$router->post('/boutique/acheter', [ShopController::class, 'purchase'])->setName('shop.purchase');
$router->post('/boutique/donner', [ShopController::class, 'gift'])->setName('shop.gift');

$router->get('/mini-jeux', [GameController::class, 'index'])->setName('games');
$router->post('/mini-jeux/jouer', [GameController::class, 'play'])->setName('games.play');
$router->post('/mini-jeux/mines/reveler', [GameController::class, 'revealMines'])->setName('games.mines.reveal');
$router->post('/mini-jeux/mines/encaisser', [GameController::class, 'cashoutMines'])->setName('games.mines.cashout');
$router->post('/mini-jeux/tower/reveler', [GameController::class, 'revealTower'])->setName('games.tower.reveal');
$router->post('/mini-jeux/tower/encaisser', [GameController::class, 'cashoutTower'])->setName('games.tower.cashout');

// ─── Recherche ───────────────────────────────────────────────────────

$router->get('/recherche', [SearchController::class, 'index'])->setName('search');
$router->get('/recherche/avancee', [SearchController::class, 'advanced'])->setName('search.advanced');
$router->get('/recherche/utilisateurs', [SearchController::class, 'users'])->setName('search.users');
$router->get('/recherche/suggestions', [SearchController::class, 'suggestions'])->setName('search.suggestions');
$router->get('/recherche/torrents', [SearchController::class, 'torrents'])
    ->setName('search.torrents')
    ->setMiddleware([RequireAdminStatistics::class]);

// ─── Profils publics ─────────────────────────────────────────────────

$router->get('/profil', [ProfileController::class, 'mine'])->setName('profile.mine');
$router->get('/profil/pseudo/{username}', [ProfileController::class, 'show'])->setName('profile.show');
$router->get('/profil/{id:\d+}', [ProfileController::class, 'showById'])
    ->setName('profile.show-by-id')
    ->setMiddleware([RequireUserViewProfile::class]);

// ─── Torrents ────────────────────────────────────────────────────────

$router->group(
    ['prefix' => '/torrents', 'middleware' => [RequireTorrentView::class]],
    static function (Router $router): void {
        $router->get('/', [TorrentController::class, 'index'])
            ->setName('torrents')
            ->setMiddleware([ThrottleCatalog::class]);
        $router->get('/{id:\d+}', [TorrentController::class, 'show'])->setName('torrents.show');
        $router->get('/{id:\d+}/nfo', [TorrentController::class, 'nfo'])->setName('torrents.nfo');
    },
);

$router->post('/torrents/{id:\d+}/favori', [TorrentController::class, 'toggleFavorite'])->setName('torrents.favorite');

$router->group(
    ['prefix' => '/torrents/{id:\d+}', 'middleware' => [RequireTorrentComment::class]],
    static function (Router $router): void {
        $router->post('/commentaire', [TorrentController::class, 'comment'])->setName('torrents.comment');
        $router->post('/commentaires/{commentId:\d+}/reponse', [TorrentController::class, 'replyComment'])->setName('torrents.comment.reply');
        $router->post('/commentaires/{commentId:\d+}/vote', [TorrentController::class, 'voteComment'])->setName('torrents.comment.vote');
    },
);

$router->group(
    ['prefix' => '/torrents/{id:\d+}', 'middleware' => [RequireTorrentDownload::class]],
    static function (Router $router): void {
        $router->get('/telecharger', [TorrentController::class, 'download'])->setName('torrents.download');
    },
);

$router->get('/captures/{file}', [TorrentScreenshotController::class, 'show'])->setName('screenshots');

// Upload.
$router->group(
    ['prefix' => '', 'middleware' => [RequireTorrentUpload::class]],
    static function (Router $router): void {
        $router->get('/upload', [UploadController::class, 'show'])->setName('upload');
        $router->get('/mes-envois', [MyUploadsController::class, 'index'])->setName('upload.mine');
        $router->post('/upload/stocker', [UploadController::class, 'store'])->setName('upload.store');
        $router->post('/upload/inspecter', [UploadAssistController::class, 'inspect'])->setName('upload.inspect');
        $router->post('/upload/suggestions', [UploadAssistController::class, 'suggestions'])->setName('upload.suggestions');
        $router->post('/upload/titre-conseille', [TitleAdviceController::class, 'show'])->setName('upload.title-advice');
        $router->get('/upload/versions', [UploadVersionsController::class, 'index'])->setName('upload.versions');
        $router->post('/upload/suggestion-image', [UploadAssistController::class, 'suggestionImage'])->setName('upload.suggestion-image');
        // Récupérer ses propres envois en attente : le service vérifie que le
        // torrent appartient bien au membre qui le demande.
        $router->get('/upload/en-attente/{id:\d+}/telecharger', [PendingTorrentDownloadController::class, 'downloadPending'])->setName('upload.pending.download');
        $router->get('/upload/en-attente/archive', [PendingTorrentDownloadController::class, 'downloadPendingArchive'])->setName('upload.pending.archive');
    },
);

// Modification et suppression d'un torrent existant : accessible à qui peut
// publier, modifier (le sien ou n'importe lequel) ou supprimer — le
// contrôleur revérifie ensuite laquelle de ces actions précises est permise.
$router->group(
    ['prefix' => '', 'middleware' => [RequireTorrentEditOrUpload::class]],
    static function (Router $router): void {
        $router->get('/torrents/{id:\d+}/modifier', [TorrentEditController::class, 'edit'])->setName('upload.edit');
        $router->post('/torrents/{id:\d+}/modifier', [TorrentEditController::class, 'update'])->setName('upload.update');
        $router->post('/torrents/{id:\d+}/supprimer', [TorrentEditController::class, 'destroy'])->setName('upload.destroy');
    },
);

// ─── Forum ───────────────────────────────────────────────────────────

$router->group(
    ['prefix' => '/forum', 'middleware' => [RequireForumView::class]],
    static function (Router $router): void {
        $router->get('/', [ForumController::class, 'index'])->setName('forum');
        // Les chemins littéraux passent avant `/{slug}` : déclaré après, le
        // paramètre les capture, et « recherche » était cherché comme un
        // forum — donc introuvable.
        $router->get('/recherche', [ForumController::class, 'search'])->setName('forum.search');
        $router->get('/sujets/{id:\d+}', [ForumController::class, 'showTopic'])->setName('forum.topic');
        $router->get('/{slug}', [ForumController::class, 'show'])->setName('forum.show');
        $router->get('/sujets/{id:\d+}/messages/{postId:\d+}/modifier', [ForumController::class, 'edit'])->setName('forum.post.edit');
    },
);

$router->group(
    ['prefix' => '/forum/{slug}', 'middleware' => [RequireForumCreateTopic::class]],
    static function (Router $router): void {
        $router->get('/nouveau', [ForumController::class, 'create'])->setName('forum.topic.create');
        $router->post('/sujets', [ForumController::class, 'store'])->setName('forum.topic.store');
    },
);

$router->group(
    ['prefix' => '/forum/sujets/{id:\d+}', 'middleware' => [RequireForumReply::class]],
    static function (Router $router): void {
        $router->post('/repondre', [ForumController::class, 'reply'])->setName('forum.reply');
        $router->post('/messages/{postId:\d+}', [ForumController::class, 'update'])->setName('forum.post.update');
        $router->post('/reaction', [ForumController::class, 'react'])->setName('forum.react');
        $router->post('/messages/{postId:\d+}/solution', [ForumController::class, 'solution'])->setName('forum.solution');
        $router->post('/suivre', [ForumController::class, 'subscribe'])->setName('forum.subscribe');
    },
);

$router->group(
    ['prefix' => '/forum/sujets/{id:\d+}', 'middleware' => [RequireForumDelete::class]],
    static function (Router $router): void {
        $router->post('/messages/{postId:\d+}/supprimer', [ForumController::class, 'destroy'])->setName('forum.post.destroy');
    },
);

$router->post('/forum/preview', [ForumController::class, 'preview'])->setName('forum.preview');

// Attachements du forum.
$router->post('/forum/attachments/depot', [ForumAttachmentController::class, 'upload'])->setName('forum.attachment.upload');
$router->get('/forum/attachments/{file}', [ForumAttachmentController::class, 'show'])->setName('forum.attachment.show');
// Adresse écrite dans les messages par le dépôt d'image : sans cette route, toutes
// les images du forum s'affichent cassées. Même contrôleur, mêmes vérifications.
$router->get('/uploads/forum/{file}', [ForumAttachmentController::class, 'show'])->setName('forum.attachment.legacy');

// Modération du forum.
$router->group(
    ['prefix' => '/forum/sujets/{id:\d+}', 'middleware' => [RequireForumModerate::class]],
    static function (Router $router): void {
        $router->post('/pingler', [ForumModerationController::class, 'togglePin'])->setName('forum.moderate.pin');
        $router->post('/verrouiller', [ForumModerationController::class, 'toggleLock'])->setName('forum.moderate.lock');
        $router->post('/deplacer', [ForumModerationController::class, 'move'])->setName('forum.moderate.move');
        $router->post('/supprimer', [ForumModerationController::class, 'deleteTopic'])->setName('forum.moderate.delete');
    },
);

// ─── Messagerie privée ───────────────────────────────────────────────

$router->group(
    ['prefix' => '/messages', 'middleware' => [RequireMessageSend::class]],
    static function (Router $router): void {
        $router->get('/', [MessageController::class, 'index'])->setName('messages');
        $router->get('/archives', [MessageController::class, 'archived'])->setName('messages.archived');
        $router->get('/nouveau', [MessageController::class, 'create'])->setName('messages.create');
        $router->post('/stocker', [MessageController::class, 'store'])->setName('messages.store');
        $router->get('/{id:\d+}', [MessageController::class, 'show'])->setName('messages.show');
        $router->post('/{id:\d+}/repondre', [MessageController::class, 'reply'])->setName('messages.reply');
        $router->post('/{id:\d+}/messages/{messageId:\d+}/modifier', [MessageController::class, 'update'])->setName('messages.update');
        $router->post('/preview', [MessageController::class, 'preview'])->setName('messages.preview');

        // Gestion des groupes.
        $router->post('/{id:\d+}/membres', [GroupController::class, 'addMember'])->setName('messages.member.add');
        $router->post('/{id:\d+}/membres/{userId:\d+}/retirer', [GroupController::class, 'removeMember'])->setName('messages.member.remove');
        $router->post('/{id:\d+}/renommer', [GroupController::class, 'rename'])->setName('messages.rename');
        $router->post('/{id:\d+}/transfert/{userId:\d+}', [GroupController::class, 'transfer'])->setName('messages.transfer');
        $router->post('/{id:\d+}/epingler', [GroupController::class, 'togglePin'])->setName('messages.pin');
        $router->post('/{id:\d+}/non-lu', [GroupController::class, 'markUnread'])->setName('messages.unread');
        $router->post('/{id:\d+}/archiver', [GroupController::class, 'archive'])->setName('messages.archive');
        $router->post('/{id:\d+}/desarchiver', [GroupController::class, 'unarchive'])->setName('messages.unarchive');
        $router->post('/{id:\d+}/quitter', [GroupController::class, 'leave'])->setName('messages.leave');

        // Attachements des messages.
        $router->post('/attachments/depot', [MessageAttachmentController::class, 'upload'])->setName('messages.attachment.upload');
        $router->get('/attachments/{file}', [MessageAttachmentController::class, 'show'])->setName('messages.attachment.show');
    },
);

// ─── Teams ───────────────────────────────────────────────────────────

$router->group(
    ['prefix' => '/teams', 'middleware' => [RequireTeamView::class]],
    static function (Router $router): void {
        $router->get('/', [TeamController::class, 'index'])->setName('teams');
        // Idem : `/{slug}` capturerait « creer », déclaré plus bas dans un
        // groupe distinct. Le chemin littéral est donc annoncé ici, avec la
        // permission de création exigée par son propre middleware.
        $router->get('/creer', [TeamController::class, 'create'])
            ->setName('teams.create')
            ->setMiddleware([RequireTeamManage::class]);
        // Demande de team par un membre : même précaution, avant `/{slug}`.
        $router->get('/demande', [TeamRequestController::class, 'create'])->setName('teams.request');
        $router->post('/demande', [TeamRequestController::class, 'store'])->setName('teams.request.store');
        $router->post('/demande/{id:\d+}/retirer', [TeamRequestController::class, 'withdraw'])
            ->setName('teams.request.withdraw');
        $router->get('/{slug}', [TeamController::class, 'show'])->setName('teams.show');

        // Sorties annoncées : lues par tous, écrites par la team seule (droit
        // vérifié par TeamUpcomingService, pas par une permission globale).
        $router->post('/{slug}/sorties', [TeamUpcomingController::class, 'store'])->setName('teams.upcoming.store');
        $router->post('/{slug}/sorties/{id:\d+}/retirer', [TeamUpcomingController::class, 'destroy'])
            ->setName('teams.upcoming.destroy');

        // Adhésion : demande du membre, décision du responsable (vérifiée
        // par TeamMembershipService, pas par une permission).
        $router->post('/{slug}/rejoindre', [TeamMembershipController::class, 'join'])->setName('teams.join');
        $router->post('/{slug}/annuler-demande', [TeamMembershipController::class, 'cancel'])->setName('teams.join.cancel');
        $router->post('/{slug}/quitter', [TeamMembershipController::class, 'leave'])->setName('teams.leave');
        $router->post('/{slug}/membres/{userId:\d+}/accepter', [TeamMembershipController::class, 'accept'])
            ->setName('teams.members.accept');
        $router->post('/{slug}/membres/{userId:\d+}/refuser', [TeamMembershipController::class, 'refuse'])
            ->setName('teams.members.refuse');
        $router->post('/{slug}/membres/{userId:\d+}/retirer', [TeamMembershipController::class, 'remove'])
            ->setName('teams.members.remove');
        $router->post('/{slug}/membres/{userId:\d+}/responsable', [TeamMembershipController::class, 'promote'])
            ->setName('teams.members.leader');

        // Personnalisation : réservée au responsable, vérifié par TeamService.
        // Elle n'exige plus team.manage, sans quoi un membre devenu
        // responsable par une demande acceptée ne pourrait rien modifier.
        $router->get('/{slug}/personnaliser', [TeamController::class, 'edit'])->setName('teams.edit');
        $router->post('/{slug}/modifier', [TeamController::class, 'update'])->setName('teams.update');
    },
);

$router->group(
    ['prefix' => '/teams', 'middleware' => [RequireTeamManage::class]],
    static function (Router $router): void {
        $router->post('/stocker', [TeamController::class, 'store'])->setName('teams.store');
    },
);

// ─── Push (Web Push) ────────────────────────────────────────────────

$router->get('/push/cle', [PushController::class, 'publicKey'])->setName('push.key');
$router->post('/push/abonnement', [PushController::class, 'subscribe'])->setName('push.subscribe');
$router->post('/push/desabonnement', [PushController::class, 'unsubscribe'])->setName('push.unsubscribe');

// ─── Signalements (dépôt par un membre) ──────────────────────────────

$router->get('/signaler', [ReportController::class, 'create'])->setName('reports.create');
$router->post('/signaler/stocker', [ReportController::class, 'store'])->setName('reports.store');

// ─── Vérification 2FA (hors groupe admin pour éviter la boucle) ─────

$router->group(
    ['prefix' => '/administration', 'middleware' => [RequireAuthentication::class]],
    static function (Router $router): void {
        $router->get('/verifier', [TwoFactorController::class, 'index'])->setName('admin.verify');
        $router->post('/verifier', [TwoFactorController::class, 'verify'])->setName('admin.verify.store');
    },
);

// ─── Administration ──────────────────────────────────────────────────

$router->group(
    ['prefix' => '/administration', 'middleware' => [RequireAdminAccess::class]],
    static function (Router $router): void {
        $router->get('/', [AdminController::class, 'index'])->setName('admin');

        // Utilisateurs.
        $router->get('/utilisateurs', [AdminUsersController::class, 'index'])->setName('admin.users');
        $router->get('/utilisateurs/{id:\d+}', [AdminUsersController::class, 'show'])->setName('admin.users.show');
        $router->post('/utilisateurs/{id:\d+}/suivi-migration', [AdminUsersController::class, 'migrationHelper'])->setName('admin.users.migration-helper');
        $router->post('/utilisateurs/{id:\d+}/rattacher-team', [AdminUsersController::class, 'migrationTeam'])->setName('admin.users.migration-team');
        $router->post('/utilisateurs/{id:\d+}/supprimer', [AdminUsersController::class, 'deleteAccount'])->setName('admin.users.delete');
        $router->post('/utilisateurs/{id:\d+}/module/interdire', [AdminUsersController::class, 'banModule'])->setName('admin.users.ban-module');
        $router->post('/utilisateurs/{id:\d+}/module/lever', [AdminUsersController::class, 'unbanModule'])->setName('admin.users.unban-module');
        $router->post('/utilisateurs/{id:\d+}/notes/ajouter', [AdminUsersController::class, 'addNote'])->setName('admin.users.note.add');
        $router->post('/utilisateurs/{id:\d+}/notes/{noteId:\d+}/supprimer', [AdminUsersController::class, 'deleteNote'])->setName('admin.users.note.delete');
    },
);

$router->group(
    ['prefix' => '/administration/utilisateurs/{id:\d+}', 'middleware' => [RequireUserRestrict::class]],
    static function (Router $router): void {
        $router->post('/restriction', [AdminUsersController::class, 'restrict'])->setName('admin.users.restrict');
    },
);

$router->group(
    ['prefix' => '/administration/utilisateurs/{id:\d+}', 'middleware' => [RequireUserManageRoles::class]],
    static function (Router $router): void {
        $router->post('/role', [AdminUsersController::class, 'role'])->setName('admin.users.role');
        $router->post('/reinitialiser-acces', [AdminUsersController::class, 'resetAccess'])->setName('admin.users.reset-access');
        $router->post('/role-secondaire/accorder', [AdminUsersController::class, 'grantRole'])->setName('admin.users.grant-role');
        $router->post('/role-secondaire/retirer', [AdminUsersController::class, 'revokeRole'])->setName('admin.users.revoke-role');
    },
);

// Annonces (administration).
$router->group(
    ['prefix' => '/administration/annonces', 'middleware' => [RequireAdminAnnouncements::class]],
    static function (Router $router): void {
        $router->get('/', [AnnouncementController::class, 'index'])->setName('admin.announcements');
        $router->post('/stocker', [AnnouncementController::class, 'store'])->setName('admin.announcements.store');
        $router->post('/{id:\d+}/basculer', [AnnouncementController::class, 'toggle'])->setName('admin.announcements.toggle');
        $router->post('/{id:\d+}/supprimer', [AnnouncementController::class, 'destroy'])->setName('admin.announcements.destroy');
    },
);

// Paramètres du site.
$router->group(
    ['prefix' => '/administration/parametres', 'middleware' => [RequireAdminSettings::class]],
    static function (Router $router): void {
        $router->get('/', [AdminSettingsController::class, 'index'])->setName('admin.settings');
        $router->post('/', [AdminSettingsController::class, 'update'])->setName('admin.settings.update');
    },
);

// Donation (paramètres).
$router->group(
    ['prefix' => '/administration/donation', 'middleware' => [RequireAdminSettings::class]],
    static function (Router $router): void {
        $router->get('/', [AdminDonationController::class, 'index'])->setName('admin.donation');
        $router->post('/', [AdminDonationController::class, 'update'])->setName('admin.donation.update');

        // Offres.
        $router->get('/offres', [AdminDonationOfferController::class, 'index'])->setName('admin.donation.offers');
        $router->get('/offres/creer', [AdminDonationOfferController::class, 'create'])->setName('admin.donation.offers.create');
        $router->post('/offres/stocker', [AdminDonationOfferController::class, 'store'])->setName('admin.donation.offers.store');
        $router->get('/offres/{id:\d+}/modifier', [AdminDonationOfferController::class, 'edit'])->setName('admin.donation.offers.edit');
        $router->post('/offres/{id:\d+}', [AdminDonationOfferController::class, 'update'])->setName('admin.donation.offers.update');
        $router->post('/offres/{id:\d+}/supprimer', [AdminDonationOfferController::class, 'destroy'])->setName('admin.donation.offers.destroy');
    },
);

// Rôles et permissions.
$router->group(
    ['prefix' => '/administration/roles', 'middleware' => [RequireAdminRoles::class]],
    static function (Router $router): void {
        $router->get('/', [RolesController::class, 'index'])->setName('admin.roles');
        $router->get('/creer', [RolesController::class, 'create'])->setName('admin.roles.create');
        $router->post('/stocker', [RolesController::class, 'store'])->setName('admin.roles.store');
        $router->get('/{name}/modifier', [RolesController::class, 'edit'])->setName('admin.roles.edit');
        $router->post('/{name}', [RolesController::class, 'update'])->setName('admin.roles.update');
        $router->post('/{name}/reinitialiser', [RolesController::class, 'reset'])->setName('admin.roles.reset');
    },
);

// Statistiques.
$router->get('/administration/statistiques', [StatisticsController::class, 'index'])
    ->setName('admin.statistics')
    ->setMiddleware([RequireAdminStatistics::class]);

// Catalogue (administration).
$router->group(
    ['prefix' => '/administration/catalogue', 'middleware' => [RequireAdminCatalog::class]],
    static function (Router $router): void {
        $router->get('/', [AdminCatalogController::class, 'index'])->setName('admin.catalog');

        // Catégories.
        $router->get('/categories', [AdminCatalogController::class, 'categories'])->setName('admin.catalog.categories');
        $router->post('/categories/stocker', [AdminCatalogController::class, 'createCategory'])->setName('admin.catalog.categories.store');
        $router->post('/categories/{id:\d+}', [AdminCatalogController::class, 'updateCategory'])->setName('admin.catalog.categories.update');
        $router->post('/categories/{id:\d+}/supprimer', [AdminCatalogController::class, 'deleteCategory'])->setName('admin.catalog.categories.delete');

        // Attributs.
        $router->get('/attributs', [AdminCatalogController::class, 'attributes'])->setName('admin.catalog.attributes');
        $router->post('/attributs/groupes/stocker', [AdminCatalogController::class, 'createGroup'])->setName('admin.catalog.groups.store');
        $router->post('/attributs/groupes/{id:\d+}', [AdminCatalogController::class, 'updateGroup'])->setName('admin.catalog.groups.update');
        $router->post('/attributs/groupes/{id:\d+}/supprimer', [AdminCatalogController::class, 'deleteGroup'])->setName('admin.catalog.groups.delete');
        $router->post('/attributs/valeurs/stocker', [AdminCatalogController::class, 'createValue'])->setName('admin.catalog.values.store');
        $router->post('/attributs/valeurs/{id:\d+}', [AdminCatalogController::class, 'updateValue'])->setName('admin.catalog.values.update');
        $router->post('/attributs/valeurs/{id:\d+}/supprimer', [AdminCatalogController::class, 'deleteValue'])->setName('admin.catalog.values.delete');

        // Badges.
        $router->get('/badges', [AdminCatalogController::class, 'badges'])->setName('admin.catalog.badges');
        $router->post('/badges/stocker', [AdminCatalogController::class, 'createBadge'])->setName('admin.catalog.badges.store');
        $router->post('/badges/{id:\d+}', [AdminCatalogController::class, 'updateBadge'])->setName('admin.catalog.badges.update');
        $router->post('/badges/{id:\d+}/supprimer', [AdminCatalogController::class, 'deleteBadge'])->setName('admin.catalog.badges.delete');
    },
);

// Maintenance.
$router->group(
    ['prefix' => '/administration/maintenance', 'middleware' => [RequireAdminMaintenance::class]],
    static function (Router $router): void {
        $router->get('/', [MaintenanceController::class, 'index'])->setName('admin.maintenance');
        $router->post('/action', [MaintenanceController::class, 'action'])->setName('admin.maintenance.action');
    },
);

// Console du propriétaire (terminal et MySQL). Éteinte par défaut, voir config/console.php.
$router->group(
    ['prefix' => '/administration/console', 'middleware' => [RequireOwnerConsole::class]],
    static function (Router $router): void {
        $router->get('/', [OwnerConsoleController::class, 'index'])->setName('admin.console');
        $router->post('/deverrouiller', [OwnerConsoleController::class, 'unlock'])->setName('admin.console.unlock');
        $router->post('/verrouiller', [OwnerConsoleController::class, 'lock'])->setName('admin.console.lock');
        $router->post('/terminal', [OwnerConsoleController::class, 'terminal'])->setName('admin.console.terminal');
        $router->post('/mysql', [OwnerConsoleController::class, 'sql'])->setName('admin.console.sql');
    },
);

// Administration des torrents.
$router->group(
    ['prefix' => '/administration/torrents', 'middleware' => [RequireTorrentValidate::class]],
    static function (Router $router): void {
        $router->get('/', [AdminTorrentController::class, 'index'])->setName('admin.torrents');
        $router->get('/titres', [AdminTorrentController::class, 'titles'])->setName('admin.torrents.titles');
        $router->post('/titres', [AdminTorrentController::class, 'saveTitles'])->setName('admin.torrents.titles.save');
        $router->post('/{id:\d+}/freeleech', [AdminTorrentController::class, 'toggleFreeleech'])->setName('admin.torrents.freeleech');
    },
);

// Diagnostic d'essaim.
$router->group(
    ['prefix' => '/administration/diagnostic', 'middleware' => [RequireAdminStatistics::class]],
    static function (Router $router): void {
        $router->get('/', [TorrentDiagnosticController::class, 'index'])->setName('admin.diagnostic');
        $router->get('/catalogue', [TorrentDiagnosticController::class, 'catalogue'])->setName('admin.diagnostic.catalogue');
        $router->get('/comptes', [TorrentDiagnosticController::class, 'accounts'])->setName('admin.diagnostic.accounts');
        $router->post('/comptes/resynchroniser', [TorrentDiagnosticController::class, 'resync'])->setName('admin.diagnostic.resync');
        $router->get('/torrents/{id:\d+}', [TorrentDiagnosticController::class, 'show'])->setName('admin.diagnostic.torrent');
        $router->post('/torrents/{id:\d+}/releves', [TorrentDiagnosticController::class, 'rescrape'])->setName('admin.diagnostic.rescrape');
        $router->post('/torrents/{id:\d+}/enregistrer', [TorrentDiagnosticController::class, 'register'])->setName('admin.diagnostic.register');
    },
);

// ─── Modération ──────────────────────────────────────────────────────

$router->get('/moderation', [ModerationController::class, 'index'])->setName('moderation');

// Torrents déjà en ligne dont le titre contredit la fiche.
$router->group(
    ['prefix' => '/moderation/fiches', 'middleware' => [RequireTorrentValidate::class]],
    static function (Router $router): void {
        $router->get('/', [PublishedSheetController::class, 'index'])->setName('moderation.sheets');
        $router->get('/titres', [UnconvertedTitleController::class, 'index'])->setName('moderation.sheets.titles');
        $router->post('/titres/{id:\d+}/titre', [UnconvertedTitleController::class, 'rename'])->setName('moderation.sheets.titles.rename');
        $router->post('/aligner', [PublishedSheetController::class, 'alignMany'])->setName('moderation.sheets.align');
        $router->post('/prevenir', [PublishedSheetController::class, 'notify'])->setName('moderation.sheets.notify');
        $router->post('/{id:\d+}/titre', [PublishedSheetController::class, 'rename'])->setName('moderation.sheets.rename');
    },
);

// File de validation.
$router->group(
    ['prefix' => '/moderation/torrents', 'middleware' => [RequireTorrentValidate::class]],
    static function (Router $router): void {
        $router->get('/', [TorrentQueueController::class, 'index'])->setName('moderation.torrents');
        $router->post('/{id:\d+}/valider', [TorrentQueueController::class, 'approve'])->setName('moderation.torrents.approve');
        $router->post('/{id:\d+}/refuser', [TorrentQueueController::class, 'reject'])->setName('moderation.torrents.reject');
        $router->post('/{id:\d+}/titre', [TorrentQueueController::class, 'applyTitle'])->setName('moderation.torrents.title');
        $router->post('/{id:\d+}/renommer', [TorrentQueueController::class, 'renameTitle'])->setName('moderation.torrents.rename');
        $router->post('/{id:\d+}/titre-et-valider', [TorrentQueueController::class, 'applyTitleAndApprove'])->setName('moderation.torrents.title_approve');
        $router->post('/{id:\d+}/aligner-source', [SheetSourceController::class, 'align'])->setName('moderation.torrents.align_source');
        $router->post('/aligner-source-masse', [SheetSourceController::class, 'alignMany'])->setName('moderation.torrents.align_source_bulk');
        $router->post('/valider-masse', [TorrentQueueController::class, 'bulkApprove'])->setName('moderation.torrents.bulk_approve');
        $router->post('/refuser-masse', [TorrentQueueController::class, 'bulkReject'])->setName('moderation.torrents.bulk_reject');
        $router->get('/refuses', [RefusedTorrentController::class, 'index'])->setName('moderation.torrents.refused');
        $router->post('/{id:\d+}/remettre-en-attente', [RefusedTorrentController::class, 'reopen'])->setName('moderation.torrents.reopen');
        $router->post('/demander-correction', [CorrectionRequestController::class, 'send'])->setName('moderation.torrents.request_correction');

        // Ces deux adresses ne répondent qu'en POST. Y revenir en rechargeant
        // la page, ou par l'historique, tombait sur une page « introuvable »
        // qui laissait croire que la fonction avait disparu : on ramène à la
        // file, qui dit l'état réel.
        $router->get('/valider-masse', [TorrentQueueController::class, 'backToQueue']);
        $router->get('/refuser-masse', [TorrentQueueController::class, 'backToQueue']);
        $router->get('/demander-correction', [TorrentQueueController::class, 'backToQueue']);
        $router->get('/{id:\d+}/remettre-en-attente', [RefusedTorrentController::class, 'index']);
    },
);

// Signalements (fille).
$router->group(
    ['prefix' => '/moderation/signalements', 'middleware' => [RequireReportsView::class]],
    static function (Router $router): void {
        $router->get('/', [ReportQueueController::class, 'index'])->setName('moderation.reports');
        $router->get('/{id:\d+}', [ReportQueueController::class, 'show'])->setName('moderation.reports.show');
    },
);

$router->group(
    ['prefix' => '/moderation/signalements/{id:\d+}', 'middleware' => [RequireReportsHandle::class]],
    static function (Router $router): void {
        $router->post('/cloturer', [ReportQueueController::class, 'close'])->setName('moderation.reports.close');
    },
);

$router->group(
    ['prefix' => '/moderation/signalements/{id:\d+}/notes', 'middleware' => [RequireModerationNotes::class]],
    static function (Router $router): void {
        $router->post('/ajouter', [ReportQueueController::class, 'addNote'])->setName('moderation.reports.note.add');
        $router->post('/{noteId:\d+}/supprimer', [ReportQueueController::class, 'deleteNote'])->setName('moderation.reports.note.delete');
    },
);

// Avertissements.
$router->group(
    ['prefix' => '/moderation/avertissements', 'middleware' => [RequireModerationWarn::class]],
    static function (Router $router): void {
        $router->get('/', [WarningsController::class, 'index'])->setName('moderation.warnings');
        $router->post('/emettre', [WarningsController::class, 'issue'])->setName('moderation.warnings.issue');
        $router->post('/{id:\d+}/lever', [WarningsController::class, 'revoke'])->setName('moderation.warnings.revoke');
    },
);

// Commentaires (modération).
$router->group(
    ['prefix' => '/moderation/commentaires', 'middleware' => [RequireReportsHandle::class]],
    static function (Router $router): void {
        $router->get('/', [CommentModerationController::class, 'index'])->setName('moderation.comments');
        $router->post('/supprimer', [CommentModerationController::class, 'destroy'])->setName('moderation.comments.destroy');
    },
);

// Demandes d'aide.
$router->group(
    ['prefix' => '/moderation/demandes', 'middleware' => [RequireModerationWarn::class]],
    static function (Router $router): void {
        $router->get('/', [SupportController::class, 'index'])->setName('moderation.support');
        $router->post('/{id:\d+}/cloturer', [SupportController::class, 'close'])->setName('moderation.support.close');
    },
);

// Hit & Run (staff).
$router->group(
    ['prefix' => '/moderation/hit-and-run', 'middleware' => [RequireModerationWarn::class]],
    static function (Router $router): void {
        $router->get('/', [HitAndRunStaffController::class, 'index'])->setName('moderation.hit-and-run');
        $router->post('/{id:\d+}/lever', [HitAndRunStaffController::class, 'waive'])->setName('moderation.hit-and-run.waive');
    },
);

// Objectifs.
$router->group(
    ['prefix' => '/moderation/objectifs', 'middleware' => [RequireModerationGoals::class]],
    static function (Router $router): void {
        $router->get('/', [GoalController::class, 'index'])->setName('moderation.goals');
        $router->get('/creer', [GoalController::class, 'create'])->setName('moderation.goals.create');
        $router->post('/stocker', [GoalController::class, 'store'])->setName('moderation.goals.store');
        $router->get('/{id:\d+}/modifier', [GoalController::class, 'edit'])->setName('moderation.goals.edit');
        $router->post('/{id:\d+}', [GoalController::class, 'update'])->setName('moderation.goals.update');
        $router->post('/{id:\d+}/supprimer', [GoalController::class, 'destroy'])->setName('moderation.goals.delete');
        $router->post('/{id:\d+}/basculer', [GoalController::class, 'toggle'])->setName('moderation.goals.toggle');
    },
);

// Teams : gestion complète par le staff.
$router->group(
    ['prefix' => '/moderation/teams', 'middleware' => [RequireTeamManage::class]],
    static function (Router $router): void {
        $router->get('/', [TeamModerationController::class, 'index'])->setName('moderation.teams');
        $router->get('/demandes', [TeamRequestModerationController::class, 'index'])->setName('moderation.teams.requests');
        $router->post('/demandes/{id:\d+}/accepter', [TeamRequestModerationController::class, 'accept'])
            ->setName('moderation.teams.requests.accept');
        $router->post('/demandes/{id:\d+}/refuser', [TeamRequestModerationController::class, 'refuse'])
            ->setName('moderation.teams.requests.refuse');
        $router->get('/creer', [TeamModerationController::class, 'create'])->setName('moderation.teams.create');
        $router->post('/stocker', [TeamModerationController::class, 'store'])->setName('moderation.teams.store');
        $router->get('/{id:\d+}/modifier', [TeamModerationController::class, 'edit'])->setName('moderation.teams.edit');
        $router->post('/{id:\d+}/modifier', [TeamModerationController::class, 'update'])->setName('moderation.teams.update');
        $router->post('/{id:\d+}/supprimer', [TeamModerationController::class, 'destroy'])->setName('moderation.teams.destroy');
        $router->post('/{id:\d+}/basculer', [TeamModerationController::class, 'toggle'])->setName('moderation.teams.toggle');
        $router->post('/{id:\d+}/membres', [TeamModerationController::class, 'addMember'])->setName('moderation.teams.members.add');
        $router->post('/{id:\d+}/membres/{userId:\d+}/retirer', [TeamModerationController::class, 'removeMember'])->setName('moderation.teams.members.remove');
        $router->post('/{id:\d+}/membres/{userId:\d+}/responsable', [TeamModerationController::class, 'setLeader'])->setName('moderation.teams.members.leader');
    },
);

// Événements.
$router->group(
    ['prefix' => '/moderation/evenements', 'middleware' => [RequireModerationEvents::class]],
    static function (Router $router): void {
        $router->get('/', [StaffEventController::class, 'index'])->setName('moderation.events');
        $router->get('/creer', [StaffEventController::class, 'create'])->setName('moderation.events.create');
        $router->post('/stocker', [StaffEventController::class, 'store'])->setName('moderation.events.store');
        $router->get('/{id:\d+}/modifier', [StaffEventController::class, 'edit'])->setName('moderation.events.edit');
        $router->post('/{id:\d+}', [StaffEventController::class, 'update'])->setName('moderation.events.update');
        $router->post('/{id:\d+}/supprimer', [StaffEventController::class, 'destroy'])->setName('moderation.events.delete');
        $router->post('/{id:\d+}/annuler', [StaffEventController::class, 'cancel'])->setName('moderation.events.cancel');
        $router->post('/{id:\d+}/cloturer', [StaffEventController::class, 'close'])->setName('moderation.events.close');
    },
);

// Chat du staff.
$router->group(
    ['prefix' => '/moderation/chat', 'middleware' => [RequireStaffChat::class]],
    static function (Router $router): void {
        $router->get('/', [StaffChatController::class, 'index'])->setName('moderation.chat');
        $router->post('/', [StaffChatController::class, 'send'])->setName('moderation.chat.send');
        $router->get('/image/{file}', [StaffChatController::class, 'show'])->setName('moderation.chat.image');
        $router->get('/poll', [StaffChatController::class, 'poll'])->setName('moderation.chat.poll');
        $router->post('/typing', [StaffChatController::class, 'typing'])->setName('moderation.chat.typing');
        $router->post('/read', [StaffChatController::class, 'markRead'])->setName('moderation.chat.read');
        $router->post('/{id:\d+}/supprimer', [StaffChatController::class, 'destroy'])->setName('moderation.chat.delete');
    },
);

// Notes partagées du staff (post-it à côté du chat).
$router->group(
    ['prefix' => '/moderation/notes', 'middleware' => [RequireStaffChat::class]],
    static function (Router $router): void {
        $router->post('/', [StaffNoteController::class, 'store'])->setName('moderation.notes.store');
        $router->get('/{id:\d+}', [StaffNoteController::class, 'show'])->setName('moderation.notes.show');
        $router->post('/{id:\d+}/supprimer', [StaffNoteController::class, 'destroy'])->setName('moderation.notes.delete');
    },
);

// Freeleech et bonus (admin.settings).
$router->group(
    ['prefix' => '/moderation', 'middleware' => [RequireAdminSettings::class]],
    static function (Router $router): void {
        $router->get('/freeleech', [FreeleechController::class, 'index'])->setName('moderation.freeleech');
        $router->post('/freeleech', [FreeleechController::class, 'update'])->setName('moderation.freeleech.update');
        $router->get('/bonus', [BonusController::class, 'index'])->setName('moderation.bonus');
        $router->post('/bonus/accorder', [BonusController::class, 'grant'])->setName('moderation.bonus.grant');
        $router->post('/bonus/accorder-role', [BonusController::class, 'grantRole'])->setName('moderation.bonus.grant-role');
    },
);

// Dons (staff queue).
$router->group(
    ['prefix' => '/moderation/dons', 'middleware' => [RequireAdminSettings::class]],
    static function (Router $router): void {
        $router->get('/', [DonationStaffController::class, 'index'])->setName('moderation.donations');
        $router->post('/{id:\d+}/approuver', [DonationStaffController::class, 'approve'])->setName('moderation.donations.approve');
        $router->post('/{id:\d+}/refuser', [DonationStaffController::class, 'reject'])->setName('moderation.donations.reject');
    },
);

// Tâches planifiées : état du cron.
$router->group(
    ['prefix' => '/moderation/taches', 'middleware' => [RequireAdminAccess::class]],
    static function (Router $router): void {
        $router->get('/', [\AtlasTorrent\Controllers\Staff\ScheduledTasksController::class, 'index'])->setName('moderation.tasks');
    },
);

// Journal de modération.
$router->group(
    ['prefix' => '/moderation/journal', 'middleware' => [RequireAdminAccess::class]],
    static function (Router $router): void {
        $router->get('/', [ModerationLogController::class, 'index'])->setName('moderation.log');
        $router->get('/exporter', [ModerationLogController::class, 'export'])->setName('moderation.log.export');
        $router->get('/activite-staff', [ModerationLogController::class, 'staffActivity'])->setName('moderation.log.staff_activity');
    },
);

// ─── Donation (page publique pour membres connectés) ─────────────────

$router->get('/donation', [DonationController::class, 'index'])->setName('donation');
$router->post('/donation/checkout', [DonationController::class, 'checkout'])->setName('donation.checkout');
$router->get('/donation/succes', [DonationController::class, 'success'])->setName('donation.success');
$router->get('/donation/annulation', [DonationController::class, 'cancel'])->setName('donation.cancel');

// ─── RSS (clé d'agrégateur dans l'URL, pas de session) ───────────────

$router->get('/rss/{key}', [RssController::class, 'feed'])->setName('rss.feed');
$router->get('/rss/{key}/torrents/{id:\d+}/telecharger', [RssController::class, 'download'])->setName('rss.download');
// Compatibilité avec les entrées que les lecteurs ont déjà mises en cache.
$router->get('/rss/{key}/torrent/{id:\d+}', [RssController::class, 'download'])->setName('rss.download.legacy');

// ─── Webhook Stripe (signature, pas de session ni CSRF) ──────────────

$router->post('/webhooks/stripe', [DonationWebhookController::class, 'handle'])->setName('webhooks.stripe');

// Compatibilité avec les liens des actualités déjà diffusés.
$router->get('/annonces', [PublicAnnouncementController::class, 'index']);
$router->get('/annonces/{id:\d+}', [PublicAnnouncementController::class, 'show']);

// ─── Reprise des fiches « à compléter » de l'ancien site ─────────────
//
// Introuvable tant que migration.deferred_enabled est faux, puis réservée aux
// administrateurs (RequireDeferredMigration) jusqu'à l'ouverture aux membres.

$router->get('/migration/suivi/{id:\d+}', [MigrationHelpController::class, 'show'])->setName('migration.help');
$router->post('/migration/suivi/{id:\d+}/reessayer', [MigrationHelpController::class, 'retry'])->setName('migration.help.retry');

$router->group(
    ['prefix' => '/migration/completer', 'middleware' => [RequireDeferredMigration::class]],
    static function (Router $router): void {
        $router->get('', [DeferredMigrationController::class, 'index'])->setName('migration.deferred');
        $router->post('', [DeferredMigrationController::class, 'submit'])->setName('migration.deferred.store');
        $router->get('/progression', [DeferredMigrationController::class, 'progress'])->setName('migration.deferred.progress');
        $router->post('/etape', [DeferredMigrationController::class, 'step'])->setName('migration.deferred.step');
    },
);
