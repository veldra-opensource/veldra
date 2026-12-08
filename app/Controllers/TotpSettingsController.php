<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\StaffSecondFactorGuard;
use AtlasTorrent\Services\TotpService;
use AtlasTorrent\Support\LocalPath;
use AtlasTorrent\Support\QrCode;

/**
 * Réglages — double authentification par application (TOTP).
 *
 * Facultative pour un membre, obligatoire pour qui détient des droits
 * d'administration, de modération ou de staff : ceux-là ne peuvent ni la
 * désactiver, ni exercer ces droits sans elle (TwoFactorController).
 *
 * Activer ou désactiver exige le mot de passe actuel : une session ouverte ne
 * suffit pas à poser ou retirer un second facteur. Pour un compte staff qui
 * n'a pas encore de TOTP, il faut en plus un code de récupération
 * (StaffSecondFactorGuard) : le mot de passe seul ne lie pas un téléphone.
 *
 * Le secret en attente n'est montré et confirmable que dans la session qui l'a
 * créé : une autre session du même compte ne peut ni le lire ni le valider.
 */
final class TotpSettingsController extends Controller
{
    /** Essais de mot de passe ou de code avant de fermer la session. */
    private const MAX_ATTEMPTS = 5;

    /** Clé de session : compte dont cette session a démarré l'activation. */
    private const PENDING_KEY = 'totp_pending_for';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TotpService $totp,
        private readonly PermissionService $permissions,
        private readonly RateLimiter $limiter,
        private readonly ModerationLogService $log,
        private readonly StaffSecondFactorGuard $guard,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $userId = (int) $this->auth->id();
        $user = $this->auth->user();
        $pending = $this->ownsPending($userId) ? $this->totp->pendingSecret($userId) : null;

        return $this->render('settings.totp', [
            'title' => 'Double authentification',
            'active' => 'settings',
            'section' => 'securite',
            'enrolled' => $this->totp->isEnrolled($userId),
            'required' => $this->permissions->hasSensitive($userId),
            'needsRecoveryCode' => $this->guard->enrolmentNeedsRecoveryCode($userId),
            'pendingSecret' => $pending,
            'qr' => $pending !== null && $user !== null
                ? QrCode::svg(TotpService::uri($user->username, $pending), 240)
                : null,
            'retour' => $this->safeReturn($request->string('retour')),
        ])->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /** Génère un secret en attente et affiche son QR code. */
    public function start(Request $request): Response
    {
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:255',
            'recovery_code' => 'nullable|string|max:40',
            'retour' => 'nullable|string|max:255',
        ]);

        $userId = (int) $this->auth->id();
        $retour = $this->safeReturn((string) ($data['retour'] ?? ''));

        if ($this->guardAttempts('totp:start:' . $userId)) {
            return $this->redirect('/connexion');
        }

        if (!$this->auth->verifyPassword($userId, (string) $data['current_password'])) {
            $this->hit('totp:start:' . $userId);
            $this->flash('danger', 'Mot de passe incorrect.');

            return $this->redirect($this->page($retour));
        }

        try {
            $this->guard->assertCanBeginTotp($userId, (string) ($data['recovery_code'] ?? ''));
            $this->totp->begin($userId);
            $this->session->put(self::PENDING_KEY, $userId);
        } catch (ForbiddenException $refus) {
            $this->hit('totp:start:' . $userId);
            $this->flash('danger', $refus->getMessage());

            return $this->redirect($this->page($retour));
        }

        $this->limiter->clear('totp:start:' . $userId);

        return $this->redirect($this->page($retour));
    }

    /** Confirme l'activation avec un premier code. */
    public function confirm(Request $request): Response
    {
        $data = $this->validate($request, [
            'code' => 'required|string|max:20',
            'retour' => 'nullable|string|max:255',
        ]);

        $userId = (int) $this->auth->id();
        $retour = $this->safeReturn((string) ($data['retour'] ?? ''));
        $cle = 'totp:confirm:' . $userId;

        if ($this->guardAttempts($cle)) {
            return $this->redirect('/connexion');
        }

        if (!$this->ownsPending($userId)) {
            $this->flash('danger', 'Recommencez l’activation depuis cette page.');

            return $this->redirect($this->page($retour));
        }

        if (!$this->totp->confirm($userId, (string) $data['code'])) {
            $this->hit($cle);
            $this->flash('danger', 'Code incorrect. Vérifiez l’heure de votre téléphone et réessayez.');

            return $this->redirect($this->page($retour));
        }

        $this->limiter->clear($cle);
        $this->session->forget(self::PENDING_KEY);
        // L'activation vient de prouver la possession du second facteur : la
        // session est re-vérifiée, on ne redemande pas un code aussitôt.
        $this->session->put('2fa_verified_at', time());
        // Premier facteur posé sur un compte à droits sensibles : consigné, pour
        // qu'un second téléphone lié par quelqu'un qui connaît le mot de passe
        // laisse une trace que le propriétaire peut relire.
        if ($this->permissions->hasSensitive($userId)) {
            $this->log->record($userId, 'totp.enabled', 'user', $userId, 'Double authentification activée');
        }

        $this->flash('success', 'Double authentification activée.');

        return $this->redirect($retour !== '' ? $retour : '/parametres/double-authentification');
    }

    /** Désactive la double authentification (refusé au staff). */
    public function disable(Request $request): Response
    {
        $data = $this->validate($request, ['current_password' => 'required|string|max:255']);

        $userId = (int) $this->auth->id();
        $cle = 'totp:disable:' . $userId;

        if ($this->permissions->hasSensitive($userId)) {
            $this->flash('danger', 'La double authentification est obligatoire avec vos droits : elle ne peut pas être désactivée.');

            return $this->redirect('/parametres/double-authentification');
        }

        if ($this->guardAttempts($cle)) {
            return $this->redirect('/connexion');
        }

        if (!$this->auth->verifyPassword($userId, (string) $data['current_password'])) {
            $this->hit($cle);
            $this->flash('danger', 'Mot de passe incorrect.');

            return $this->redirect('/parametres/double-authentification');
        }

        $this->limiter->clear($cle);
        $this->totp->disable($userId);
        $this->flash('success', 'Double authentification désactivée.');

        return $this->redirect('/parametres/double-authentification');
    }

    /** Cette session a-t-elle démarré l'activation en attente de ce compte ? */
    private function ownsPending(int $userId): bool
    {
        return $this->session->get(self::PENDING_KEY) === $userId;
    }

    /** Vrai (et session fermée) si la clé a épuisé ses essais. */
    private function guardAttempts(string $cle): bool
    {
        if ($this->limiter->tooManyAttempts($cle, self::MAX_ATTEMPTS)) {
            $this->auth->logout();

            return true;
        }

        return false;
    }

    private function hit(string $cle): void
    {
        $this->limiter->hit($cle, 900);
    }

    private function page(string $retour): string
    {
        return '/parametres/double-authentification'
            . ($retour !== '' ? '?retour=' . rawurlencode($retour) : '');
    }

    /** Destination de retour bornée à un chemin local du site. */
    private function safeReturn(string $retour): string
    {
        return LocalPath::sanitize($retour, '');
    }
}
