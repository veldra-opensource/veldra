<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
/**
 * Politique Hit & Run.
 *
 * À chaque téléchargement d'un torrent, le membre contracte une obligation :
 * seed un temps donné (`site.hr.seedtime_seconds`) avant l'échéance
 * (`site.hr.grace_days`). Le seed réel est mesuré par le tracker et relu via
 * l'API interne — la politique vit ici, la télémétrie côté tracker, sans accès
 * croisé aux bases (SECURITY.md).
 *
 * Un téléchargement gratuit ne crée pas d'obligation (`site.hr.skip_on_freeleech`)
 * : torrent marqué freeleech, freeleech global en vigueur ou freeleech
 * personnel du membre. Exiger du seed sur ce que le site offre (y compris le
 * freeleech automatique du swarm rescue) serait un faux positif.
 *
 * L'évaluation est incrémentale : la tâche cron ne traite que les H&R en
 * attente et se repose sur le statut pour ne rien re-traiter. L'expiration
 * sanctionne automatiquement (ANTI_ABUSE.md) : rappel, puis avertissements
 * croissants, puis restriction du compte selon le nombre d'infractions.
 */
final class HitAndRunService
{
    /** Niveau de restriction à partir duquel le téléchargement est bloqué. */
    private const LEVEL_NO_DOWNLOAD = 3;

    /** Réglage d'administration : part minimale téléchargée, en %. */
    public const SETTING_MIN_DOWNLOAD_PERCENT = 'torrent.hr_min_download_percent';
    public const DEFAULT_MIN_DOWNLOAD_PERCENT = 5;

    public function __construct(
        private readonly Config $config,
        private readonly HitAndRunRepository $hitAndRuns,
        private readonly TrackerClient $tracker,
        private readonly NotificationService $notifications,
        private readonly TorrentRepository $torrents,
        private readonly UserRepository $users,
        private readonly FreeleechService $freeleech,
        // Optionnel et dernier : sans lui, le seuil de téléchargement prend
        // sa valeur par défaut.
        private readonly ?SettingRepository $settings = null,
    ) {
    }

    /**
     * Part du torrent (en %) que le membre doit avoir réellement téléchargée,
     * selon le tracker, pour que l'obligation soit due. 0 désactive le seuil.
     */
    public function minDownloadPercent(): int
    {
        $percent = $this->settings?->integer(self::SETTING_MIN_DOWNLOAD_PERCENT, self::DEFAULT_MIN_DOWNLOAD_PERCENT)
            ?? self::DEFAULT_MIN_DOWNLOAD_PERCENT;

        return max(0, min(100, $percent));
    }

    /**
     * Le membre a-t-il trop peu téléchargé pour devoir du seed ?
     *
     * Récupérer le .torrent ouvre l'obligation, mais ne prouve pas un
     * téléchargement : un outil de cross-seed ou un *arr le récupère pour
     * comparer, un client peut ne jamais rien recevoir. Seul le volume vu
     * par le tracker compte.
     */
    private function belowDownloadThreshold(int $downloaded, int $sizeBytes): bool
    {
        $percent = $this->minDownloadPercent();

        if ($percent === 0 || $sizeBytes <= 0) {
            return false;
        }

        return $downloaded * 100 < $sizeBytes * $percent;
    }

    public function seedtimeRequired(): int
    {
        return (int) $this->config->get('site.hr.seedtime_seconds', 259200);
    }

    public function graceDays(): int
    {
        return (int) $this->config->get('site.hr.grace_days', 7);
    }

    public function evaluateMinutes(): int
    {
        return (int) $this->config->get('site.hr.evaluate_minutes', 360);
    }

    public function skipOnFreeleech(): bool
    {
        return (bool) $this->config->get('site.hr.skip_on_freeleech', true);
    }

    /**
     * Fenêtre glissante (en jours) sur laquelle les infractions comptent pour
     * l'escalade de sanction. 0 désactive la décroissance (tout l'historique
     * compte, comportement d'avant ce réglage).
     */
    public function infractionDecayDays(): int
    {
        return (int) $this->config->get('site.hr.sanctions.decay_days', 365);
    }

    public function progressGraceDays(): int
    {
        return (int) $this->config->get('site.hr.progress_grace_days', 3);
    }

    /** Seuil de progression (en % du seed requis) pour être éligible au sursis. */
    public function progressPercent(): int
    {
        return (int) $this->config->get('site.hr.progress_percent', 50);
    }

    /**
     * Indique si l'utilisateur est actuellement immunisé contre les sanctions H&R.
     */
    public function isImmune(int $userId): bool
    {
        return $this->users->hrImmunityUntil($userId) !== null;
    }

