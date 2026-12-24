<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\MigratedTorrentRepository;

/**
 * Ajoute les codecs au titre des fiches reprises déjà au bon format
 * (`Steak.2007.VFF.WEBRip` → `Steak.2007.VFF.WEBRip.MP3.XviD`), d'après les
 * codecs cochés sur la fiche (`LegacyCodecTags`).
 *
 * Ne touche qu'aux titres conformes sans espace et sans codec déjà nommé.
 * Même garde-fous, même journal et même annulation que
 * `MigratedTitleApplyService`, avec ses propres actions
 * (`torrent.title_detailed`, `torrent.title_detail_undone`).
 */
final class MigratedTitleDetailService
{
    public const DETAILED = 'torrent.title_detailed';
    public const UNDONE = 'torrent.title_detail_undone';

    public function __construct(
        private readonly MigratedTorrentRepository $migrated,
        private readonly MigratedTitleApplyService $titles,
    ) {
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function apply(array $memberIds, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($memberIds as $memberId) {
            $results = array_merge($results, $this->detail($this->migrated->titleRowsOf($memberId), $staffId, $write, $limit === null ? null : $limit - count($results)));
        }

        return $results;
    }

    /**
     * Même ajout de codecs pour des fiches désignées par identifiant, reprises ou non.
     *
     * @param list<int> $ids
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function applyIds(array $ids, int $staffId, bool $write, ?int $limit = null): array
    {
        return $this->detail($this->migrated->titleRowsByIds($ids), $staffId, $write, $limit);
    }

    /**
     * @param list<array{id: int, title: string}> $rows
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    private function detail(array $rows, int $staffId, bool $write, ?int $limit): array
    {
        $results = [];
        $codecs = $this->migrated->codecSlugsFor(array_column($rows, 'id'));

        foreach ($rows as $row) {
            if ($limit !== null && count($results) >= $limit) {
                break;
            }

            if (!MigratedTitleCatchUp::isConventional($row['title'])) {
                continue;
            }

            $detailed = LegacyCodecTags::append($row['title'], $codecs[$row['id']]['video'] ?? [], $codecs[$row['id']]['audio'] ?? []);

            if ($detailed === null) {
                continue;
            }

            $results[] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'proposed' => $detailed,
                'outcome' => $this->titles->change($row['id'], $row['title'], $detailed, $staffId, $write, self::DETAILED),
            ];
        }

        return $results;
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function undoIds(array $ids, int $staffId, bool $write, ?int $limit = null): array
    {
        $rows = array_map(
            static fn (array $row): array => ['id' => $row['id'], 'title' => $row['title']],
            $this->migrated->titleRowsByIds($ids),
        );

        return $this->titles->undo($rows, $staffId, $write, $limit, self::DETAILED, self::UNDONE);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function undo(array $memberIds, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($memberIds as $memberId) {
            $rows = array_map(
                static fn (array $row): array => ['id' => $row['id'], 'title' => $row['title']],
                $this->migrated->titleRowsOf($memberId),
            );

            $left = $limit === null ? null : $limit - count($results);

            if ($left !== null && $left <= 0) {
                break;
            }

            $results = array_merge($results, $this->titles->undo($rows, $staffId, $write, $left, self::DETAILED, self::UNDONE));
        }

        return $results;
    }
}
