<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Auth;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\Auth\IntendedDestination;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\InvitationService;
use AtlasTorrent\Services\LoginGate;
use AtlasTorrent\Services\Migration\MigrationLink;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Validators\CredentialsInput;

/**
 * Connexion.
 *
 * Pseudo et mot de passe (FEATURES.md).
 */
final class LoginController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly InvitationService $invitations,
        private readonly LoginGate $gate,
        private readonly SettingRepository $settingRepository,
        private readonly \AtlasTorrent\Services\RememberLoginService $remember,
        private readonly IntendedDestination $intended,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session);
    }

    public function show(Request $request): Response
    {
        // La suppression détruit la session avec le compte : le message ne peut
        // pas voyager en flash, il arrive donc par l'URL. Sa seule présence
        // n'apprend rien à un tiers — il n'y a aucun pseudo dedans.
        if ($request->query('compte-supprime') !== null) {
            $this->flash('success', 'Votre compte a été supprimé. Merci d’être passé par Veldra.');
        }

        return $this->render('auth.login', [
            'title' => 'Connexion',
            // Posé par VerifyCsrfToken quand la session n'est jamais revenue :
            // le message ne pouvait pas passer par un flash, faute de session
            // pour le porter.
            'cookiesBloques' => $request->query('cookies') === 'bloques',
            'registrationOpen' => $this->invitations->registrationOpen(),
            'inviteOnly' => $this->invitations->inviteOnly(),
            'previewUser' => $this->settingRepository->boolean('site.preview_user', false),
            'migrationUrl' => MigrationLink::normalize((string) $this->config->get('migration.public_url', '')),
        ]);
    }

    public function authenticate(Request $request): Response
    {
        $data = Validator::make(
            CredentialsInput::normalize($request->all()),
            CredentialsInput::loginRules(),
            CredentialsInput::loginMessages(),
        )->validate();

        try {
            $userId = $this->gate->check(
                $request,
                (string) $data['username'],
                (string) $data['password'],
            );
        } catch (ForbiddenException $refus) {
            return $this->reject($request, $refus->getMessage());
        }

        $this->remember->clear();
        $this->auth->login($userId);
        if ($request->string('remember') === '1') {
            $this->remember->issue($userId);
        }

        return $this->redirect($this->intended->take());
    }

    public function logout(): Response
    {
        $this->auth->logout();

        return $this->redirect('/');
    }

    private function reject(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            return $this->json(['message' => $message], 422);
        }

        $this->flash('danger', $message);

        // Le pseudo est réaffiché pour éviter une double saisie ; le mot
        // de passe n'est jamais renvoyé au navigateur.
        $this->session->flash('old', ['username' => $request->string('username')]);

        return $this->redirect('/connexion');
    }
}
