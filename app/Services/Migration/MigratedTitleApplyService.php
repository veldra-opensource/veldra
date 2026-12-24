<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentRepository;

/**
 * Applique (ou annule) les titres proposés par l'aperçu pour les fiches reprises.
 *
 * Fiche par fiche, avec les mêmes garde-fous que le renommage manuel du staff :
 * rien n'est écrit si la fiche a disparu, si son titre a changé depuis
 * l'aperçu, ou si un autre torrent porte déjà le titre visé. Chaque changement
 * est journalisé avec l'ancien titre (`torrent.title_migrated`), ce qui permet
 * de revenir en arrière (`torrent.title_migration_undone`). En simulation
 * (`$write = false`), tous les contrôles tournent mais rien n'est écrit.
 */
final class MigratedTitleApplyService
{
    public const APPLIED = 'torrent.title_migrated';
    public const UNDONE = 'torrent.title_migration_undone';

    public const RENAMED = 'renamed';
    public const WOULD = 'would';
    public const UNCHANGED = 'unchanged';
    public const STALE = 'stale';
    public const TAKEN = 'taken';
    public const INVALID = 'invalid';
    public const GONE = 'gone';
    public const NOT_FOUND = 'not_found';
    public const MISMATCH = 'mismatch';

    private const ARROW = ' → ';

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly ModerationLogRepository $log,
    ) {
    }

    /**
     * @param list<array{id: int, title: string, status: string, proposed: string|null}> $rows Lignes de l'aperçu.
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function apply(array $rows, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach ($rows as $row) {
            if ($row['status'] !== MigratedTitleCatchUp::A_CORRIGER || $row['proposed'] === null) {
                continue;
            }

            if ($limit !== null && count($results) >= $limit) {
                break;
            }

            $results[] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'proposed' => $row['proposed'],
                'outcome' => $this->change($row['id'], $row['title'], $row['proposed'], $staffId, $write, self::APPLIED),
            ];
        }

        return $results;
    }

    /**
     * Prépare l'application d'une liste de titres voulus (`TitleList`) : ne garde que
     * ceux qui suivent la convention et dont la résolution ne contredit ni les noms
     * de fichiers ni la fiche. Les autres sont rendus avec la raison du refus.
     *
     * @param list<array{id: int, title: string, status: string, proposed: string|null, sheet: string, files: string}> $rows Lignes de l'aperçu des fiches visées.
     * @param array<int, string> $wanted Titre voulu, par identifiant de fiche.
     * @return array{ready: list<array<string, mixed>>, refused: list<array{id: int, title: string, proposed: string, outcome: string}>}
     */
    public function fromList(array $rows, array $wanted): array
    {
        $byId = [];

        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }

        $ready = [];
        $refused = [];

        foreach ($wanted as $id => $title) {
            $row = $byId[$id] ?? null;
            $outcome = match (true) {
                $row === null => self::NOT_FOUND,
                !MigratedTitleCatchUp::isConventional($title) || mb_strlen($title) > 255 => self::INVALID,
                self::contradictsResolution($row, $title) => self::MISMATCH,
                default => null,
            };

            if ($outcome !== null || $row === null) {
                $refused[] = ['id' => $id, 'title' => $row['title'] ?? '', 'proposed' => $title, 'outcome' => (string) $outcome];

                continue;
            }

            $ready[] = ['status' => MigratedTitleCatchUp::A_CORRIGER, 'proposed' => $title] + $row;
        }

        return ['ready' => $ready, 'refused' => $refused];
    }

    /**
     * Les noms de fichiers font foi, à défaut la fiche. Une fiche SD, ou sans
     * information de résolution, ne contredit rien.
     *
     * @param array{sheet: string, files: string} $row
     */
    private function contradictsResolution(array $row, string $title): bool
    {
        $known = $row['files'] !== '' ? $row['files'] : $row['sheet'];
        $expected = [];

        foreach (array_filter(array_map('trim', explode(',', $known))) as $resolution) {
            $resolution = $resolution === '4k-2160p' ? '2160p' : $resolution;

            if ($resolution !== 'sd') {
                $expected[] = $resolution;
            }
        }

        $written = MigratedTitleCatchUp::titleResolution($title);

        return $expected !== [] && ($written === null || !in_array($written, $expected, true));
    }

    /**
     * Remet l'ancien titre des fiches dont le dernier changement vient de `apply()`,
     * si leur titre est toujours celui qui avait été posé.
     *
     * @param list<array{id: int, title: string}> $rows
     * @return list<array{id: int, title: string, proposed: string, outcome: string}>
     */
    public function undo(array $rows, int $staffId, bool $write, ?int $limit = null, string $applied = self::APPLIED, string $undone = self::UNDONE): array
    {
        $current = [];

        foreach ($rows as $row) {
            $current[$row['id']] = $row['title'];
        }

        $results = [];

        foreach (array_chunk(array_keys($current), 100) as $ids) {
            foreach ($this->log->changesFor($ids, [$applied, $undone]) as $id => $changes) {
                $last = $changes[array_key_last($changes)];
                $parts = explode(self::ARROW, $last['detail'], 2);

                if ($last['action'] !== $applied || count($parts) !== 2 || $parts[1] !== $current[$id]) {
                    continue;
                }

                if ($limit !== null && count($results) >= $limit) {
                    break 2;
                }

                $results[] = [
                    'id' => $id,
                    'title' => $current[$id],
                    'proposed' => $parts[0],
                    'outcome' => $this->change($id, $current[$id], $parts[0], $staffId, $write, $undone),
                ];
            }
        }

        return $results;
    }

    public function change(int $id, string $from, string $to, int $staffId, bool $write, string $action): string
    {
        $now = $this->torrents->titleAndStatus($id);
        $detail = $from . self::ARROW . $to;

        if ($now === null || $now['status'] === 'removed') {
            return self::GONE;
        }

        if ($to === '' || mb_strlen($to) > 255 || mb_strlen($detail) > 255) {
            return self::INVALID;
        }

        if ($now['title'] !== $from || $from === $to) {
            return $now['title'] === $to ? self::UNCHANGED : self::STALE;
        }

        if ($this->torrents->titleTakenByOther($id, $to)) {
            return self::TAKEN;
        }

        if (!$write) {
            return self::WOULD;
        }

        if (!$this->torrents->correctTitle($id, $from, $to)) {
            return self::STALE;
        }

        $this->log->record($staffId, $action, 'torrent', $id, $detail);

        return self::RENAMED;
    }
}
