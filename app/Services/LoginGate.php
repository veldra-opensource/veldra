<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Staff\MaintenanceService;
use SensitiveParameter;

/**
 * Contrôles d'une connexion par le formulaire du site, sans ouvrir de session.
 *
 * Mêmes garde-fous pour une première connexion que pour l'ajout d'un deuxième
 * compte au sélecteur : blocage après échecs, plafond de connexions réussies
 * (anti-scraper), maintenance. Les rassembler ici évite qu'un des deux chemins
 * devienne la porte de service de l'autre.
 *
 * La session n'est ouverte qu'une fois tout vérifié : c'est l'appelant qui
 * décide s'il s'agit d'une connexion ou d'un compte ajouté.
 */
final class LoginGate
{
    /**
     * Message unique en cas d'échec.
     *
     * SECURITY.md impose de ne jamais révéler laquelle des trois valeurs est
     * fausse, ni si le pseudo existe : toute nuance guiderait une attaque.
     */
    public const FAILURE_MESSAGE = 'Identifiants incorrects.';

    public function __construct(
        private readonly AuthService $auth,
        private readonly LoginThrottle $throttle,
        private readonly LoginSuccessLimit $successLimit,
        private readonly MaintenanceService $maintenance,
        private readonly PermissionService $permissions,
        private readonly UserRepository $users,
    ) {
    }

    public function allowRemembered(Request $request, \AtlasTorrent\Models\User $user): bool
    {
        return !$user->isPreview
            && !$this->throttle->tooManyAttempts($user->username, $request)
            && (!$this->maintenance->isMaintenance() || $this->permissions->has($user->id, 'admin.access'))
            && $this->successLimit->admit($user->username);
    }

    /**
     * Vérifie les trois facteurs et retourne l'identifiant du compte.
     *
     * @throws ForbiddenException avec le message à afficher, en cas de refus.
     */
    public function check(
        Request $request,
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
    ): int {
        $isPreview = $this->users->findByUsername($username)?->isPreview ?? false;

        if (!$isPreview && !$this->throttle->admitPasswordAttempt($username, $request)) {
            throw new ForbiddenException(sprintf(
                'Ce compte est bloqué après %d tentatives. Réessayez dans %d minutes.',
                $this->throttle->maxAttempts(),
                (int) ceil($this->throttle->secondsUntilRetry($username) / 60),
            ));
        }

        $userId = $this->auth->verifyCredentials($username, $password, $secretCode);

        if ($userId === null) {
            if (!$isPreview) {
                $this->throttle->recordPasswordFailure($request);
            }

            throw new ForbiddenException(self::FAILURE_MESSAGE);
        }

        // Pendant la maintenance, seuls ceux qui peuvent la lever entrent. La
        // page de connexion reste ouverte — sans quoi un administrateur
        // déconnecté ne pourrait plus jamais y accéder — mais la session, elle,
        // ne s'ouvre pas pour les autres.
        $this->throttle->clear($username);

        if ($this->maintenance->isMaintenance() && !$this->permissions->has($userId, 'admin.access')) {
            throw new ForbiddenException('Le site est en maintenance. Réessayez dans un moment.');
        }

        // Anti-scraper : un bot qui aspire le catalogue se reconnecte en
        // boucle (ex. toutes les 15 minutes, 24 h/24). Au-delà du plafond de
        // connexions RÉUSSIES par fenêtre, on refuse poliment. Le compteur est
        // volatil et haché, il n'est jamais persisté (politique Zero Log). La
        // fenêtre n'est pas repoussée par les tentatives suivantes : le flot ne
        // fait pas durer le blocage au-delà de l'heure d'origine.
        if (!$isPreview) {
            if (!$this->successLimit->admit($username)) {
                throw new ForbiddenException('Trop de connexions réussies récemment. Réessayez dans un moment.');
            }
        }

        return $userId;
    }
}
