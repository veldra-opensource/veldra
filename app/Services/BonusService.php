<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\UploadCreditRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Models\User;
use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Bonus\DailyTiers;

/**
 * Points bonus : monnaie interne gagnée en seedant, dépensable en upload.
 *
 * Le gain est calculé sur le temps de seed *ajouté* depuis la dernière
 * synchronisation (le registre mémorise la base), jamais sur le total : rejouer
 * la synchronisation ne rapporte rien de plus. La colonne `users.bonus_points`
 * n'est qu'un cache recalculable depuis `bonus_events`.
 *
 * Ancrage réputation (ANTI_ABUSE.md) : le taux de gain est multiplié par la
 * réputation forum — celui qui aide la communauté est plus récompensé pour son
 * partage. Un compte restreint ne gagne rien tant qu'il l'est.
 *
 * La dépense convertit des points en upload crédité : elle passe par un débit
 * au registre (motif "spend") et crédite un compteur séparé, jamais l'upload
 * réel du tracker.
 */
final class BonusService
{
    /** Motif d'un gain lié au temps de seed. */
    public const REASON_SEED = 'seed';

    /** Motif d'une dépense en upload crédité. */
    public const REASON_SPEND = 'spend';

    /** Motif : badge décroché. */
    public const REASON_BADGE = 'badge';

    /** Attribution décidée par le staff, en plus ou en moins. */
    public const REASON_GRANT = 'grant';

    /** Prime versée pour le seed d'un torrent que presque personne ne partage. */
    public const REASON_RARE_SEED = 'rare_seed';

    /** Type d'objet d'un gain de seed : le temps de seed est la base. */
    public const SUBJECT_SEED = 'seed';

    /** Type d'objet d'une dépense : un crédit de ratio. */
    public const SUBJECT_RATIO = 'ratio';

    /** Sujet d'une attribution : l'identifiant du membre du staff qui l'a décidée. */
    public const SUBJECT_STAFF = 'staff';

    /** Sujet : le badge lui-même, ce qui rend le versement unique par badge. */
    public const SUBJECT_BADGE = 'badge';

    /** Taux de base par défaut : un point par heure de seed. */
    private const DEFAULT_RATE_PER_HOUR = 1.0;

    /** Réputation à partir de laquelle le multiplicateur plafonne. */
    private const DEFAULT_REPUTATION_CAP = 200;

    /** Points requis par défaut pour un giga-octet d'upload crédité. */
    private const DEFAULT_POINTS_PER_GB = 10;

    private const GIGABYTE = 1024 * 1024 * 1024;

    /**
     * En dessous de ce delta (secondes), aucun mouvement n'est écrit : pas de
     * lignes pour quelques secondes de seed, le registre reste lisible.
     */
    private const MIN_DELTA_SECONDS = 60;

    public function __construct(
        private readonly BonusRepository $bonus,
        private readonly UserRepository $users,
        private readonly SettingRepository $settings,
        private readonly Connection $connection,
        private readonly ModerationLogService $log,
        private readonly NotificationService $notifications,
        private readonly ?UploadCreditRepository $credits = null,
    ) {
    }

    /**
     * Récompense le temps de seed ajouté depuis la dernière synchronisation.
     *
     * @return float Points accordés, ou 0 si rien à créditer (restriction,
     *              pas de nouveau temps de seed, réglage désactivé).
     */
    public function earnSeedBonus(User $user): float
    {
        if (!$this->enabled() || $user->isRestricted()) {
            return 0.0;
        }

        $base = $this->bonus->seedBase($user->id);
        $deltaSeconds = max(0, $user->seedtimeSeconds - $base);

        if ($deltaSeconds < self::MIN_DELTA_SECONDS) {
            return 0.0;
        }

        $gross = round($deltaSeconds / 3600.0 * $this->seedRate() * $this->multiplierFor($user), 2);

        if ($gross <= 0.0) {
            return 0.0;
        }

        $points = $this->damped($user->id, $gross);

        // Un gain amorti à 0 est quand même écrit : il avance la base de seed,
        // sinon ce temps serait payé plein tarif le lendemain.
        if (!$this->bonus->record($user->id, $points, self::REASON_SEED, self::SUBJECT_SEED, $user->seedtimeSeconds)) {
            return 0.0;
        }

        $this->refresh($user->id);

        return $points;
    }

