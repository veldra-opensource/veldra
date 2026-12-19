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
use AtlasTorrent\Services\AccountService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PhoneLoginService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Services\StaffSecondFactorGuard;

/**
 * Réglages — sécurité et préférences.
 *
 * La présentation du profil relève de ProfileSettingsController, les clés
 * d'accès de AccessSettingsController : trois responsabilités distinctes, qui
 * réunies dépasseraient la taille de fichier que le projet s'impose.
 *
 * Une section par onglet, chacune avec sa propre URL : un formulaire soumis
 * ramène sur sa section, et un lien direct vers « Sécurité » reste partageable.
 *
 * Les opérations sensibles exigent le mot de passe actuel ; la vérification est
 * faite par AccountService, jamais ici.
 */
final class SettingsController extends Controller
{
    /** Clé de session portant les codes de récupération à afficher une fois. */
    private const RECOVERY_KEY = '__new_recovery_codes';

    /** Groupes de préférences : onglet et URL de retour. */
    private const PREFERENCE_SECTIONS = [
        'notifications' => ['tab' => 'notifications', 'url' => '/parametres/notifications'],
        'privacy' => ['tab' => 'confidentialite', 'url' => '/parametres/confidentialite'],
        'push' => ['tab' => 'notifications', 'url' => '/parametres/notifications'],
    ];

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly AccountService $account,
        private readonly PreferenceService $preferences,
        private readonly RecoveryCodeService $recoveryCodes,
        private readonly PhoneLoginService $phoneLogin,
        private readonly StaffSecondFactorGuard $staffGuard,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    /** Sécurité : mot de passe, codes de récupération. */
    public function security(): Response
    {
        return $this->render('settings.security', [
            'title' => 'Sécurité',
            'active' => 'settings',
            'section' => 'securite',
            'remainingCodes' => $this->recoveryCodes->remainingFor($this->userId()),
            'phoneLogin' => $this->phoneLogin->isEnabled($this->userId()),
            // Compte staff : 'totp' ou 'recovery', la preuve exigée en plus du mot de passe.
            'regenerationProof' => $this->staffGuard->regenerationProof($this->userId()),
            // Affichés une seule fois, juste après régénération.
            'newCodes' => $this->session->getFlash(self::RECOVERY_KEY),
        ]);
    }

