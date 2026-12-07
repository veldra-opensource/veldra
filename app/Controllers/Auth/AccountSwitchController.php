<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Auth;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AccountSwitchService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\LoginGate;
use AtlasTorrent\Validators\CredentialsInput;

/**
 * Bouton « Switch » : connecter un autre compte, puis passer de l'un à
 * l'autre sans retaper ses identifiants.
 *
 * Ajouter un compte exige les trois facteurs et passe par les mêmes contrôles
 * que la connexion (LoginGate). Basculer n'exige rien de plus qu'un clic,
 * protégé par le jeton CSRF.
 */
final class AccountSwitchController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly AccountSwitchService $switcher,
        private readonly LoginGate $gate,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        return $this->render('auth.accounts', [
            'title' => 'Changer de compte',
            'active' => 'accounts',
            'otherAccounts' => $this->switcher->otherAccounts(),
            'canAddAccount' => $this->switcher->canAddAccount(),
            'maxAccounts' => AccountSwitchService::MAX_ACCOUNTS,
        ]);
    }

    public function add(Request $request): Response
    {
        if (!$this->switcher->canAddAccount()) {
            return $this->refuse(sprintf(
                'Vous avez déjà %d comptes connectés : retirez-en un avant d’en ajouter un autre.',
                AccountSwitchService::MAX_ACCOUNTS,
            ));
        }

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
            $this->session->flash('old', ['username' => $request->string('username')]);

            return $this->refuse($refus->getMessage());
        }

        if ($userId === $this->auth->id()) {
            return $this->refuse('Ce compte est déjà celui que vous utilisez.');
        }

        $this->switcher->addVerified($userId);
        $this->flash('success', 'Compte ajouté. Vous utilisez maintenant ' . $this->currentName() . '.');

        return $this->redirect('/');
    }

    public function switch(Request $request): Response
    {
        $data = $this->validate($request, ['account' => 'required|integer']);

        if (!$this->switcher->switchTo((int) $data['account'])) {
            return $this->refuse('Ce compte doit être reconnecté : ses identifiants ont changé ou il n’est plus connecté ici.');
        }

        $this->flash('success', 'Vous utilisez maintenant ' . $this->currentName() . '.');

        return $this->redirect('/');
    }

    public function remove(Request $request): Response
    {
        $data = $this->validate($request, ['account' => 'required|integer']);

        $this->switcher->remove((int) $data['account']);
        $this->flash('success', 'Compte retiré de ce navigateur.');

        return $this->redirect('/comptes');
    }

    private function currentName(): string
    {
        return $this->auth->user()?->username ?? '';
    }

    private function refuse(string $message): Response
    {
        $this->flash('danger', $message);

        return $this->redirect('/comptes');
    }
}
