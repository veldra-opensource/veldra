<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Wiki;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\BadgeRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Middleware\RequirePermission;
use AtlasTorrent\Services\Staff\AdminUserService;

/**
 * Chiffres du site, lus là où ils font autorité.
 *
 * Une documentation qui recopie ses valeurs devient fausse au premier réglage
 * changé, et personne ne s'en aperçoit — c'est le pire état pour une aide.
 * Le wiki interroge donc la configuration et les réglages d'administration :
 * s'ils bougent, la page bouge avec eux.
 */
final class WikiFacts
{
    public function __construct(
        private readonly Config $config,
        private readonly SettingRepository $settings,
        private readonly BadgeRepository $badges,
    ) {
    }

    /**
     * Politique de ratio et de Hit & Run.
     *
     * @return array<string, int|float|bool|string>
     */
    public function ratio(): array
    {
        $seedtime = (int) $this->config->get('site.hr.seedtime_seconds', 259200);

        return [
            'min_ratio_download' => (float) ($this->settings->value('user.min_ratio_download') ?? '0'),
            'min_ratio_upload' => (float) ($this->settings->value('user.min_ratio_upload') ?? '0'),
            'seedtime_seconds' => $seedtime,
            'seedtime_hours' => intdiv($seedtime, 3600),
            'grace_days' => (int) $this->config->get('site.hr.grace_days', 7),
            'evaluate_hours' => intdiv((int) $this->config->get('site.hr.evaluate_minutes', 360), 60),
            'skip_on_freeleech' => (bool) $this->config->get('site.hr.skip_on_freeleech', true),
            'progress_percent' => (int) $this->config->get('site.hr.progress_percent', 50),
            'progress_grace_days' => (int) $this->config->get('site.hr.progress_grace_days', 3),
            'restriction_from' => (int) $this->config->get('site.hr.sanctions.restriction_from', 4),
            'decay_days' => (int) $this->config->get('site.hr.sanctions.decay_days', 365),
        ];
    }

    /**
     * Économie du site : gains et dépenses de points bonus.
     *
     * @return array<string, int|float|bool>
     */
    public function economy(): array
    {
        $entier = fn (string $cle, int $defaut): int => $this->settings->integer($cle, $defaut);

        return [
            'enabled' => $this->settings->boolean('bonus.enabled', true),
            'points_per_gb' => $entier('bonus.points_per_gb', 10),
            'seed_rate_per_hour' => $entier('bonus.seed_rate_per_hour', 1),
            'rare_seed_enabled' => $this->settings->boolean('bonus.rare_seed_enabled', true),
            'rare_seed_threshold' => $entier('bonus.rare_seed_threshold', 3),
            'rare_seed_multiplier' => $entier('bonus.rare_seed_multiplier', 2),
            'reputation_cap' => $entier('bonus.reputation_cap', 200),
            'daily_tiers_enabled' => $this->settings->boolean('bonus.daily_tiers_enabled', true),
            'daily_full_limit' => $entier('bonus.daily_full_limit', 2000),
            'daily_half_limit' => $entier('bonus.daily_half_limit', 5000),
            'daily_half_percent' => $entier('bonus.daily_half_percent', 50),
            'daily_over_percent' => $entier('bonus.daily_over_percent', 10),
            'shop_enabled' => $this->settings->boolean('shop.enabled', true),
            'freeleech_day_cost' => $entier('shop.freeleech_day_cost', 5),
            'freeleech_week_cost' => $entier('shop.freeleech_week_cost', 50),
            'invite_cost' => $entier('shop.invite_cost', 500),
            'invite_max' => $entier('shop.invite_max', 3),
            'hnr_buyback_cost' => $entier('shop.hnr_buyback_cost', 750),
            'gift_enabled' => $this->settings->boolean('shop.gift_enabled', true),
            'gift_min' => $entier('shop.gift_min', 50),
            'gift_fee_percent' => $entier('shop.gift_fee_percent', 10),
            'games_enabled' => $this->settings->boolean('games.enabled', true),
        ];
    }

    /**
     * Badges qui rapportent des points, du plus généreux au plus modeste.
     *
     * @return list<array{name: string, description: string, points: int}>
     */
    public function badgeRewards(): array
    {
        $badges = array_values(array_filter(
            $this->badges->catalog(),
            static fn (array $badge): bool => (int) $badge['reward_points'] > 0,
        ));

        usort($badges, static fn (array $a, array $b): int => (int) $b['reward_points'] <=> (int) $a['reward_points']);

        return array_map(static fn (array $badge): array => [
            'name' => (string) $badge['name'],
            'description' => (string) $badge['description'],
            'points' => (int) $badge['reward_points'],
        ], $badges);
    }

    /**
     * Sécurité du compte : ce que le membre détient et doit protéger.
     *
     * @return array<string, int>
     */
    public function security(): array
    {
        return [
            'recovery_codes' => $this->settings->integer('user.recovery_codes_count', 8),
            'two_factor_hours' => intdiv(RequirePermission::TWO_FACTOR_TTL_SECONDS, 3600),
        ];
    }

    /**
     * Libellés des six niveaux de restriction, tels que l'administration
     * les applique — la source unique reste AdminUserService.
     *
     * @return array<int, string>
     */
    public function restrictionLevels(): array
    {
        return AdminUserService::RESTRICTION_LEVELS;
    }
}
