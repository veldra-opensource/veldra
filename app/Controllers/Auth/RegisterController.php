<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Auth;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\InvitationService;
use AtlasTorrent\Validators\RegistrationValidator;

/**
 * Inscription.
 *
 * Sans adresse email (FEATURES.md) : pseudo, mot de passe et acceptation du
 * règlement. Les codes de récupération, seule voie de secours, doivent être
 * confirmés comme conservés avant de passer à la connexion.
 */
final class RegisterController extends Controller
{
    /** Clé de session portant les codes de récupération à afficher une fois. */
    private const RECOVERY_KEY = '__recovery_codes';
    private const EXPORT_KEY = '__credential_export_id';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly RegistrationValidator $validator,
        private readonly InvitationService $invitations,
    ) {
        parent::__construct($view, $session);
    }

    public function show(Request $request): Response
    {
        if (!$this->invitations->registrationOpen()) {
            return $this->render('auth.closed', ['title' => 'Inscriptions fermées']);
        }

        // Un code passé dans l'URL préremplit le champ : une invitation se
        // transmet en lien, pas en consigne de recopie.
        $code = trim((string) $request->query('code', ''));

        return $this->render('auth.register', [
            'title' => 'Inscription',
            'inviteOnly' => $this->invitations->inviteOnly(),
            'inviteCode' => preg_match('/^[A-Za-z0-9]{0,40}$/', $code) === 1 ? $code : '',
        ]);
    }

    public function store(Request $request): Response
    {
        if (!$this->invitations->registrationOpen()) {
            $this->flash('danger', 'Les inscriptions sont fermées.');

            return $this->redirect('/inscription');
        }

        $data = $this->validator->validate($request->all());

        // L'invitation est vérifiée avant la création du compte, puis consommée
        // après : la vérifier seulement après créerait un compte qu'aucune
        // invitation ne couvre si le code venait d'être utilisé.
        $invitation = null;

        if ($this->invitations->inviteOnly()) {
            $invitation = $this->invitations->verify((string) $request->string('invite_code'));

            if ($invitation === null) {
                $this->flash('danger', 'Cette invitation est invalide, expirée ou déjà utilisée.');
                $this->session->flash('old', ['username' => (string) $data['username']]);

                return $this->redirect('/inscription');
            }
        }

        if (UserRepository::isReserved((string) $data['username'])) {
            $this->flash('danger', 'Ce pseudo est réservé.');
            $this->session->flash('old', ['username' => (string) $data['username']]);

            return $this->redirect('/inscription');
        }

        if ($this->users->usernameExists((string) $data['username'])) {
            $this->flash('danger', 'Ce pseudo est déjà pris.');
            $this->session->flash('old', ['username' => (string) $data['username']]);

            return $this->redirect('/inscription');
        }

        try {
            $codes = $this->auth->register(
                (string) $data['username'],
                (string) $data['password'],
                completeRegistration: function (int $userId) use ($invitation): void {
                    if ($invitation !== null && !$this->invitations->consume((string) $invitation['code'], $userId)) {
                        throw new ForbiddenException('Cette invitation est invalide, expirée ou déjà utilisée.');
                    }

                    $credit = $this->invitations->defaultInvites();
                    if ($credit > 0) {
                        $this->users->setInvites($userId, $credit);
                    }
                },
            );
        } catch (ForbiddenException $exception) {
            $this->flash('danger', $exception->getMessage());
            $this->session->flash('old', ['username' => (string) $data['username']]);

            return $this->redirect('/inscription');
        }

        // Les codes ne sont lisibles qu'une fois : ils transitent par un flash
        // de session et ne sont jamais réaffichables ensuite.
        $this->session->flash(self::RECOVERY_KEY, $codes);
        $exportId = $request->string('credential_export_id');
        if (preg_match('/\A[a-f0-9]{32}\z/', $exportId) === 1) {
            $this->session->flash(self::EXPORT_KEY, $exportId);
        }

        return $this->redirect('/inscription/codes-de-recuperation');
    }

    /**
     * Affiche les codes de récupération, une seule fois.
     */
    public function recoveryCodes(): Response
    {
        $codes = $this->session->getFlash(self::RECOVERY_KEY);

        if (!is_array($codes) || $codes === []) {
            return $this->redirect('/connexion');
        }

        return $this->render('auth.recovery-codes', [
            'title' => 'Codes de récupération',
            'codes' => $codes,
            'credentialExportId' => $this->session->getFlash(self::EXPORT_KEY),
        ])->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /**
     * Confirmation de la conservation des codes de récupération.
     *
     * Les codes ne s'affichent qu'une fois : la page exige donc une case
     * cochée avant de laisser partir, côté navigateur (`required`) comme côté
     * serveur.
     */
    public function confirmRecoveryCodes(Request $request): Response
    {
        if ($request->string('saved') !== '1') {
            $this->flash('danger', 'Confirmez que vous avez conservé vos codes de récupération.');
        }

        return $this->redirect('/connexion');
    }
}