    /**
     * Enregistre l'obligation d'un téléchargement.
     *
     * Sans effet si :
     *   - le torrent n'est plus actif ou est public (la décision du site, pas
     *     du membre) ;
     *   - le téléchargement est gratuit (`skip_on_freeleech`) : torrent marqué
     *     freeleech, freeleech global en vigueur ou freeleech personnel ;
     *   - une obligation est déjà en cours ou remplie pour ce couple (user,
     *     torrent) : le re-téléchargement n'empile pas de dettes.
     *
     * Une obligation expirée ou levée, elle, **renaît** avec une nouvelle
     * échéance : laisser le membre re-télécharger sans rien lui demander
     * ferait de l'expiration une amnistie.
     */
    public function registerOnDownload(int $torrentId, int $userId): void
    {
        if ($torrentId <= 0 || $userId <= 0) {
            return;
        }

        $torrent = $this->torrents->findActiveById($torrentId);

        if ($torrent === null || (int) ($torrent['is_public'] ?? 0) === 1) {
            return;
        }

        if ($this->skipOnFreeleech()
            && ($this->freeleech->isFreeleech($torrent) || $this->users->freeleechUntil($userId) !== null)
        ) {
            return;
        }

        $deadline = new \DateTimeImmutable(sprintf('+%d days', $this->graceDays()));

        $this->hitAndRuns->createOrRenew($userId, $torrentId, $this->seedtimeRequired(), $deadline->format('Y-m-d H:i:s'));
    }

