<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Services\AuthService;
use Closure;

/**
 * Interdit les actions mutantes au compte de prévisualisation.
 *
 * Le compte de démo peut consulter le site mais ne doit rien pouvoir
 * modifier : ni son profil, ni ses clés, ni ses préférences.
 */
final class RejectPreviewUser implements Middleware
{
    public function __construct(
        private readonly AuthService $auth,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->auth->user();

        if (
            $user !== null
            && $user->isPreview
            && $request->method() !== 'GET'
            && self::isProtected($request->path())
        ) {
            throw new ForbiddenException('Ce compte est en lecture seule.');
        }

        return $next($request);
    }

    private static function isProtected(string $path): bool
    {
        // Les préférences visuelles (thème, vue) sont autorisées : elles
        // n'affectent pas la sécurité du compte.
        if ($path === '/parametres/preferences-rapide' || $path === '/parametres/preferences') {
            return false;
        }

        return str_starts_with($path, '/parametres/')
            || $path === '/parametres'
            // Autoriser une application crée un jeton d'API, comme
            // Paramètres › Accès : même interdiction.
            || str_starts_with($path, '/application/')
            || $path === '/mot-de-passe-oublie';
    }
}
