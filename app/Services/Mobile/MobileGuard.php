<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Mobile;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\PermissionService;

/**
 * Droits des routes de l'application mobile.
 *
 * Sur le site, les middlewares `Require*` lisent le compte dans la session du
 * navigateur. L'application n'en a pas : ce garde fait la même vérification à
 * partir du compte porté par le jeton mobile, avec les mêmes permissions.
 */
final class MobileGuard
{
    public function __construct(
        private readonly ApiContext $context,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * Compte du jeton, s'il détient la permission ; refus sinon.
     *
     * @throws ForbiddenException
     */
    public function require(string $permission): int
    {
        $userId = $this->context->requireUserId();

        if (!$this->permissions->has($userId, $permission)) {
            throw new ForbiddenException('Votre grade ne permet pas cette action.');
        }

        return $userId;
    }

    /**
     * Permissions qui ouvrent la partie administration de l'application.
     *
     * La console du propriétaire (terminal, MySQL), la maintenance et le
     * déploiement n'en font volontairement pas partie : ils restent sur le site.
     */
    public const STAFF_PERMISSIONS = [
        'admin.access', 'admin.announcements', 'admin.settings', 'torrent.validate',
        'moderation.view_reports', 'moderation.handle_reports', 'moderation.notes',
        'moderation.warn', 'staff.chat', 'user.restrict', 'user.manage_roles',
    ];

    /** Statut renvoyé quand le code secret doit être ressaisi. */
    public const ELEVATION_REQUIRED = 428;

    /**
     * Le compte du jeton a-t-il au moins un droit d'administration ?
     */
    public function isStaff(): bool
    {
        foreach (self::STAFF_PERMISSIONS as $permission) {
            if ($this->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Garde de toute route d'administration mobile.
     *
     * Trois conditions, vérifiées à chaque appel, côté serveur : un jeton de
     * session mobile valide (middleware), la permission exacte que le site
     * exige pour la même action, et un code secret ressaisi depuis moins de
     * 15 minutes sur cette session. C'est plus strict que le site, qui
     * n'exige la ressaisie que pour certaines permissions et pour 12 heures.
     *
     * @throws ForbiddenException|HttpException
     */
    public function requireAdmin(string $permission): int
    {
        if (!in_array($permission, self::STAFF_PERMISSIONS, true)) {
            throw new ForbiddenException('Action non disponible depuis l’application.');
        }

        $userId = $this->require($permission);

        if (!$this->context->mobileElevated()) {
            throw new HttpException(self::ELEVATION_REQUIRED, 'Confirmez votre code de double authentification pour continuer.');
        }

        return $userId;
    }

    public function can(string $permission): bool
    {
        return $this->permissions->has($this->context->requireUserId(), $permission);
    }

    public function userId(): int
    {
        return $this->context->requireUserId();
    }
}