    /**
     * Évalue les obligations en attente, membre par membre.
     *
     * Le tracker fournit le seed cumulé par torrent ; l'utilisateur n'est
     * traité que s'il a au moins un H&R en attente et seulement pour ceux-là.
     * Un seed suffisant clôt l'obligation ; un H&R échu clôt en « expiré » et
     * notifie le membre (une seule fois, grâce au changement de statut).
     *
     * @return string Synthèse de la passe, pour le journal de la tâche.
     */
    public function evaluatePending(): string
    {
        $counts = ['cleared' => 0, 'expired' => 0, 'notified' => 0, 'sanctioned' => 0, 'users' => 0, 'extended' => 0, 'cancelled' => 0];
        $expiredTorrents = [];

        foreach ($this->hitAndRuns->userIdsWithPending() as $userId) {
            $seed = $this->tracker->userTorrentStatsOrNull($userId);

            // Tracker muet : on ne tranche pas, la prochaine passe reverra ces
            // obligations. Un compte jamais vu par le tracker (tableau vide),
            // lui, est évalué : ses obligations échues seront annulées.
            if ($seed === null) {
                continue;
            }

            $counts['users']++;

            foreach ($this->hitAndRuns->pendingByUser($userId) as $hr) {
                $id = (int) $hr['id'];
                $seedSeconds = (int) ($seed[(int) $hr['torrent_id']]['seedtime_seconds'] ?? 0);
                $downloaded = (int) ($seed[(int) $hr['torrent_id']]['downloaded'] ?? 0);
                $required = max(1, (int) $hr['seedtime_required_seconds']);

                if ($seedSeconds >= $required) {
                    if ($this->hitAndRuns->markCleared($id, date('Y-m-d H:i:s'))) {
                        $counts['cleared']++;
                    }

                    continue;
                }

                $deadlineAt = (int) strtotime((string) $hr['deadline_at']);

                if ($deadlineAt <= 0 || $deadlineAt >= time()) {
                    continue;
                }

                // Jamais annoncé, cross-seed (données déjà présentes) ou
                // client qui n'a rien reçu : rien n'a été pris à l'essaim,
                // l'obligation est sans objet. Annulée, pas levée : ce n'est
                // pas une clémence.
                if ($this->belowDownloadThreshold($downloaded, (int) ($hr['torrent_size_bytes'] ?? 0))) {
                    if ($this->hitAndRuns->markCancelled($id)) {
                        $counts['cancelled']++;
                    }

                    continue;
                }

                // Sursis unique : un seed engagé mais insuffisant à l'échéance
                // peut venir d'une connexion instable dont les annonces
                // n'atteignent pas toujours le tracker (ANTI_ABUSE.md) — le
                // sanctionner comme un abandon serait un faux positif. Le
                // sursis ne s'accorde qu'une fois par obligation
                // (`grace_extended_at`) : il protège l'aléa de connexion, pas
                // l'abandon répété.
                $progressPercent = (int) floor($seedSeconds * 100 / $required);

                if ($hr['grace_extended_at'] === null && $progressPercent >= $this->progressPercent()) {
                    $newDeadline = new \DateTimeImmutable(sprintf('+%d days', $this->progressGraceDays()));

                    if ($this->hitAndRuns->extendGrace($id, $newDeadline->format('Y-m-d H:i:s'))) {
                        $counts['extended']++;

                        $titre = isset($hr['torrent_title']) && $hr['torrent_title'] !== ''
                            ? sprintf(' : « %s »', (string) $hr['torrent_title'])
                            : '';

                        $this->notifications->notify(
                            $userId,
                            'torrent.hit_and_run',
                            'Sursis Hit & Run' . $titre . ' — seed engagé, délai prolongé de ' . $this->progressGraceDays() . ' jours',
                            '/parametres/hit-and-run',
                            null,
                            'hit_and_run',
                            $id,
                        );

                        continue;
                    }
                }

                if ($this->hitAndRuns->markExpired($id)) {
                    $counts['expired']++;
                    $expiredTorrents[] = (int) $hr['torrent_id'];

                    // Immunité Hit & Run : l'utilisateur a acheté une protection.
                    // L'obligation est toujours marquée expirée (la dette est là),
                    // mais aucune sanction n'est appliquée.
                    if ($this->isImmune($userId)) {
                        $titre = isset($hr['torrent_title']) && $hr['torrent_title'] !== ''
                            ? sprintf(' : « %s »', (string) $hr['torrent_title'])
                            : '';

                        $this->notifications->notify(
                            $userId,
                            'torrent.hit_and_run',
                            'Hit & Run expiré' . $titre . ' — protégé par votre immunité',
                            '/parametres/hit-and-run',
                            null,
                            'hit_and_run',
                            $id,
                        );
                        $counts['notified']++;

                        continue;
                    }

                    // Sanction automatique (ANTI_ABUSE.md) : le nombre
                    // d'infractions du membre fixe le palier — 1re : rappel,
                    // 2e : avertissement, 3e : avertissement sévère, ensuite :
                    // restriction du compte. Le seed est mesuré par le
                    // tracker : supprimer le torrent avant l'échéance se
                    // traduit par un seed qui n'avance plus.
                    $infractions = $this->hitAndRuns->countInfractionsForUser($userId, $this->infractionDecayDays());
                    $level = $this->sanctionForInfractionCount($infractions);

                    if ($this->hitAndRuns->sanction($id, $level)) {
                        $counts['sanctioned']++;

                        if ($level >= HitAndRunRepository::SANCTION_RESTRICTION) {
                            $niveau = $this->restrictionLevelForCount($infractions);
                            $this->users->raiseRestriction($userId, $niveau);

                            // Le tracker décide seul à chaque annonce : sans
                            // cette poussée, le blocage resterait décoratif.
                            if ($niveau >= self::LEVEL_NO_DOWNLOAD) {
                                $this->tracker->restrictDownload($userId, false);
                            }
                        }
                    }

                    // La notification nomme le torrent : une dette anonyme est
                    // impossible à comprendre, et le membre doit pouvoir
                    // retrouver ce qu'il a téléchargé. Elle annonce aussi la
                    // sanction — une sanction inconnue ne sert à rien.
                    $titre = isset($hr['torrent_title']) && $hr['torrent_title'] !== ''
                        ? sprintf(' : « %s »', (string) $hr['torrent_title'])
                        : '';

                    $this->notifications->notify(
                        $userId,
                        'torrent.hit_and_run',
                        'Hit & Run expiré' . $titre . ' — ' . $this->sanctionLabel($level),
                        '/parametres/hit-and-run',
                        null,
                        'hit_and_run',
                        $id,
                    );
                    $counts['notified']++;
                }
            }
        }

        // Les identifiants des torrents expirés restent du ressort du log
        // technique (aucun titre : règle Zero Log) ; la page de modération
        // montre les titres et les membres concernés.
        $detail = $expiredTorrents === []
            ? ''
            : ' — torrents : ' . implode(', ', array_unique($expiredTorrents));

        return sprintf(
            '%d membre(s) évalué(s), %d clôturé(s), %d annulé(s) faute de téléchargement, %d sursis, %d expiré(s) dont %d sanction(s) et %d notification(s)%s',
            $counts['users'],
            $counts['cleared'],
            $counts['cancelled'],
            $counts['extended'],
            $counts['expired'],
            $counts['sanctioned'],
            $counts['notified'],
            $detail,
        );
    }

    /**
     * Niveau de sanction pour un nombre d'infractions (ANTI_ABUSE.md).
     *
     * 1re → rappel, 2e → avertissement, 3e → avertissement sévère ; dès
     * `site.hr.sanctions.restriction_from` (défaut 4) → restriction du compte.
     */
    /**
     * Escalade des restrictions : infractions → niveau du compte.
     *
     * @return array<int, int>
     */
    public function restrictionSteps(): array
    {
        $steps = (array) $this->config->get('site.hr.sanctions.restriction_steps', []);

        if ($steps === []) {
            $steps = [
                (int) $this->config->get('site.hr.sanctions.restriction_from', 4)
                    => (int) $this->config->get('site.hr.sanctions.restriction_level', 1),
            ];
        }

        ksort($steps);

        return array_map('intval', $steps);
    }

