<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use Closure;

/**
 * Garde de la page « À compléter » (reprise des fiches de l'ancien site).
 *
 * Page désactivée par défaut : introuvable tant que `migration.deferred_enabled`
 * est faux. Une fois activée, elle reste réservée aux administrateurs
 * (permission « admin.access », vérifiée ici côté serveur) tant que
 * `migration.deferred_admin_only` n'est pas passé à faux : le premier test se
 * fait donc sans exposer la page aux membres.
 */
final class RequireDeferredMigration extends RequirePermission
{
    public function __construct(
        AuthService $auth,
        PermissionService $permissions,
        SessionStore $session,
        private readonly Config $config,
    ) {
        parent::__construct($auth, $permissions, $session);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!(bool) $this->config->get('migration.deferred_enabled', false)) {
            throw new NotFoundException();
        }

        if (!(bool) $this->config->get('migration.deferred_admin_only', true)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    protected function permission(): string
    {
        return 'admin.access';
    }
}
