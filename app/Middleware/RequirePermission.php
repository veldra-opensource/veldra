<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\RedirectResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use Closure;

/**
 * Exige une permission nommée.
 *
 * Classe de base : chaque permission protégée déclare une sous-classe, ce qui
 * garde les routes lisibles et évite de passer des chaînes en paramètre de
 * middleware.
 *
 * Les permissions sensibles exigent en outre une re-vérification récente du
 * code secret : le facteur supplémentaire ne protège pas seulement la
 * connexion, il protège aussi l'usage des droits élevés quand la session
 * dure. Sur un GET, on renvoie vers l'écran de vérification ; sur un POST,
 * on refuse franchement — rediriger une soumission la ferait rejouer à
 * l'insu de son auteur, ou se perdre.
 */
abstract class RequirePermission implements Middleware
{
    /** Durée de validité d'une re-vérification du code de double authentification. */
    public const TWO_FACTOR_TTL_SECONDS = 43200; // 12 h

    /** Préfixes de permissions dont l'exercice exige la fraîcheur du facteur. */
    public const SENSITIVE_PREFIXES = ['admin.', 'moderation.', 'staff.', 'user.restrict', 'user.manage_roles'];

    public function __construct(
        protected readonly AuthService $auth,
        protected readonly PermissionService $permissions,
        private readonly SessionStore $session,
    ) {
    }

    /** Permission exigée, au format "module.action". */
    abstract protected function permission(): string;

    public function handle(Request $request, Closure $next): Response
    {
        $permission = $this->permission();

        if (!$this->permissions->has($this->auth->id(), $permission)) {
            throw new ForbiddenException();
        }

        if ($this->sensitive($permission) && !$this->fresh()) {
            if ($request->isMethod('POST')) {
                throw new ForbiddenException(
                    'Votre code de double authentification doit être re-vérifié avant cette action. '
                    . 'Ouvrez « Administration » pour le confirmer, puis recommencez.'
                );
            }

            return new RedirectResponse('/administration/verifier?retour=' . rawurlencode($this->returnPath($request)));
        }

        return $next($request);
    }

    /**
     * La permission exige-t-elle la fraîcheur du code secret ?
     */
    private function sensitive(string $permission): bool
    {
        foreach (self::SENSITIVE_PREFIXES as $prefix) {
            if (str_starts_with($permission, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Chemin local de la requête, avec sa query string, pour le retour.
     *
     * Le paramètre `retour` n'en fait pas partie : il s'y trouverait déjà
     * seulement sur l'écran de vérification, qui n'est pas protégé ici.
     */
    private function returnPath(Request $request): string
    {
        $query = $request->all();

        if (array_key_exists('retour', $query)) {
            unset($query['retour']);
        }

        $path = $request->path();

        return $query === [] ? $path : $path . '?' . http_build_query($query);
    }

    /**
     * La session a-t-elle été re-vérifiée récemment ?
     */
    private function fresh(): bool
    {
        $verifiedAt = $this->session->get('2fa_verified_at');

        return is_int($verifiedAt) && $verifiedAt > time() - self::TWO_FACTOR_TTL_SECONDS;
    }
}