    /**
     * Niveau de restriction mérité pour un nombre d'infractions : le plus
     * haut palier atteint, 0 sous le premier.
     */
    public function restrictionLevelForCount(int $count): int
    {
        $niveau = 0;

        foreach ($this->restrictionSteps() as $seuil => $palier) {
            if ($count >= $seuil) {
                $niveau = $palier;
            }
        }

        return $niveau;
    }

    public function sanctionForInfractionCount(int $count): int
    {
        if ($count <= 0) {
            return HitAndRunRepository::SANCTION_NONE;
        }

        if ($this->restrictionLevelForCount($count) > 0) {
            return HitAndRunRepository::SANCTION_RESTRICTION;
        }

        return min(HitAndRunRepository::SANCTION_SEVERE, $count);
    }

    public function sanctionLabel(int $level): string
    {
        return HitAndRunRepository::SANCTION_LABELS[$level] ?? (string) $level;
    }

    /**
     * Compteurs par statut pour un membre, sans appeler le tracker.
     *
     * Léger (une requête GROUP BY) : destiné au tableau de bord, où la
     * progression du seed se consulte sur la page dédiée.
     *
     * @return array<string, int>
     */
    public function countsForUser(int $userId): array
    {
        return $this->hitAndRuns->statsForUser($userId);
    }

    /**
     * Vue membre : liste paginée, orientée infractions par défaut.
     *
     * - `infractions` (défaut) : uniquement les H&R expirés, avec la sanction
     *   appliquée — ce que le membre doit voir en premier ;
     * - `all` : tout l'historique, enrichi du seed actuel pour les lignes
     *   encore en attente.
     *
     * @return array{items: array<int, array<string, mixed>>, stats: array<string, int>, total: int, pages: int}
     */
    public function overviewForUser(int $userId, int $page, int $perPage, string $scope = 'infractions'): array
    {
        $scope = $scope === 'all' ? 'all' : 'infractions';

        $total = $scope === 'all'
            ? $this->hitAndRuns->countForUser($userId)
            : $this->hitAndRuns->countInfractionsForUser($userId);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));

        $items = $scope === 'all'
            ? $this->hitAndRuns->listForUser($userId, $perPage, ($page - 1) * $perPage)
            : $this->hitAndRuns->listInfractionsForUser($userId, $perPage, ($page - 1) * $perPage);

        // Le seed actuel ne sert que sur l'historique complet (lignes en
        // attente) : les infractions sont tranchées, inutile de consulter le
        // tracker pour elles.
        $seed = $scope === 'all' ? $this->tracker->userTorrentStats($userId) : [];

        foreach ($items as &$item) {
            $item['seedtime_current_seconds'] = $seed[(int) $item['torrent_id']]['seedtime_seconds'] ?? null;
            $item['sanction_label'] = $this->sanctionLabel((int) ($item['sanction_level'] ?? 0));
        }
        unset($item);

        return [
            'items' => $items,
            'stats' => $this->hitAndRuns->statsForUser($userId),
            'total' => $total,
            'pages' => $pages,
        ];
    }

    /**
     * Vue staff : liste paginée, filtrable par statut.
     *
     * Chaque ligne porte le libellé de sa sanction (affiché directement).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
     */
    public function staffOverview(?string $status, int $page, int $perPage): array
    {
        $total = $this->hitAndRuns->countStaff($status);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));

        $items = $this->hitAndRuns->staffList($status, $perPage, ($page - 1) * $perPage);

        foreach ($items as &$item) {
            $item['sanction_label'] = $this->sanctionLabel((int) ($item['sanction_level'] ?? 0));
        }
        unset($item);

        return [
            'items' => $items,
            'total' => $total,
            'pages' => $pages,
        ];
    }

    /**
     * Annule les obligations en cours d'un torrent retiré du catalogue.
     *
     * Appelé par la publication quand un torrent passe en `removed` : plus
     * rien n'est annoncé, le membre ne peut plus tenir son obligation — la
     * laisser expirer ferait un faux positif (une dette impossible).
     *
     * @return int Nombre d'obligations annulées.
     */
    public function cancelForTorrent(int $torrentId): int
    {
        return $this->hitAndRuns->cancelForTorrent($torrentId);
    }

    /**
     * Lève un H&R (expiré ou encore en attente).
     *
     * @return array{ok: bool, error: string} Lève les ambiguïtés de waive() :
     *        'not_found' (inconnu) vs 'already_done' (déjà clôturé).
     */
    public function waive(int $id): array
    {
        $hr = $this->hitAndRuns->find($id);

        if ($hr === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $waived = $this->hitAndRuns->waive($id);

        return ['ok' => $waived, 'error' => $waived ? '' : 'already_done'];
    }
}
