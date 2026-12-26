<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;

/**
 * Corrige, ou rétablit, la résolution ou la source d'une fiche reprise d'après le
 * diagnostic (MigratedSheetDiagnosis).
 *
 * Fiche par fiche : rien n'est écrit si la fiche porte déjà autre chose que ce que
 * le diagnostic a lu (elle a changé depuis), ni si la valeur visée n'existe pas dans
 * le groupe. Chaque changement est journalisé avec les anciens slugs
 * (`torrent.sheet_resolution_fixed`, `torrent.sheet_source_fixed`), ce qui permet de
 * le rétablir. En simulation (`$write = false`), tous les contrôles tournent mais
 * rien n'est écrit. Le titre n'est pas touché : il se reconstruit ensuite par les
 * règles habituelles (page « Titres non convertis », `titles-apply`).
 */
final class MigratedSheetFixService
{
    public const TYPES = ['resolution' => 'torrent.sheet_resolution_fixed', 'source' => 'torrent.sheet_source_fixed'];
    public const UNDONE = ['resolution' => 'torrent.sheet_resolution_restored', 'source' => 'torrent.sheet_source_restored'];

    public const FIXED = 'fixed';
    public const WOULD = 'would';
    public const STALE = 'stale';
    public const MISSING = 'missing';
    public const UNDO_SKIPPED = 'undo_skipped';

    private const ARROW = ' → ';

    /** Nom du groupe de la fiche, par type de constat. */
    private const GROUPS = ['resolution' => 'resolution', 'source' => 'source'];

    /** Constat du diagnostic, par type de correction. */
    private const FINDING_TYPES = ['resolution' => 'résolution', 'source' => 'source'];

    public function __construct(
        private readonly TorrentAttributeRepository $attributes,
        private readonly ModerationLogRepository $log,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows Lignes de l'aperçu (avec valeurs de la fiche et description).
     * @param list<string> $confidences Niveaux de confiance acceptés.
     * @param string $type `resolution` ou `source`.
     * @param string|null $only Ne garde que les constats de cette valeur de la fiche ('bluray')…
     * @param string|null $into …vers cette valeur ('webrip').
     * @return list<array{id: int, title: string, from: string, to: string, outcome: string}>
     */
    public function apply(array $rows, string $type, array $confidences, int $staffId, bool $write, ?string $only = null, ?string $into = null, ?int $limit = null): array
    {
        $results = [];

        foreach ($rows as $row) {
            if ($row['status'] === MigratedTitleCatchUp::CONFORME) {
                continue;
            }

            foreach (MigratedSheetDiagnosis::findings($row) as $finding) {
                if ($finding['type'] !== self::FINDING_TYPES[$type]
                    || $finding['to'] === '' || $finding['from'] === ''
                    || !in_array($finding['confidence'], $confidences, true)
                    || ($only !== null && $finding['from'] !== $only)
                    || ($into !== null && $finding['to'] !== $into)) {
                    continue;
                }

                if ($limit !== null && count($results) >= $limit) {
                    break 2;
                }

                $results[] = [
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'from' => $finding['from'],
                    'to' => $finding['to'],
                    'outcome' => $this->change($row['id'], $type, $finding['from'], $finding['to'], $staffId, $write, self::TYPES[$type]),
                ];
            }
        }

        return $results;
    }

    /**
     * Rétablit les valeurs d'avant pour les fiches dont le dernier changement vient de `apply()`
     * et qui portent toujours la valeur posée.
     *
     * @param list<int> $ids
     * @return list<array{id: int, title: string, from: string, to: string, outcome: string}>
     */
    public function undo(array $ids, string $type, int $staffId, bool $write, ?int $limit = null): array
    {
        $results = [];

        foreach (array_chunk($ids, 100) as $chunk) {
            foreach ($this->log->changesFor($chunk, [self::TYPES[$type], self::UNDONE[$type]]) as $id => $changes) {
                $last = $changes[array_key_last($changes)];
                $parts = explode(self::ARROW, $last['detail'], 2);

                if ($last['action'] !== self::TYPES[$type] || count($parts) !== 2) {
                    continue;
                }

                if ($limit !== null && count($results) >= $limit) {
                    break 2;
                }

                // Une fiche qui portait plusieurs valeurs avant la correction ne se rétablit pas à la main : on la signale.
                $outcome = str_contains($parts[0], ',')
                    ? self::UNDO_SKIPPED
                    : $this->change($id, $type, $parts[1], $parts[0], $staffId, $write, self::UNDONE[$type]);

                $results[] = ['id' => $id, 'title' => '', 'from' => $parts[1], 'to' => $parts[0], 'outcome' => $outcome];
            }
        }

        return $results;
    }

    private function change(int $id, string $type, string $from, string $to, int $staffId, bool $write, string $action): string
    {
        $group = self::GROUPS[$type];
        $now = $this->attributes->slugsInGroup($id, $group);

        if (implode(',', $now) !== $from) {
            return self::STALE;
        }

        if (!$write) {
            return $this->attributes->valueExistsFor($id, $group, $to) ? self::WOULD : self::MISSING;
        }

        $before = $this->attributes->replaceInGroupBySlug($id, $group, $to);

        if ($before === null) {
            return self::MISSING;
        }

        $this->log->record($staffId, $action, 'torrent', $id, implode(',', $before) . self::ARROW . $to);

        return self::FIXED;
    }
}
