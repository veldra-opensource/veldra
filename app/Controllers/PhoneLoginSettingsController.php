<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PhoneLoginService;

/**
 * Réglages — activer ou retirer la connexion par confirmation sur téléphone.
 *
 * Le mot de passe est redemandé dans les deux sens : la fonction ouvre une
 * session sans mot de passe, une session de navigateur restée ouverte ne doit
 * pas suffire à l'activer.
 */
final class PhoneLoginSettingsController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly PhoneLoginService $phoneLogin,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    public function toggle(Request $request): Response
    {
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:255',
            'enabled' => 'nullable|string|max:1',
        ]);

        $userId = (int) $this->auth->id();
        $cle = 'phone-login:settings:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::MAX_ATTEMPTS)) {
            $this->auth->logout();

            return $this->redirect('/connexion');
        }

        if (!$this->auth->verifyPassword($userId, (string) $data['current_password'])) {
            if ($this->limiter->hit($cle, 900) >= self::MAX_ATTEMPTS) {
                $this->auth->logout();

                return $this->redirect('/connexion');
            }

            $this->flash('danger', 'Mot de passe incorrect.');

            return $this->redirect('/parametres/securite');
        }

        $this->limiter->clear($cle);

        if (($data['enabled'] ?? '') === '1') {
            $this->phoneLogin->enable($userId);
            $this->flash('success', 'Connexion par téléphone activée.');
        } else {
            $this->phoneLogin->disable($userId);
            $this->flash('success', 'Connexion par téléphone désactivée.');
        }

        return $this->redirect('/parametres/securite');
    }
}
