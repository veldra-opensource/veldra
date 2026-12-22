<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\ModuleBanRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\PromotionService;

/**
 * Le compte peut-il publier, et sinon pourquoi et jusqu'à quand ?
 *
 * Un compte neuf est « Nouveau membre » et ne publie pas. Il passe « Membre »
 * après 48 heures d'ancienneté (PromotionService), mais la tâche planifiée qui
 * applique les promotions ne passe que toutes les six heures. Ce service
 * applique la promotion due dès qu'il est consulté : un membre dont le délai
 * vient d'expirer n'attend pas la tâche suivante.
 *
 * Le délai annoncé est celui de la vraie règle du site, pas une constante
 * recopiée : il vient de l'échelle de PromotionService.
 */
final class UploadEligibilityService
{
    public const PERMISSION = 'torrent.upload';

    /** Raisons d'un refus, reprises telles quelles par l'API. */
    public const NEWCOMER = 'nouveau_membre';
    public const RESTRICTED = 'compte_restreint';
    public const NO_PERMISSION = 'permission_absente';
    public const SUSPENDED = 'envoi_suspendu';

    public function __construct(
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly PermissionService $permissions,
        private readonly PermissionRepository $rolePermissions,
        private readonly PromotionService $promotion,
        private readonly ModuleBanRepository $bans,
    ) {
    }

    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     message: ?string,
     *     available_at: ?string,
     *     wait_seconds: ?int,
     *     role: array{name: string, label: string, staff: bool}
     * }
     */
    public function check(int $userId): array
    {
        // evaluate() vide aussi le cache de permissions du compte promu.
        if (!$this->permissions->has($userId, self::PERMISSION)) {
            $this->promotion->evaluate($userId);
        }

        $user = $this->users->findById($userId);
        $role = $user !== null ? $this->roles->find($user->primaryRoleId) : null;
        $grade = [
            'name' => (string) ($role['name'] ?? ''),
            'label' => (string) ($role['display_name'] ?? ''),
            'staff' => (int) ($role['is_staff'] ?? 0) === 1,
        ];

        if ($this->bans->banned($userId, ModuleBanRepository::MODULE_UPLOADS)) {
            return $this->result(false, self::SUSPENDED, 'Vos envois de torrents sont suspendus par le staff. Vous pouvez toujours modifier vos torrents existants.', null, $grade);
        }

        if ($this->permissions->has($userId, self::PERMISSION)) {
            return $this->result(true, null, null, null, $grade);
        }

        if ($user !== null && $user->isRestricted()) {
            return $this->result(false, self::RESTRICTED, 'Votre compte est restreint : la publication est suspendue.', null, $grade);
        }

        $prochain = $this->promotion->nextBySeniority($userId);

        if ($prochain !== null && in_array(self::PERMISSION, $this->rolePermissions->forRole($prochain['role']), true)) {
            $attente = max(0, $prochain['at'] - time());

            return $this->result(false, self::NEWCOMER, sprintf(
                'Votre compte est encore « %s » : vous pourrez publier dans %s, le %s, quand il passera « %s ».',
                $grade['label'],
                self::duration($attente),
                date('d/m/Y à H:i', $prochain['at']),
                $prochain['label'],
            ), $prochain['at'], $grade);
        }

        return $this->result(false, self::NO_PERMISSION, 'Votre grade ne permet pas de publier.', null, $grade);
    }

    /**
     * Durée lisible : « 1 h 05 min », « 2 j 3 h », « moins d'une minute ».
     */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return 'moins d’une minute';
        }

        $jours = intdiv($seconds, 86400);
        $heures = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($jours > 0) {
            return $jours . ' j' . ($heures > 0 ? ' ' . $heures . ' h' : '');
        }

        return $heures > 0 ? sprintf('%d h %02d min', $heures, $minutes) : $minutes . ' min';
    }

    /**
     * @param array{name: string, label: string, staff: bool} $grade
     * @return array<string, mixed>
     */
    private function result(bool $allowed, ?string $reason, ?string $message, ?int $at, array $grade): array
    {
        return [
            'allowed' => $allowed,
            'reason' => $reason,
            'message' => $message,
            'available_at' => $at !== null ? date(DATE_ATOM, $at) : null,
            'wait_seconds' => $at !== null ? max(0, $at - time()) : null,
            'role' => $grade,
        ];
    }
}
