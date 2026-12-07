<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api\Mobile;

use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\LoginSuccessLimit;
use AtlasTorrent\Services\LoginThrottle;
use AtlasTorrent\Services\Mobile\MobileGuard;
use AtlasTorrent\Services\Mobile\MobileAchievementService;
use AtlasTorrent\Services\Mobile\MobileQrLoginService;
use AtlasTorrent\Services\Mobile\MobileSessionService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\MaintenanceService;
use AtlasTorrent\Services\Torrent\UploadEligibilityService;
use AtlasTorrent\Validators\CredentialsInput;

/**
 * Connexion de l'application mobile.
 *
 * Mêmes trois facteurs que le site (pseudo, mot de passe, code secret), mêmes
 * garde-fous : blocage après trop d'échecs par pseudo et par origine,
 * plafond de connexions réussies, maintenance. Seule différence : au lieu
 * d'ouvrir une session de navigateur, on délivre un jeton de session mobile.
 */
final class MobileAuthController
{
    /** Message unique en cas d'échec : aucune nuance sur le facteur faux (SECURITY.md). */
    private const FAILURE_MESSAGE = 'Identifiants incorrects.';

    public function __construct(
        private readonly AuthService $auth,
        private readonly LoginThrottle $throttle,
        private readonly LoginSuccessLimit $successLimit,
        private readonly MaintenanceService $maintenance,
        private readonly PermissionService $permissions,
        private readonly UserRepository $users,
        private readonly MobileSessionService $sessions,
        private readonly ApiContext $context,
        private readonly UploadEligibilityService $eligibility,
        private readonly MobileQrLoginService $qr,
        private readonly MobileAchievementService $achievements,
    ) {
    }

    /**
     * Pseudo du compte auquel un QR code donnerait accès, sans le consommer :
     * l'application le fait confirmer avant de se connecter.
     */
    public function qrPreview(Request $request): Response
    {
        if (($refus = $this->qrGate($request)) !== null) {
            return $refus;
        }

        $userId = $this->qr->peek($request->string('code'));

        if ($userId === null) {
            $this->throttle->recordOriginFailure($request);

            return $this->refus(401, 'qr_invalide', 'Ce QR code a expiré ou a déjà servi. Générez-en un nouveau sur le site.');
        }

        return new JsonResponse(['username' => $this->users->findById($userId)?->username ?? '']);
    }

    /**
     * Connexion par QR code : le code est consommé, une session mobile
     * est ouverte, exactement comme après la saisie des trois facteurs.
     */
    public function qrLogin(Request $request): Response
    {
        if (($refus = $this->qrGate($request)) !== null) {
            return $refus;
        }

        $userId = $this->qr->consume($request->string('code'));

        if ($userId === null) {
            $this->throttle->recordOriginFailure($request);

            return $this->refus(401, 'qr_invalide', 'Ce QR code a expiré ou a déjà servi. Générez-en un nouveau sur le site.');
        }

        if ($this->maintenance->isMaintenance() && !$this->permissions->has($userId, 'admin.access')) {
            return $this->refus(503, 'maintenance', 'Le site est en maintenance. Réessayez dans un moment.');
        }

        $session = $this->sessions->open($userId, mb_substr($request->string('device'), 0, 60));
        $this->achievements->unlock($userId, MobileAchievementService::FIRST_LOGIN);
        $this->achievements->unlock($userId, MobileAchievementService::QR_LOGIN);

        return new JsonResponse([
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
            'user' => $this->profile($userId),
        ]);
    }

    /**
     * Refus communs aux deux étapes du QR code : application désactivée,
     * ou origine qui accumule les codes faux (balayage).
     */
    private function qrGate(Request $request): ?Response
    {
        if (!$this->sessions->enabled()) {
            return $this->refus(503, 'mobile_desactive', 'La connexion depuis l’application est désactivée pour le moment.');
        }

        if ($this->throttle->originBlocked($request)) {
            return $this->refus(429, 'trop_de_tentatives', 'Trop de tentatives. Réessayez dans quelques minutes.');
        }

        return null;
    }