    /**
     * Prime au seed des torrents rares.
     *
     * Verse le supplément — pas le gain de base, déjà versé par `earnSeedBonus`
     * sur l'ensemble du temps de seed. Un multiplicateur de 2 rapporte donc une
     * fois de plus, pas deux.
     *
     * C'est le levier le plus direct pour soigner un catalogue : une règle de
     * ratio punit celui qui télécharge, une prime récompense celui qui répare.
     *
     * @param int $rareSeconds Temps de seed cumulé sur les torrents rares,
     *                         mesuré par le tracker.
     *
     * @return float Points accordés.
     */
    public function earnRareSeedBonus(User $user, int $rareSeconds): float
    {
        if (!$this->enabled() || !$this->rareSeedEnabled() || $user->isRestricted()) {
            return 0.0;
        }

        $supplement = $this->rareSeedMultiplier() - 1.0;

        if ($supplement <= 0.0) {
            return 0.0;
        }

        $base = $this->bonus->rareSeedBase($user->id);
        $deltaSeconds = max(0, $rareSeconds - $base);

        if ($deltaSeconds < self::MIN_DELTA_SECONDS) {
            return 0.0;
        }

        $gross = round(
            $deltaSeconds / 3600.0 * $this->seedRate() * $this->multiplierFor($user) * $supplement,
            2,
        );

        if ($gross <= 0.0) {
            return 0.0;
        }

        $points = $this->damped($user->id, $gross);

        if (!$this->bonus->record($user->id, $points, self::REASON_RARE_SEED, self::SUBJECT_SEED, $rareSeconds)) {
            return 0.0;
        }

        $this->refresh($user->id);

        return $points;
    }

    public function rareSeedEnabled(): bool
    {
        return $this->settings->boolean('bonus.rare_seed_enabled', true);
    }

    /**
     * En dessous de ce nombre de seedeurs, un torrent est rare.
     *
     * Zéro désactive la mesure : le tracker ne la calcule alors même pas.
     */
    public function rareSeedThreshold(): int
    {
        if (!$this->rareSeedEnabled()) {
            return 0;
        }

        return max(0, $this->settings->integer('bonus.rare_seed_threshold', 3));
    }

    public function rareSeedMultiplier(): float
    {
        $raw = $this->settings->value('bonus.rare_seed_multiplier');
        $valeur = $raw === null ? 2.0 : (float) str_replace(',', '.', $raw);

        return max(1.0, $valeur);
    }

    /**
     * Multiplicateur de gain, ancré sur la réputation.
     *
     * Chaque tranche de 100 points de réputation ajoute 1 au multiplicateur,
     * plafonné : au-delà de `bonus.reputation_cap`, un membre n'est plus
     * récompensé pour sa réputation mais pour sa régularité. Un compte restreint
     * a un multiplicateur nul.
     */
    public function multiplierFor(User $user): float
    {
        if ($user->isRestricted()) {
            return 0.0;
        }

        $cap = max(0, $this->settings->integer('bonus.reputation_cap', self::DEFAULT_REPUTATION_CAP));

        return 1.0 + min($user->reputation, $cap) / 100.0;
    }

