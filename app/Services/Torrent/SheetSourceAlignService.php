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
     * @return array{aligned: int, nothing: int, gone: int}
     */
    public function alignMany(array $torrentIds, int $moderatorId): array
    {
        $bilan = ['aligned' => 0, 'nothing' => 0, 'gone' => 0];

        foreach (array_values(array_unique($torrentIds)) as $id) {
            $statut = $this->align($id, $moderatorId)['status'];
            ++$bilan[$statut];
        }

        return $bilan;
    }

    /** @return array{status: string, to: string|null} */
    public function align(int $torrentId, int $moderatorId): array
    {
        $item = $this->publications->pendingByIds([$torrentId])[0] ?? null;

        if ($item === null) {
            return ['status' => self::GONE, 'to' => null];
        }

        $fiche = $this->sheets->sheetsFor([$torrentId])[$torrentId] ?? [];
        $cible = TitleSheetChecker::sourceFix((string) $item['title'], $fiche);

        if ($cible === null) {
            return ['status' => self::NOTHING, 'to' => null];
        }

        $avant = $this->attributes->replaceInGroup($torrentId, 'Source', $cible);

        if ($avant === null) {
            return ['status' => self::NOTHING, 'to' => null];
        }

        $this->log->record($moderatorId, 'torrent.sheet_source_aligned', 'torrent', $torrentId, implode(', ', $avant) . ' → ' . $cible);

        return ['status' => self::ALIGNED, 'to' => $cible];
    }
}
