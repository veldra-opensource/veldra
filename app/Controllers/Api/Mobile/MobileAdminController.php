<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api\Mobile;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\TotpService;
use AtlasTorrent\Services\Mobile\MobileAdminPresenter;
use AtlasTorrent\Services\Mobile\MobileGuard;
use AtlasTorrent\Services\Mobile\MobileSessionService;
use AtlasTorrent\Services\ReportService;
use AtlasTorrent\Services\Staff\AnnouncementService;
use AtlasTorrent\Services\Staff\SiteSettingsService;
use AtlasTorrent\Services\Staff\StaffChatService;

/**
 * Administration mobile : accès, vérification du code secret, chat du staff,
 * annonces et paramètres du site.
 *
 * Toute route sauf l'accueil et la vérification passe par
 * MobileGuard::requireAdmin() : jeton valide, permission exacte du site, code
 * code TOTP ressaisi depuis moins de 15 minutes sur cette session.
 */
final class MobileAdminController
{
    /** Essais de code avant de fermer la session mobile. */
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly MobileGuard $guard,
        private readonly ApiContext $context,
        private readonly AuthService $auth,
        private readonly MobileSessionService $sessions,
        private readonly RateLimiter $limiter,
        private readonly MobileAdminPresenter $present,
        private readonly TorrentPublishRepository $publications,
        private readonly ReportService $reports,
        private readonly StaffChatService $staffChat,
        private readonly AnnouncementService $announcements,
        private readonly SiteSettingsService $settings,
        private readonly TotpService $totp,
    ) {
    }

    /**
     * Modules accessibles et état de la vérification.
     */
    public function index(): Response
    {
        $this->assertStaff();

        $modules = [];
        foreach (MobileGuard::STAFF_PERMISSIONS as $permission) {
            $modules[$permission] = $this->guard->can($permission);
        }

        return new JsonResponse([
            'elevated' => $this->context->mobileElevated(),
            'elevation_minutes' => intdiv(MobileSessionService::ELEVATION_SECONDS, 60),
            'permissions' => $modules,
            'counts' => [
                'pending_torrents' => $modules['torrent.validate'] ? $this->publications->countPending() : null,
                'open_reports' => $modules['moderation.view_reports'] ? $this->reports->openCount() : null,
            ],
        ]);
    }

    /**
     * Ressaisie du code de double authentification (TOTP).
     *
     * Après MAX_ATTEMPTS échecs, la session mobile est fermée : un téléphone
     * volé ne permet pas d'essayer des codes indéfiniment, même lentement.
     */
    public function verify(Request $request): Response
    {
        $userId = $this->assertStaff();
        $sessionId = (int) $this->context->mobileSessionId();
        $cle = 'mobile:elevate:' . $userId;

        // Le champ `code` porte désormais le code TOTP à six chiffres (il portait
        // le code secret, puis le mot de passe, dans les versions précédentes).
        $data = Validator::make($request->all(), ['code' => 'required|string|max:20'])->validate();

        // La double authentification est obligatoire pour l'administration : sans
        // elle activée sur le site, l'application ne peut rien déverrouiller.
        if (!$this->totp->isEnrolled($userId)) {
            return new JsonResponse([
                'error' => 'totp_requis',
                'message' => 'Activez la double authentification sur le site (Paramètres → Sécurité) pour utiliser l’administration.',
            ], 403);
        }

        if ($this->limiter->tooManyAttempts($cle, self::MAX_ATTEMPTS)) {
            $this->sessions->close($sessionId, $userId);

            return new JsonResponse(['error' => 'session_fermee', 'message' => 'Trop d’essais : reconnectez-vous.'], 401);
        }

        if (!$this->totp->verify($userId, (string) $data['code'])) {
            $essais = $this->limiter->hit($cle, 900);

            if ($essais >= self::MAX_ATTEMPTS) {
                $this->sessions->close($sessionId, $userId);

                return new JsonResponse(['error' => 'session_fermee', 'message' => 'Trop d’essais : reconnectez-vous.'], 401);
            }

            return new JsonResponse([
                'error' => 'code_incorrect',
                'message' => sprintf('Code incorrect ou déjà utilisé. Encore %d essai(s).', self::MAX_ATTEMPTS - $essais),
            ], 422);
        }

        $this->limiter->clear($cle);

        return new JsonResponse(['elevated_until' => $this->sessions->elevate($sessionId, $userId)]);
    }

    /**
     * Quitte l'administration sans attendre la fin des 15 minutes.
     */
    public function lock(): Response
    {
        $this->sessions->dropElevation((int) $this->context->mobileSessionId(), $this->context->requireUserId());

        return new JsonResponse(['ok' => true]);
    }

    public function staffChat(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('staff.chat');
        $apres = (int) $request->query('after', 0);
        $this->staffChat->heartbeat($userId);

        return new JsonResponse($this->present->clean([
            'messages' => $apres > 0 ? $this->staffChat->since($apres) : $this->staffChat->recent(),
            'online' => $this->staffChat->onlineUsers(),
            'me' => $userId,
            'can_delete_any' => $this->guard->can('admin.access'),
        ]));
    }

    public function staffChatSend(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('staff.chat');
        $data = Validator::make($request->all(), ['content' => 'required|string|max:4000'])->validate();

        return new JsonResponse(['id' => $this->staffChat->post($userId, trim((string) $data['content']))]);
    }

    public function staffChatDelete(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('staff.chat');

        return new JsonResponse([
            'ok' => $this->staffChat->remove((int) $request->route('id'), $userId, $this->guard->can('admin.access')),
        ]);
    }

    public function announcements(Request $request): Response
    {
        $this->guard->requireAdmin('admin.announcements');

        return new JsonResponse($this->present->clean(
            $this->announcements->list(max(1, (int) $request->query('page', 1))),
        ));
    }

    public function announcementStore(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('admin.announcements');
        $data = Validator::make($request->all(), [
            'title' => 'required|string|max:120',
            'content' => 'required|string|max:20000',
        ])->validate();

        return new JsonResponse(['id' => $this->announcements->publish((string) $data['title'], (string) $data['content'], $userId)]);
    }

    public function announcementToggle(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('admin.announcements');
        $actif = $request->string('action') === 'activate';
        $this->announcements->setActive((int) $request->route('id'), $actif, $userId);

        return new JsonResponse(['active' => $actif]);
    }

    public function announcementDelete(Request $request): Response
    {
        $this->announcements->delete((int) $request->route('id'), $this->guard->requireAdmin('admin.announcements'));

        return new JsonResponse(['ok' => true]);
    }

    public function settings(): Response
    {
        $this->guard->requireAdmin('admin.settings');

        return new JsonResponse(['groups' => $this->present->clean($this->settings->groups())]);
    }

    /**
     * Enregistre des paramètres existants ; SiteSettingsService refuse toute
     * clé inconnue et journalise chaque modification, comme sur le site.
     */
    public function settingsUpdate(Request $request): Response
    {
        $userId = $this->guard->requireAdmin('admin.settings');
        $valeurs = $request->input('reglages', []);

        if (!is_array($valeurs)) {
            $valeurs = [];
        }

        $valeurs = array_filter($valeurs, static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);

        return new JsonResponse(['saved' => $this->settings->save($userId, $valeurs)]);
    }

    private function assertStaff(): int
    {
        $userId = $this->context->requireUserId();

        if (!$this->guard->isStaff()) {
            throw new ForbiddenException('Réservé à l’équipe.');
        }

        return $userId;
    }
}
