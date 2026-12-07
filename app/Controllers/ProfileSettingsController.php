<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Models\User;
use AtlasTorrent\Services\AccountDeletionService;
use AtlasTorrent\Services\AccountService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\BadgeService;
use AtlasTorrent\Services\ReputationService;

/**
 * Réglages — présentation du profil : identité, avatar, bannière, signature.
 *
 * Séparé de SettingsController : gérer des images et changer des secrets sont
 * deux responsabilités distinctes, et les réunir faisait dépasser la taille de
 * fichier que le projet s'impose.
 */
final class ProfileSettingsController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly AccountService $account,
        private readonly AccountDeletionService $deletion,
        private readonly ReputationService $reputation,
        private readonly BadgeService $badges,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    /** Profil : avatar, bannière, signature. */
    public function profile(): Response
    {
        $user = $this->currentUser();

        return $this->render('settings.profile', $this->common('profil') + [
            'title' => 'Profil',
            'user' => $user,
            'badges' => $this->badges->forUser($user->id),
            'reputation' => $this->reputation->summaryFor($user->id),
        ]);
    }

    public function updateProfile(Request $request): Response
    {
        $user = $this->currentUser();

        $data = $this->validate($request, ['signature' => 'nullable|string|max:500']);

        $this->account->updateProfile(
            $user->id,
            $data['signature'] === null ? null : (string) $data['signature'],
        );

        $this->flash('success', 'Profil enregistré.');

        return $this->redirect('/parametres');
    }

    public function changeUsername(Request $request): Response
    {
        $user = $this->currentUser();
        $url = '/parametres/profil#pseudo';

        try {
            $data = $this->validate($request, [
                'username' => \AtlasTorrent\Validators\RegistrationValidator::USERNAME_RULE,
                'current_password' => 'required|string|max:255',
                'secret_code' => 'required|string|max:9',
            ]);
            if ($this->limiter->hit('change-username:' . $user->id, 900) > 5) {
                throw new ForbiddenException('Trop de tentatives. Réessayez dans quelques minutes.');
            }
            $this->account->changeUsername($user->id, $data['username'], $data['current_password'], $data['secret_code'], $this->auth);
        } catch (ValidationException $invalid) {
            $errors = $invalid->errors();
            $this->flash('danger', reset($errors)[0] ?? $invalid->getMessage());

            return $this->redirect($url);
        } catch (ForbiddenException $refusal) {
            $this->flash('danger', $refusal->getMessage());

            return $this->redirect($url);
        }

        $this->flash('success', 'Pseudo mis à jour. Utilisez-le lors de votre prochaine connexion.');

        return $this->redirect($url);
    }

    public function updateAvatar(Request $request): Response
    {
        $user = $this->currentUser();
        $file = $request->file('avatar');

        if ($file === null) {
            throw new ForbiddenException('Aucune image reçue.');
        }

        $this->account->updateAvatar($user->id, $file);
        $this->flash('success', 'Avatar mis à jour.');

        return $this->redirect('/parametres');
    }

    public function removeAvatar(): Response
    {
        $this->account->removeAvatar($this->currentUser()->id);
        $this->flash('success', 'Avatar retiré.');

        return $this->redirect('/parametres');
    }

    public function updateBanner(Request $request): Response
    {
        $user = $this->currentUser();
        $file = $request->file('banner');

        if ($file === null) {
            throw new ForbiddenException('Aucune image reçue.');
        }

        $this->account->updateBanner($user->id, $file);
        $this->flash('success', 'Bannière mise à jour.');

        return $this->redirect('/parametres');
    }

    public function removeBanner(): Response
    {
        $this->account->removeBanner($this->currentUser()->id);
        $this->flash('success', 'Bannière retirée.');

        return $this->redirect('/parametres');
    }

    /**
     * Ferme définitivement le compte.
     *
     * Les deux facteurs sont exigés : perdre son compte par un clic de trop, ou
     * parce qu'un poste est resté ouvert, serait irréparable.
     */
    public function destroy(Request $request): Response
    {
        $data = $this->validate($request, [
            'password' => 'required|string|max:255',
            'secret_code' => 'required|string|max:9',
            'confirmation' => 'required|string|max:32',
        ], [
            'confirmation.required' => 'Recopiez votre pseudo pour confirmer.',
        ]);

        $user = $this->currentUser();

        // Recopier son pseudo n'est pas une sécurité — les deux secrets le
        // sont. C'est un temps d'arrêt : on ne supprime pas son compte par
        // habitude de cliquer.
        if ((string) $data['confirmation'] !== $user->username) {
            $this->flash('danger', 'Le pseudo saisi ne correspond pas.');

            return $this->redirect('/parametres#suppression');
        }

        try {
            $this->deletion->delete(
                $user->id,
                (string) $data['password'],
                (string) $data['secret_code'],
            );
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres#suppression');
        }

        $this->auth->logout();

        return $this->redirect('/connexion?compte-supprime=1');
    }

    private function currentUser(): User
    {
        return $this->auth->user() ?? throw new ForbiddenException();
    }

    /**
     * @return array<string, mixed>
     */
    private function common(string $section): array
    {
        return ['active' => 'settings', 'section' => $section];
    }
}
