<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;

/**
 * Comble les attributs de fiche des fiches reprises qui se lisent sur l'ancien
 * site : codec vidéo, sous-titres, genres, décennie (`LegacySheetAttributes`).
 *
 * Un groupe n'est rempli que s'il est vide sur la fiche : une valeur cochée par
 * le membre ou par TMDB n'est jamais remplacée. Chaque remplissage est
 * journalisé (`torrent.sheet_attributes_filled`, détail = valeurs posées) et
 * peut être annulé : seules les valeurs posées par ce service sont retirées.
 * En simulation (`$write = false`), rien n'est écrit.
 */
final class MigratedSheetFillService
{
    public const FILLED = 'torrent.sheet_attributes_filled';
    public const UNDONE = 'torrent.sheet_attributes_undone';

    public function __construct(
        private readonly MigratedTorrentRepository $migrated,
        private readonly TorrentAttributeRepository $attributes,
        private readonly ModerationLogRepository $log,
    ) {
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{id: int, groups: list<string>}> Une ligne par fiche remplie (ou qui le serait).
     */
    public function fill(array $memberIds, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($memberIds as $memberId) {
            foreach ($this->migrated->sheetAuditRowsOf($memberId) as $row) {
                if ($limit !== null && count($results) >= $limit) {
                    return $results;
                }

                $wanted = array_filter(
                    LegacySheetAttributes::attributesFor($row['category_slug'], $row['description'], $row['nfo']),
                    static fn (string $group): bool => !in_array($group, $row['groups'], true),
                    ARRAY_FILTER_USE_KEY,
                );

                $valueIds = $this->migrated->valueIdsBySlugs($row['category_id'], $wanted);

                if ($valueIds === []) {
                    continue;
                }

                if ($write) {
                    $this->attributes->attach($row['id'], array_values(array_unique([...$this->attributes->idsForTorrent($row['id']), ...$valueIds])));
                    $this->log->record($staffId, self::FILLED, 'torrent', $row['id'], implode(',', $valueIds));
                }

                $results[] = ['id' => $row['id'], 'groups' => array_keys($wanted)];
            }
        }

        return $results;
    }

    /**
     * Retire les valeurs posées par `fill()` sur les fiches dont c'est le dernier
     * remplissage non annulé.
     *
     * @param list<int> $memberIds
     * @return list<array{id: int, groups: list<string>}>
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

                    $results[] = ['id' => $torrentId, 'groups' => []];
                }
            }
        }

        return $results;
    }
}