    public function changePassword(Request $request): Response
    {
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:255',
            'password' => 'required|string|min:' . AccountService::PASSWORD_MIN . '|max:255|confirmed',
        ], [
            'password.min' => 'Le nouveau mot de passe doit faire au moins ' . AccountService::PASSWORD_MIN . ' caractères.',
            'password.confirmed' => 'Les deux nouveaux mots de passe ne correspondent pas.',
        ]);

        $userId = $this->userId();

        return $this->guarded(
            function () use ($userId, $data): void {
                $this->account->changePassword($userId, (string) $data['current_password'], (string) $data['password']);
                $this->auth->login($userId);
            },
            'Mot de passe modifié.',
        );
    }

    public function regenerateRecoveryCodes(Request $request): Response
    {
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:255',
            'proof' => 'nullable|string|max:40',
        ]);

        $userId = $this->userId();

        // Compte staff : le mot de passe seul ne doit pas fabriquer un lot de
        // codes neufs (qui permettrait ensuite de lier un téléphone). La preuve
        // n'est examinée qu'après le mot de passe, pour qu'une session volée ne
        // puisse pas brûler les codes ; les échecs sont comptés.
        if ($this->staffGuard->regenerationProof($userId) !== 'none') {
            $cle = 'recovery:regenerate:' . $userId;

            if ($this->limiter->tooManyAttempts($cle, 5)) {
                $this->auth->logout();

                return $this->redirect('/connexion');
            }

            if (!$this->auth->verifyPassword($userId, (string) $data['current_password'])) {
                $this->limiter->hit($cle, 900);
                $this->flash('danger', 'Mot de passe incorrect.');

                return $this->redirect('/parametres/securite');
            }

            try {
                $this->staffGuard->assertCanRegenerateCodes($userId, (string) ($data['proof'] ?? ''));
            } catch (ForbiddenException $refus) {
                $this->limiter->hit($cle, 900);
                $this->flash('danger', $refus->getMessage());

                return $this->redirect('/parametres/securite');
            }

            $this->limiter->clear($cle);
        }

        try {
            $codes = $this->account->regenerateRecoveryCodes(
                $this->userId(),
                (string) $data['current_password'],
            );
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres/securite');
        }

        $this->session->flash(self::RECOVERY_KEY, $codes);
        $this->flash('warning', 'Nouveaux codes générés. Les anciens ne valent plus rien.');

        return $this->redirect('/parametres/securite');
    }

    /** Notifications : ce qui déclenche une alerte. */
    public function notifications(): Response
    {
        $userId = $this->userId();

        return $this->render('settings.preferences', [
            'title' => 'Notifications',
            'active' => 'settings',
            'section' => 'notifications',
            'group' => 'notifications',
            'heading' => 'Notifications',
            'intro' => 'Choisissez ce qui doit vous alerter. Ce que vous désactivez reste '
                . 'inscrit dans votre historique, déjà marqué comme lu : vous pouvez '
                . 'toujours le retrouver, la cloche ne sonne simplement pas. '
                . 'La cloche regroupe les événements d’une même conversation.',
            'definitions' => $this->preferences->group('notifications'),
            'groupes' => $this->preferences->notificationGroups(),
            'titresGroupes' => \AtlasTorrent\Services\NotificationService::GROUPS,
            'values' => $this->preferences->allFor($userId),
            // Préférences push : mêmes valeurs, même page.
            'pushDefinitions' => $this->preferences->group('push'),
            'pushValues' => $this->preferences->allFor($userId),
        ]);
    }

    /**
     * Enregistre une préférence d'affichage isolée, depuis le menu de thème.
     *
     * Répond sans contenu : le menu applique déjà le changement à l'écran, et
     * recharger la page à chaque bascule ferait perdre le fil de ce qu'on
     * regardait. Bornée au groupe « affichage » — le menu ne doit pas pouvoir
     * écrire une préférence de notification ou de confidentialité.
     */
    public function quickSet(Request $request): Response
    {
        $data = $this->validate($request, [
            'key' => 'required|string|max:60',
            'value' => 'required|string|max:200',
        ]);

        $clef = (string) $data['key'];

        if (!array_key_exists($clef, $this->preferences->group('display'))) {
            throw new ForbiddenException('Cette préférence ne se règle pas ici.');
        }

        $this->preferences->set($this->userId(), $clef, (string) $data['value']);

        return new Response('', 204);
    }

    /** Confidentialité : qui peut vous joindre, ce qui est visible. */
    public function privacy(): Response
    {
        return $this->preferenceSection(
            'privacy',
            'Confidentialité',
            'Veldra n’enregistre ni adresse IP, ni historique de navigation, ni recherche. Ces réglages portent sur ce que les autres membres voient de vous.',
        );
    }

    /** Enregistre un groupe de préférences. */
    public function savePreferences(Request $request): Response
    {
        $groupe = $request->string('group');

        if (!isset(self::PREFERENCE_SECTIONS[$groupe])) {
            throw new ForbiddenException('Section de réglages inconnue.');
        }

        $this->preferences->saveGroup($this->userId(), $groupe, $request->all());

        // Le groupe push est sauvé en même temps que les notifications : il
        // vit sur la même page et un seul formulaire les porte tous les deux.
        if ($groupe === 'notifications') {
            $this->preferences->saveGroup($this->userId(), 'push', $request->all());
        }

        $this->flash('success', 'Réglages enregistrés.');

        return $this->redirect(self::PREFERENCE_SECTIONS[$groupe]['url']);
    }

    /**
     * Rendu commun aux trois sections de préférences.
     *
     * Elles n'ont pas de structure propre : seul le catalogue change.
     */
    private function preferenceSection(string $group, string $heading, string $intro): Response
    {
        return $this->render('settings.preferences', [
            'title' => $heading,
            'active' => 'settings',
            'section' => self::PREFERENCE_SECTIONS[$group]['tab'],
            'group' => $group,
            'heading' => $heading,
            'intro' => $intro,
            'definitions' => $this->preferences->group($group),
            // Les notifications sont assez nombreuses pour qu'une liste à plat
            // devienne illisible : elles arrivent rangées par domaine.
            'groupes' => $group === 'notifications' ? $this->preferences->notificationGroups() : null,
            'titresGroupes' => \AtlasTorrent\Services\NotificationService::GROUPS,
            'values' => $this->preferences->allFor($this->userId()),
        ]);
    }

    /**
     * Exécute une opération sensible en ramenant au formulaire en cas de refus.
     *
     * Un mot de passe erroné est une erreur de saisie, pas une intrusion :
     * la traiter comme une page 403 ferait perdre le formulaire et le contexte.
     *
     * @param callable(): void $operation
     */
    private function guarded(callable $operation, string $success): Response
    {
        try {
            $operation();
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres/securite');
        }

        $this->flash('success', $success);

        return $this->redirect('/parametres/securite');
    }

    private function userId(): int
    {
        return $this->auth->id() ?? throw new ForbiddenException();
    }
}
