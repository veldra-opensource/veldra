<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Models\User;
use AtlasTorrent\Repositories\AchievementRepository;
use AtlasTorrent\Repositories\SettingRepository;

/**
 * Droit de récupérer un `.torrent`, quel que soit le chemin emprunté.
 *
 * Site, flux RSS, API v1 et Torznab passent tous par ici : une restriction ou
 * un ratio insuffisant ne doit pas se contourner en changeant de porte.
 */
final class DownloadGuard
{
    public function __construct(
        private readonly SettingRepository $settings,
        private readonly AchievementRepository $achievements,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * @throws ForbiddenException
     */
    public function assertAllowed(User $user): void
    {
        if (!$user->canDownload() || !$this->permissions->has($user->id, 'torrent.download')) {
            throw new ForbiddenException('Ce compte est restreint au téléchargement.');
        }

        $this->assertRatioSufficient($user);
    }

    /**
     * Un nouveau compte n'a pas de ratio (null) : il peut télécharger. Un
     * membre qui a téléchargé sans partager suffisamment voit son accès
     * suspendu jusqu'à ce qu'il remonte son ratio.
     */
    private function assertRatioSufficient(User $user): void
    {
        $seuil = $this->settings->value('user.min_ratio_download');

        if ($seuil === null || $seuil === '') {
            return;
        }

        $ratio = $user->ratio();

        if ($ratio === null || $ratio >= (float) $seuil || $this->achievements->hasUnlimitedRatio($user->id)) {
            return;
        }

        throw new ForbiddenException(sprintf(
            'Votre ratio (%.2f) est inférieur au minimum requis (%s). Partagez davantage pour télécharger à nouveau.',
            $ratio,
            $seuil,
        ));
    }
}
