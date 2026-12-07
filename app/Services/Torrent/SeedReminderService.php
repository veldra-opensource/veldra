<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\TorrentSeedReminderRepository;
use AtlasTorrent\Services\NotificationService;

/**
 * Relance des auteurs dont la publication en attente n'est pas en seed.
 *
 * Une publication n'est validée que si son auteur seede, et elle est refusée
 * d'office au bout de `torrent.auto_reject_unseeded_hours` heures. Entre les
 * deux, l'auteur est prévenu à des paliers fixes (1 h, 6 h, 12 h, 24 h, 36 h,
 * 44 h après la publication, ceux qui tombent avant le refus).
 *
 * Anti-spam :
 * - une relance par palier et par publication, au plus ;
 * - une seule notification par auteur et par passe, qui regroupe toutes ses
 *   publications concernées ;
 * - rien tant que la relance précédente n'est pas lue : le palier est alors
 *   compté comme fait, l'auteur ne reçoit pas de rattrapage à la lecture ;
 * - au moins ECART_MIN_HEURES heures entre deux relances au même auteur.
 *
 * Comme pour le refus, seule une absence de seed confirmée par le tracker
 * déclenche une relance : tracker muet, personne n'est dérangé.
 */
final class SeedReminderService
{
    public const TYPE = 'torrent.unseeded';

    /** Paliers de relance, en heures après la publication. */
    public const PALIERS = [1, 6, 12, 24, 36, 44];

    private const ECART_MIN_HEURES = 3;

    /** Taille d’un lot de vérifications auprès du tracker. */
    private const LOT = 500;

    private const TITRE_MAX = 50;

    public function __construct(
        private readonly TorrentSeedReminderRepository $reminders,
        private readonly SeedVerificationService $seedCheck,
        private readonly NotificationRepository $history,
        private readonly NotificationService $notifications,
        private readonly UnseededRejectionService $rejection,
    ) {
    }

    /**
     * Paliers qui tombent avant le refus automatique (tous s'il est désactivé).
     *
     * @return list<int>
     */
    public function paliers(int $rejectHours): array
    {
        return array_values(array_filter(
            self::PALIERS,
            static fn (int $h): bool => $rejectHours === 0 || $h < $rejectHours,
        ));
    }

    /**
     * @return array{notified: int, waiting: int, spaced: int, seeding: int, unknown: int}
     */
    public function run(): array
    {
        $counts = ['notified' => 0, 'waiting' => 0, 'spaced' => 0, 'seeding' => 0, 'unknown' => 0];
        $rejectHours = $this->rejection->hours();
        $paliers = $this->paliers($rejectHours);

        if ($paliers === []) {
            return $counts;
        }

        $parAuteur = [];
        $afterId = 0;

        do {
            $page = $this->reminders->pendingSince($paliers[0], self::LOT, $afterId);
            $dues = [];

            foreach ($page as $ref) {
                $afterId = $ref['id'];
                $palier = $this->palierAtteint($ref['age_minutes'], $paliers);

                if ($palier > $ref['level']) {
                    $dues[$ref['id']] = $ref + ['due' => $palier];
                }
            }

            if ($dues === []) {
                continue;
            }

            $seeds = $this->seedCheck->statuses(array_column($dues, 'uploader_id', 'id'));
            foreach ($dues as $id => $ref) {
                $statut = $seeds[$id] ?? SeedVerificationService::INCONNU;

                if ($statut === SeedVerificationService::NON_SEEDE) {
                    $parAuteur[$ref['uploader_id']][] = $ref;
                } elseif ($statut === SeedVerificationService::SEEDE) {
                    $counts['seeding']++;
                } else {
                    $counts['unknown']++;
                }
            }
        } while (count($page) === self::LOT);

        foreach ($parAuteur as $auteurId => $refs) {
            $precedente = $this->history->latestOfType($auteurId, self::TYPE);

            if ($precedente !== null && !$precedente['is_read']) {
                $this->marquer($refs, false);
                $counts['waiting']++;
                continue;
            }

            if ($precedente !== null && $precedente['minutes_ago'] < self::ECART_MIN_HEURES * 60) {
                $counts['spaced']++;
                continue;
            }

            $this->notifications->notify($auteurId, self::TYPE, $this->message($refs, $rejectHours), '/upload#mes-envois');
            $this->marquer($refs, true);
            $counts['notified']++;
        }

        return $counts;
    }

    /**
     * Texte de la relance : une publication nommée, ou le nombre concerné.
     *
     * @param non-empty-list<array{title: string, age_minutes: int}> $refs
     */
    public function message(array $refs, int $rejectHours): string
    {
        $seule = count($refs) === 1;

        $texte = $seule
            ? sprintf(
                'Aucun partage détecté sur Veldra pour « %s ». Démarrez votre client pour débloquer la validation',
                mb_strimwidth($refs[0]['title'], 0, self::TITRE_MAX, '…'),
            )
            : sprintf(
                'Veldra ne détecte aucun partage pour %d de vos publications. Démarrez votre client pour débloquer la validation',
                count($refs),
            );

        if ($rejectHours > 0) {
            $plusVieille = max(array_column($refs, 'age_minutes'));
            $reste = max(1, (int) ceil(($rejectHours * 60 - $plusVieille) / 60));
            $texte .= sprintf(
                ', sinon %s sera refusée dans environ %d h',
                $seule ? 'elle' : 'la plus ancienne',
                $reste,
            );
        }

        return mb_strimwidth($texte . '.', 0, 190, '…');
    }

    /**
     * Dernier palier franchi (1 pour le premier, 0 si aucun).
     *
     * @param list<int> $paliers
     */
    private function palierAtteint(int $ageMinutes, array $paliers): int
    {
        $niveau = 0;

        foreach ($paliers as $i => $heures) {
            if ($ageMinutes >= $heures * 60) {
                $niveau = $i + 1;
            }
        }

        return $niveau;
    }

    /**
     * @param list<array{id: int, due: int}> $refs
     */
    private function marquer(array $refs, bool $envoyee): void
    {
        foreach ($refs as $ref) {
            $this->reminders->record($ref['id'], $ref['due'], $envoyee);
        }
    }
}