    public function login(Request $request): Response
    {
        if (!$this->sessions->enabled()) {
            return $this->refus(503, 'mobile_desactive', 'La connexion depuis l’application est désactivée pour le moment.');
        }

        $data = Validator::make(CredentialsInput::normalize($request->all()), [
            'username' => 'required|string|max:32',
            'password' => 'required|string|max:255',
            'secret_code' => 'required|integer|range:0,' . AuthService::SECRET_CODE_MAX,
            'device' => 'nullable|string|max:60',
        ], [
            'username.required' => 'Renseignez votre pseudo.',
            'password.required' => 'Renseignez votre mot de passe.',
            'secret_code.required' => 'Renseignez votre code secret.',
            'secret_code.integer' => 'Le code secret ne contient que des chiffres.',
            'secret_code.range' => 'Le code secret doit être compris entre 0 et ' . AuthService::SECRET_CODE_MAX . '.',
        ])->validate();

        $username = (string) $data['username'];
        $isPreview = $this->users->findByUsername($username)?->isPreview ?? false;

        if (!$isPreview && !$this->throttle->admitPasswordAttempt($username, $request)) {
            $attente = $this->throttle->secondsUntilRetry($username);

            return new JsonResponse([
                'error' => 'trop_de_tentatives',
                'message' => sprintf(
                    'Ce compte est bloqué après %d tentatives. Réessayez dans %d minutes.',
                    $this->throttle->maxAttempts(),
                    (int) ceil($attente / 60),
                ),
                'retry_after' => $attente,
            ], 429, ['Retry-After' => (string) $attente]);
        }

        $userId = $this->auth->verifyCredentials($username, (string) $data['password'], (string) $data['secret_code']);

        if ($userId === null) {
            if (!$isPreview) {
                $this->throttle->recordPasswordFailure($request);
            }

            return $this->refus(401, 'identifiants_incorrects', self::FAILURE_MESSAGE);
        }

        $this->throttle->clear($username);

        if ($this->maintenance->isMaintenance() && !$this->permissions->has($userId, 'admin.access')) {
            return $this->refus(503, 'maintenance', 'Le site est en maintenance. Réessayez dans un moment.');
        }

        // Même plafond anti-aspiration que la connexion web : un robot qui se
        // reconnecte en boucle est arrêté, quel que soit le client qu'il imite.
        if (!$isPreview) {
            if (!$this->successLimit->admit($username)) {
                return $this->refus(429, 'trop_de_connexions', 'Trop de connexions réussies récemment. Réessayez dans un moment.');
            }
        }

        $session = $this->sessions->open($userId, (string) ($data['device'] ?? ''));
        $this->achievements->unlock($userId, MobileAchievementService::FIRST_LOGIN);

        return new JsonResponse([
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
            'user' => $this->profile($userId),
        ]);
    }

    /**
     * Ferme la session présentée : le jeton cesse immédiatement de fonctionner.
     */
    public function logout(): Response
    {
        $sessionId = $this->context->mobileSessionId();

        if ($sessionId !== null) {
            $this->sessions->close($sessionId, $this->context->requireUserId());
        }

        return new JsonResponse(['ok' => true]);
    }

    public function me(): Response
    {
        $userId = $this->context->requireUserId();

        // Une session mobile valide prouve l'usage de l'application : les
        // membres connectés avant l'arrivée des succès reçoivent le leur.
        $this->achievements->unlock($userId, MobileAchievementService::FIRST_LOGIN);

        return new JsonResponse(['user' => $this->profile($userId)]);
    }

    /**
     * Appareils connectés au compte, pour pouvoir en déconnecter un.
     */
    public function sessions(): Response
    {
        $courante = $this->context->mobileSessionId();
        $liste = array_map(static fn (array $s): array => [
            'id' => (int) $s['id'],
            'device' => (string) $s['device_name'],
            'created_at' => (string) $s['created_at'],
            'expires_at' => (string) $s['expires_at'],
            'current' => (int) $s['id'] === $courante,
        ], $this->sessions->activeFor($this->context->requireUserId()));

        return new JsonResponse(['sessions' => $liste]);
    }

    public function revoke(Request $request): Response
    {
        $this->sessions->close((int) $request->route('id'), $this->context->requireUserId());

        return new JsonResponse(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(int $userId): array
    {
        $user = $this->users->findById($userId) ?? throw new NotFoundException('Compte introuvable.');
        $publication = $this->eligibility->check($userId);

        return [
            'id' => $user->id,
            'username' => $user->username,
            'role' => $publication['role'],
            'level' => $user->level,
            'ratio' => $user->ratio(),
            'uploaded' => $user->effectiveUpload(),
            'downloaded' => $user->downloaded,
            'bonus_points' => $user->bonusPoints,
            'restricted' => $user->isRestricted(),
            'read_only' => $user->isPreview,
            // Affichage seulement : chaque route d'administration revérifie.
            'staff' => array_reduce(
                MobileGuard::STAFF_PERMISSIONS,
                fn (bool $acc, string $permission): bool => $acc || $this->permissions->has($userId, $permission),
                false,
            ),
            'created_at' => $user->createdAt,
        ];
    }

    private function refus(int $status, string $code, string $message): Response
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }
}
