<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Auth;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\SupportRequestRepository;
use AtlasTorrent\Services\AccountRecoveryService;
use AtlasTorrent\Services\LoginThrottle;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;

/**
 * Récupération d'un compte, sans email.
 *
 * Toutes les tentatives passent par la même limitation que la connexion : c'est
 * elle, et non la longueur du code secret, qui rend un essai exhaustif
 * impraticable. Sans elle, huit chiffres tomberaient en quelques heures.
 *
 * Les messages d'erreur ne distinguent jamais « pseudo inconnu » de « preuve
 * fausse » (SECURITY.md) : la nuance dirait à un attaquant quels comptes
 * existent.
 */
final class RecoveryController extends Controller
{
    /** Demandes d'aide acceptées par pseudo et par jour. */
    private const MAX_REQUESTS_PER_DAY = 3;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AccountRecoveryService $recovery,
        private readonly SupportRequestRepository $support,
        private readonly LoginThrottle $throttle,
        private readonly NotificationService $notifications,
        private readonly PermissionService $permissions,
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Page d'aiguillage : qu'avez-vous perdu ?
     */
    public function choose(): Response
    {
        return $this->render('auth.recovery-choice', ['title' => 'Compte inaccessible']);
    }

    public function showPasswordReset(): Response
    {
        return $this->render('auth.recovery-password', [
            'title' => 'Réinitialiser le mot de passe',
        ]);
    }

    /**
     * Mot de passe oublié : preuve par un code de récupération.
     */
    public function resetPassword(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'username' => 'required|string|max:32',
            'proof' => 'required|string|max:120',
            'password' => 'required|string|min:12|max:255|confirmed',
        ], [
            'username.required' => 'Renseignez votre pseudo.',
            'proof.required' => 'Renseignez un code de récupération.',
            'password.min' => 'Le nouveau mot de passe doit faire au moins 12 caractères.',
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
        ])->validate();

        $username = (string) $data['username'];

        if ($this->throttle->tooManyAttempts($username, $request)) {
            return $this->reject($request, '/mot-de-passe-oublie', $this->throttleMessage($username));
        }

        $preuve = trim((string) $data['proof']);

        try {
            $this->recovery->resetPasswordWithRecoveryCode($username, $preuve, (string) $data['password']);
        } catch (ForbiddenException $refus) {
            $this->throttle->recordFailure($username, $request);

            return $this->reject($request, '/mot-de-passe-oublie', $refus->getMessage());
        }

        $this->throttle->clear($username);
        $this->flash('success', 'Mot de passe changé. Toutes les sessions ouvertes ont été fermées.');

        return $this->redirect('/connexion');
    }

    public function showSupport(): Response
    {
        return $this->render('auth.support', ['title' => 'Contacter le staff']);
    }

    /**
     * Dernier recours : tout est perdu, le staff prend le relais.
     */
    public function support(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'username' => 'required|string|max:32',
            'contact_email' => 'required|email|max:190',
            'last_seen' => 'nullable|string|max:190',
            'message' => 'nullable|string|max:2000',
        ], [
            'username.required' => 'Indiquez le pseudo du compte concerné.',
            'contact_email.required' => 'Indiquez une adresse où le staff peut vous répondre.',
            'contact_email.email' => 'Cette adresse ne semble pas valide.',
        ])->validate();

        $username = trim((string) $data['username']);

        // Deux garde-fous : la limitation partagée avec la connexion, et un
        // plafond par pseudo — sans quoi un tiers pourrait noyer la file du
        // staff au nom de n'importe qui.
        if ($this->throttle->tooManyAttempts($username, $request)
            || $this->support->recentForUsername($username) >= self::MAX_REQUESTS_PER_DAY) {
            return $this->reject(
                $request,
                '/contacter-le-staff',
                'Une demande est déjà en cours pour ce compte. Le staff vous répondra.',
            );
        }

        $this->support->open(
            $username,
            (string) $data['contact_email'],
            $this->nullable((string) ($data['last_seen'] ?? '')),
            $this->nullable((string) ($data['message'] ?? '')),
        );

        // Notifier le staff : la demande vient d'un visiteur non authentifié,
        // donc pas d'actorId. La notification n'est pas désactivable.
        foreach ($this->permissions->userIdsWith('moderation.warn') as $staffId) {
            $this->notifications->notify(
                $staffId,
                'support.submitted',
                'Nouvelle demande d\'aide à traiter',
                '/moderation/demandes',
            );
        }

        $this->throttle->recordFailure($username, $request);

        $this->flash(
            'success',
            'Demande transmise. Le staff vous répondra à l’adresse indiquée. '
            . 'Aucune information ne sera donnée avant vérification.',
        );

        return $this->redirect('/connexion');
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function throttleMessage(string $username): string
    {
        return sprintf(
            'Ce compte est bloqué après %d tentatives. Réessayez dans %d minutes.',
            $this->throttle->maxAttempts(),
            (int) ceil($this->throttle->secondsUntilRetry($username) / 60),
        );
    }

    private function reject(Request $request, string $url, string $message): Response
    {
        $this->flash('danger', $message);
        $this->session->flash('old', ['username' => $request->string('username')]);

        return $this->redirect($url);
    }
}
