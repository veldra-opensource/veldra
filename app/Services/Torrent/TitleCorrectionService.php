<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Remet le titre d'une publication dans l'ordre de la convention, avec trace.
 *
 * Deux usages : un modérateur applique le titre conseillé d'une publication en
 * attente, ou le site corrige seul le titre au moment de la publication. Dans
 * les deux cas le titre précédent est journalisé, donc le staff peut relire
 * chaque correction et la défaire.
 *
 * Le titre n'est changé que si TitleNormalizer le juge sûr (voir `safe`) et
 * qu'aucune autre publication ne porte déjà le titre proposé.
 */
final class TitleCorrectionService
{
    public const APPLIED = 'applied';
    public const NOTHING = 'nothing';
    public const TAKEN = 'taken';
    public const GONE = 'gone';

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly ModerationLogService $log,
    ) {
    }

    /** Correction décidée par un modérateur, sur une publication en attente. */
    public function applyByModerator(int $torrentId, int $moderatorId): string
    {
        return $this->correct($torrentId, ['pending'], $moderatorId, 'torrent.title_corrected');
    }

    /**
     * Correction faite par le site à la publication.
     *
     * @return array{from: string, to: string}|null Les deux titres si elle a eu lieu.
     */
    public function applyOnPublication(int $torrentId): ?array
    {
        $avant = $this->torrents->titleAndStatus($torrentId);

        if ($this->correct($torrentId, ['pending', 'active'], null, 'torrent.title_auto_corrected') !== self::APPLIED) {
            return null;
        }

        $apres = $this->torrents->titleAndStatus($torrentId);

        return $avant === null || $apres === null ? null : ['from' => $avant['title'], 'to' => $apres['title']];
    }

    /**
     * @param list<string> $statuses
     */
    private function correct(int $torrentId, array $statuses, ?int $staffId, string $action): string
    {
        $torrent = $this->torrents->titleAndStatus($torrentId);

        if ($torrent === null || !in_array($torrent['status'], $statuses, true)) {
            return self::GONE;
        }

        $actuel = $torrent['title'];
        $propose = TitleConventionChecker::suggestion($actuel);

        if ($propose === null) {
            return self::NOTHING;
        }

        // Deux publications au même titre deviennent indistinguables dans le
        // catalogue : on laisse le staff trancher à la main.
        if ($this->torrents->titleTakenByOther($torrentId, $propose)) {
            return self::TAKEN;
        }

        // Si le titre a changé entre-temps, sa version l'emporte.
        if (!$this->torrents->correctTitle($torrentId, $actuel, $propose)) {
            return self::NOTHING;
        }

        $this->log->record($staffId, $action, 'torrent', $torrentId, $actuel);

        return self::APPLIED;
    }
}