    /**
     * Points requis pour un giga-octet d'upload crédité.
     */
    public function pointsPerGigabyte(): int
    {
        return max(1, $this->settings->integer('bonus.points_per_gb', self::DEFAULT_POINTS_PER_GB));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentGrants(int $limit = 20): array
    {
        return $this->bonus->recentGrants($limit);
    }

    /**
     * Crédite ou débite un compte, sur décision du staff.
     *
     * Passe par le registre comme tout le reste : le solde reste la somme des
     * mouvements, et une attribution laisse une trace consultable — qui, quand,
     * combien. `INSERT IGNORE` protège les gains de seed d'un doublon, pas
     * celles-ci : deux attributions identiques sont deux décisions distinctes,
     * d'où l'horodatage qui les sépare.
     *
     * @return float Le solde du membre après l'opération.
     */
    public function grant(int $userId, float $delta, int $staffId): float
    {
        if ($delta === 0.0) {
            return $this->bonus->totalFor($userId);
        }

        $this->credit($userId, $delta, $staffId);

        $this->notifications->notify(
            $userId,
            'bonus.received',
            sprintf(
                '%s %s points bonus',
                $delta > 0 ? 'Vous avez reçu' : 'Il vous a été retiré',
                number_format(abs($delta), 2, ',', ' '),
            ),
            '/recompenses',
            $staffId,
        );

        // Les points s'échangent contre de l'upload, du freeleech et des
        // invitations : en accorder est un acte sur la monnaie du site, et
        // doit se relire comme tel.
        $this->log->record(
            $staffId,
            'bonus.granted',
            'user',
            $userId,
            sprintf('%s point(s) bonus', number_format($delta, 2, ',', ' ')),
        );

        return $this->bonus->totalFor($userId);
    }

    /**
     * Écrit le mouvement sans le journaliser.
     *
     * Une attribution collective ne doit pas remplir le journal d'une ligne
     * par membre : elle se consigne une fois, avec son effectif.
     */
    private function credit(int $userId, float $delta, int $staffId): void
    {
        $this->bonus->record($userId, $delta, self::REASON_GRANT, self::SUBJECT_STAFF, $staffId);
        $this->refresh($userId);
    }

    /**
     * Crédite plusieurs comptes d'un coup.
     *
     * Une distribution collective — récompense d'événement, compensation après
     * un incident — se décide une fois et s'applique à tous : la répéter compte
     * par compte inviterait à en oublier.
     *
     * @param array<int, int> $userIds
     * @return int Nombre de comptes crédités.
     */
    public function grantMany(array $userIds, float $delta, int $staffId): int
    {
        if ($delta === 0.0 || $userIds === []) {
            return 0;
        }

        $credites = 0;

        foreach (array_unique($userIds) as $userId) {
            $this->credit((int) $userId, $delta, $staffId);
            ++$credites;
        }

        $this->log->record(
            $staffId,
            'bonus.granted_many',
            null,
            null,
            sprintf(
                '%s point(s) bonus à %d membre(s)',
                number_format($delta, 2, ',', ' '),
                $credites,
            ),
        );

        return $credites;
    }

    /**
     * Convertit des points en upload crédité (bonus ratio).
     *
     * Débit au registre (motif "spend"), solde réaligné, et crédit d'un compteur
     * d'upload séparé : l'upload réel du tracker n'est jamais touché. Le tout
     * est atomique — la ligne du compte est verrouillée le temps de vérifier le
     * solde, pour qu'un achat concurrent ne puisse pas dépenser deux fois.
     *
     * @return float Points dépensés, ou 0 si la conversion est impossible
     *               (montant invalide ou solde insuffisant).
     */
    public function purchaseRatio(int $userId, int $gigabytes): float
    {
        if ($gigabytes <= 0) {
            return 0.0;
        }

        $cost = $gigabytes * $this->pointsPerGigabyte();
        $bytes = $gigabytes * self::GIGABYTE;

        return $this->connection->transaction(function () use ($userId, $cost, $bytes): float {
            $balance = $this->bonus->lockBalance($userId);

            if ($balance < $cost) {
                return 0.0;
            }

            if (!$this->bonus->record($userId, -$cost, self::REASON_SPEND, self::SUBJECT_RATIO, null)) {
                return 0.0;
            }

            $this->refresh($userId);
            $this->users->creditUpload($userId, $bytes);
            $this->credits?->add($userId, $bytes, UploadCreditRepository::SOURCE_SHOP, (float) $cost);

            return (float) $cost;
        });
    }

    /**
     * Réaligne le solde affiché sur le registre.
     */
    public function refresh(int $userId): void
    {
        $this->users->setBonusPoints($userId, $this->bonus->totalFor($userId));
    }

    /**
     * Solde et répartition, pour expliquer les points sur une page.
     *
     * @return array{total: float, breakdown: array<int, array{reason: string, total: float, count: int}>}
     */
    public function summaryFor(int $userId): array
    {
        return [
            'total' => $this->bonus->totalFor($userId),
            'breakdown' => $this->bonus->breakdownFor($userId),
        ];
    }

    /**
     * Historique paginé des mouvements d'un membre.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, pages: int, perPage: int}
     */
    public function historyFor(int $userId, int $page, int $perPage = 30): array
    {
        $page = max(1, $page);
        $total = $this->bonus->countFor($userId);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);

        return [
            'items' => $this->bonus->historyFor($userId, $perPage, ($page - 1) * $perPage),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
        ];
    }

    /**
     * Applique les paliers quotidiens à un gain de seed brut.
     *
     * Sans effet si `bonus.daily_tiers_enabled` est coupé : le gain passe tel quel.
     */
    private function damped(int $userId, float $gross): float
    {
        if (!$this->settings->boolean('bonus.daily_tiers_enabled', true)) {
            return $gross;
        }

        $tiers = new DailyTiers(
            (float) $this->settings->integer('bonus.daily_full_limit', 2000),
            (float) $this->settings->integer('bonus.daily_half_limit', 5000),
            $this->settings->integer('bonus.daily_half_percent', 50) / 100.0,
            $this->settings->integer('bonus.daily_over_percent', 10) / 100.0,
        );

        return $tiers->apply($this->bonus->seedEarnedToday($userId), $gross);
    }

    private function enabled(): bool
    {
        return $this->settings->boolean('bonus.enabled', true);
    }

    private function seedRate(): float
    {
        $raw = $this->settings->value('bonus.seed_rate_per_hour');

        return $raw === null ? self::DEFAULT_RATE_PER_HOUR : max(0.0, (float) $raw);
    }
}
