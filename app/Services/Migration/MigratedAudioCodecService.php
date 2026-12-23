<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;

/**
 * Remplit le « Codec audio » des fiches reprises à partir du rapport MediaInfo
 * de leur NFO (`MediaInfoReader::audioCodecSlugs`).
 *
 * Ne touche qu'aux fiches dont le codec audio est vide : une valeur cochée par
 * le membre n'est jamais remplacée. Chaque remplissage est journalisé
 * (`torrent.audio_codec_filled`, détail = valeurs posées) et peut être annulé :
 * seules les valeurs posées par ce service sont retirées. En simulation
 * (`$write = false`), rien n'est écrit.
 */
final class MigratedAudioCodecService
{
    public const FILLED = 'torrent.audio_codec_filled';
    public const UNDONE = 'torrent.audio_codec_undone';

    public function __construct(
        private readonly MigratedTorrentRepository $migrated,
        private readonly TorrentAttributeRepository $attributes,
        private readonly ModerationLogRepository $log,
    ) {
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{id: int, slugs: list<string>, written: bool}> Une ligne par fiche remplie (ou qui le serait).
     */
    public function fill(array $memberIds, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($memberIds as $memberId) {
            foreach ($this->migrated->sheetAuditRowsOf($memberId) as $row) {
                if ($limit !== null && count($results) >= $limit) {
                    return $results;
                }

                $slugs = MediaInfoReader::audioCodecSlugs($row['nfo']);

                if ($slugs === [] || in_array('codec-audio', $row['groups'], true)) {
                    continue;
                }

                $valueIds = $this->migrated->valueIdsBySlugs($row['category_id'], ['codec-audio' => $slugs]);

                if ($valueIds === []) {
                    continue;
                }

                if ($write) {
                    $this->attributes->attach($row['id'], array_values(array_unique([...$this->attributes->idsForTorrent($row['id']), ...$valueIds])));
                    $this->log->record($staffId, self::FILLED, 'torrent', $row['id'], implode(',', $valueIds));
                }

                $results[] = ['id' => $row['id'], 'slugs' => $slugs, 'written' => $write];
            }
        }

        return $results;
    }

    /**
     * Retire les valeurs posées par `fill()` sur les fiches dont c'est le dernier
     * remplissage non annulé.
     *
     * @param list<int> $memberIds
     * @return list<array{id: int, slugs: list<string>, written: bool}>
     */
    public function undo(array $memberIds, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($memberIds as $memberId) {
            $ids = array_column($this->migrated->sheetAuditRowsOf($memberId), 'id');

            foreach (array_chunk($ids, 100) as $chunk) {
                foreach ($this->log->changesFor($chunk, [self::FILLED, self::UNDONE]) as $torrentId => $changes) {
                    $last = $changes[array_key_last($changes)];

                    if ($last['action'] !== self::FILLED) {
                        continue;
                    }

                    if ($limit !== null && count($results) >= $limit) {
                        return $results;
                    }

                    $placed = array_map('intval', explode(',', $last['detail']));

                    if ($write) {
                        $this->attributes->attach($torrentId, array_values(array_diff($this->attributes->idsForTorrent($torrentId), $placed)));
                        $this->log->record($staffId, self::UNDONE, 'torrent', $torrentId, $last['detail']);
                    }

                    $results[] = ['id' => $torrentId, 'slugs' => [], 'written' => $write];
                }
            }
        }

        return $results;
    }
}
