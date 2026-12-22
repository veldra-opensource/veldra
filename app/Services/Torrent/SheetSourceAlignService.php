<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * « Aligner la fiche sur le titre » : un modérateur met la Source de la fiche
 * d'une publication en attente d'accord avec ce que dit son titre.
 *
 * Geste à l'initiative du modérateur, publication par publication : un titre
 * qui dit HDLight sur un fichier de 2 Go a raison contre une fiche « Remux »,
 * mais l'inverse existe, et seul le modérateur le voit. L'ancienne valeur est
 * journalisée, donc la correction se relit et se défait.
 *
 * Une publication dont une correction avait été demandée à l'auteur sort de
 * l'onglet « Correction demandée » dès qu'il ne reste plus rien à corriger
 * (fiche d'accord avec le titre, titre complet) : le staff a réglé la cause,
 * il n'y a plus de réponse à attendre.
 */
final class SheetSourceAlignService
{
    public const ALIGNED = 'aligned';
    public const NOTHING = 'nothing';
    public const GONE = 'gone';

    public function __construct(
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentReleaseTagsRepository $sheets,
        private readonly TorrentAttributeRepository $attributes,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * Même geste sur plusieurs publications cochées.
     *
     * @param list<int> $torrentIds
     * @return array{aligned: int, nothing: int, gone: int, released: int}
     */
    public function alignMany(array $torrentIds, int $moderatorId): array
    {
        $bilan = ['aligned' => 0, 'nothing' => 0, 'gone' => 0, 'released' => 0];

        foreach (array_values(array_unique($torrentIds)) as $id) {
            $resultat = $this->align($id, $moderatorId);
            ++$bilan[$resultat['status']];
            $bilan['released'] += $resultat['released'] ? 1 : 0;
        }

        return $bilan;
    }

    /** @return array{status: string, to: string|null, released: bool} */
    public function align(int $torrentId, int $moderatorId): array
    {
        $item = $this->publications->pendingByIds([$torrentId])[0] ?? null;

        if ($item === null) {
            return ['status' => self::GONE, 'to' => null, 'released' => false];
        }

        $fiche = $this->sheets->sheetsFor([$torrentId])[$torrentId] ?? [];
        $cible = TitleSheetChecker::sourceFix((string) $item['title'], $fiche);

        if ($cible === null) {
            // Rien à changer, mais une correction déjà réglée (à la main ou
            // par un geste précédent) ne doit pas rester dans son onglet.
            return ['status' => self::NOTHING, 'to' => null, 'released' => $this->releaseIfResolved($item)];
        }

        $avant = $this->attributes->replaceInGroup($torrentId, 'Source', $cible);

        if ($avant === null) {
            return ['status' => self::NOTHING, 'to' => null, 'released' => false];
        }

        $this->log->record($moderatorId, 'torrent.sheet_source_aligned', 'torrent', $torrentId, implode(', ', $avant) . ' → ' . $cible);

        return ['status' => self::ALIGNED, 'to' => $cible, 'released' => $this->releaseIfResolved($item)];
    }

    /**
     * Retire la demande de correction quand plus rien ne contredit le titre.
     *
     * @param array<string, mixed> $item Publication en attente, telle que la lit la file.
     */
    private function releaseIfResolved(array $item): bool
    {
        if (($item['correction_requested_at'] ?? null) === null) {
            return false;
        }

        $id = (int) $item['id'];
        $titre = (string) $item['title'];
        $fiche = $this->sheets->sheetsFor([$id])[$id] ?? [];

        if (TitleSheetChecker::mismatches($titre, $fiche) !== [] || TitleConventionChecker::missing($titre) !== []) {
            return false;
        }

        $this->publications->clearCorrectionRequest($id);

        return true;
    }
}
