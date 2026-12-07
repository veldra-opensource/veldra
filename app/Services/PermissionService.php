<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Middleware\RequirePermission;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;

/**
 * Vérification des permissions.
 *
 * Les permissions sont toujours vérifiées côté serveur (DATABASE.md) :
 * masquer un bouton dans l'interface n'est pas une protection.
 *
 * Le résultat est mis en cache pour une courte durée — la résolution croise
 * quatre tables et serait rejouée à chaque affichage de page. La durée est
 * volontairement brève pour qu'un retrait de droit prenne effet rapidement,
 * et le cache est invalidé explicitement lors d'un changement de rôle.
 */
final class PermissionService
{
    /** Rôle appliqué aux visiteurs non connectés. */
    private const GUEST_ROLE = 'visitor';

    /** Rôle le plus élevé : seul un propriétaire en nomme un autre. */
    private const OWNER_ROLE = 'owner';

    public function __construct(
        private readonly PermissionRepository $permissions,
        private readonly RoleRepository $roles,
        private readonly CacheInterface $cache,
        private readonly Config $config,
    ) {
    }

    /**
     * @param int|null $userId Null pour un visiteur non connecté.
     */
    public function has(?int $userId, string $permission): bool
    {
        return in_array($permission, $this->allFor($userId), true);
    }

    /**
     * @param array<int, string> $permissions
     */
    public function hasAny(?int $userId, array $permissions): bool
    {
        return array_intersect($permissions, $this->allFor($userId)) !== [];
    }

    /**
     * Le compte détient-il un droit dont l'exercice exige la double
     * authentification (administration, modération, staff) ?
     */
    public function hasSensitive(?int $userId): bool
    {
        foreach ($this->allFor($userId) as $permission) {
            foreach (RequirePermission::SENSITIVE_PREFIXES as $prefix) {
                if (str_starts_with($permission, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public function allFor(?int $userId): array
    {
        if ($userId === null) {
            return $this->cache->remember(
                'permissions:guest',
                $this->ttl(),
                fn (): array => $this->permissions->forRole(self::GUEST_ROLE),
            );
        }

        return $this->cache->remember(
            $this->cacheKey($userId),
            $this->ttl(),
            fn (): array => $this->permissions->effectiveFor($userId),
        );
    }

    /**
     * Invalide le cache d'un utilisateur.
     *
     * À appeler après toute modification de rôle, de permission individuelle ou
     * de restriction : sans cela, un droit retiré resterait actif jusqu'à
     * l'expiration.
     */
    public function forget(int $userId): void
    {
        $this->cache->forget($this->cacheKey($userId));
    }

    /**
     * Invalide le cache de permissions de tous les membres.
     *
     * Pour un changement global (paramètres du site, droits modifiés en bloc) :
     * le cache d'un membre ne doit pas rester en vie alors que ses droits ont
     * pu changer.
     */
    public function forgetAll(): void
    {
        $this->cache->flush();
    }

    /**
     * Un rôle ne peut agir que sur un rôle de priorité strictement inférieure.
     *
     * Règle centrale de DATABASE.md : un administrateur ne peut pas modifier un
     * propriétaire, et deux modérateurs de même rang ne peuvent pas s'affecter
     * l'un l'autre.
     */
    public function outranks(int $actorRoleId, int $targetRoleId): bool
    {
        return $this->roles->priority($actorRoleId) > $this->roles->priority($targetRoleId);
    }

    /**
     * Un rôle peut-il être *accordé* par ce rôle ?
     *
     * Même règle que outranks(), avec une seule exception : un propriétaire
     * peut nommer un autre propriétaire. Sans elle, personne ne pourrait le
     * faire depuis le site, puisqu'aucun rôle ne dépasse celui de propriétaire.
     * Un administrateur, lui, ne peut toujours pas nommer de propriétaire.
     */
    public function canGrant(int $actorRoleId, int $grantedRoleId): bool
    {
        if ($this->outranks($actorRoleId, $grantedRoleId)) {
            return true;
        }

        $ownerRoleId = $this->roles->idByName(self::OWNER_ROLE);

        return $ownerRoleId !== null
            && $actorRoleId === $ownerRoleId
            && $grantedRoleId === $ownerRoleId;
    }

    /**
     * Tous les identifiants d'utilisateurs détenant une permission effective.
     *
     * Sert à notifier le staff concerné par un événement (signalement,
     * torrent à valider, demande de support) sans traverser les couches.
     *
     * @return array<int, int>
     */
    public function userIdsWith(string $permission): array
    {
        return $this->permissions->userIdsWith($permission);
    }

    private function cacheKey(int $userId): string
    {
        return "permissions:user:{$userId}";
    }

    private function ttl(): int
    {
        return (int) $this->config->get('cache.ttl.permissions', 600);
    }
}
