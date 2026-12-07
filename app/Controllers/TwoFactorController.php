<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Middleware\RequirePermission;

/**
 * Re-vérification du mot de passe pour les routes sensibles.
 *
 * Saisie d'un facteur supplémentaire quand une session à privilèges franchit
 * le seuil de fraîcheur : la vérification n'est pas une seconde connexion,
 * elle refuse simplement de laisser une session vieillir sans repasser par le
 * mot de passe (en attendant la double authentification TOTP du staff).
 */
final class TwoFactorController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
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

        return $this->render('admin.verify', [
            'title' => 'Vérification du mot de passe',
            'retour' => $this->safeReturn($request->string('retour')),
        ]);
    }

    public function verify(Request $request): Response
    {
        $data = $this->validate($request, [
            'password' => 'required|string|max:255',
            'retour' => 'nullable|string|max:255',
        ]);

        $userId = (int) $this->auth->id();

        if ($userId === 0 || !$this->auth->verifyPassword($userId, (string) $data['password'])) {
            $this->flash('error', 'Mot de passe incorrect.');

            return $this->redirect(
                '/administration/verifier?retour=' . rawurlencode($this->safeReturn($request->string('retour')))
            );
        }

        $this->session->put('2fa_verified_at', time());

        return $this->redirect($this->safeReturn($request->string('retour')));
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
