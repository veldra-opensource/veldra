<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\TotpService;
use AtlasTorrent\Middleware\RequirePermission;

/**
 * Re-vérification en deux étapes (code TOTP) pour les routes sensibles.
 *
 * Saisie d'un facteur supplémentaire quand une session à privilèges franchit
 * le seuil de fraîcheur : la vérification n'est pas une seconde connexion,
 * elle refuse simplement de laisser une session vieillir sans repasser par le
 * code de l'application d'authentification.
 */
final class TwoFactorController extends Controller
{
    /** Essais de code avant de fermer la session. */
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TotpService $totp,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        // Déjà vérifiée récemment : rien à redemander, on renvoie d'où l'on
        // venait — la redirection a pu être rechargée après coup.
        if ($this->fresh()) {
            return $this->redirect($this->safeReturn($request->string('retour')));
        }

        // La double authentification est obligatoire pour exercer ces droits :
        // sans elle, on mène d'abord à son activation.
        if (!$this->totp->isEnrolled((int) $this->auth->id())) {
            return $this->redirect('/parametres/double-authentification?retour='
                . rawurlencode($this->safeReturn($request->string('retour'))));
        }

        return $this->render('admin.verify', [
            'title' => 'Vérification en deux étapes',
            'retour' => $this->safeReturn($request->string('retour')),
        ]);
    }

    public function verify(Request $request): Response
    {
        $data = $this->validate($request, [
            'code' => 'required|string|max:20',
            'retour' => 'nullable|string|max:255',
        ]);

        $userId = (int) $this->auth->id();
        $retour = $this->safeReturn($request->string('retour'));
        $cle = 'totp:verify:' . $userId;

        // Un code à six chiffres se devine : les essais sont comptés, et la
        // session se ferme au-delà.
        if ($this->limiter->tooManyAttempts($cle, self::MAX_ATTEMPTS)) {
            $this->auth->logout();

            return $this->redirect('/connexion');
        }

        if ($userId === 0 || !$this->totp->verify($userId, (string) $data['code'])) {
            $essais = $this->limiter->hit($cle, 900);

            if ($essais >= self::MAX_ATTEMPTS) {
                $this->auth->logout();

                return $this->redirect('/connexion');
            }

            $this->flash('error', 'Code incorrect ou déjà utilisé.');

            return $this->redirect('/administration/verifier?retour=' . rawurlencode($retour));
        }

        $this->limiter->clear($cle);
        $this->session->put('2fa_verified_at', time());

        return $this->redirect($retour);
    }

    /**
     * La session a-t-elle été re-vérifiée récemment ?
     */
    private function fresh(): bool
    {
        $verifiedAt = $this->session->get('2fa_verified_at');

        return is_int($verifiedAt) && $verifiedAt > time() - RequirePermission::TWO_FACTOR_TTL_SECONDS;
    }

    /**
     * Destination de retour, bornée à un chemin local du site.
     *
     * Une URL absolue dans `retour` serait une redirection ouverte : le
     * formulaire la refuse, le contrôleur aussi.
     */
    private function safeReturn(string $retour): string
    {
        $retour = trim($retour);

        if ($retour === '' || $retour[0] !== '/' || str_starts_with($retour, '//') || str_contains($retour, '://')) {
            return '/administration';
        }

        return mb_substr($retour, 0, 255);
    }
}
