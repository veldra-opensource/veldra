<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;

/**
 * Aperçu, en lecture seule, des titres des fiches reprises d'un membre.
 *
 * Pour chaque fiche encore en ligne : conforme, à corriger (avec le titre
 * proposé) ou à vérifier (avec la raison), d'après la fiche, le NFO et les
 * noms de fichiers (MigratedTitleCatchUp). Y ajoute ce que le journal de
 * modération sait déjà des corrections de titre. N'écrit rien nulle part :
 * l'application des titres est une autre étape, décidée après lecture.
 */
final class MigratedTitlePreviewService
{
    /** Taille des lots de lecture : assez petits pour rester légers, assez grands pour peu de requêtes. */
    private const CHUNK = 100;

    /** Actions du journal qui changent le titre d'une publication. */
    public const TITLE_ACTIONS = [
        'torrent.title_normalized',
        'torrent.title_completed',
        'torrent.title_auto_corrected',
        'torrent.title_corrected',
        'torrent.title_renamed',
        MigratedTitleApplyService::APPLIED,
        MigratedTitleApplyService::UNDONE,
        MigratedTitleDetailService::DETAILED,
        MigratedTitleDetailService::UNDONE,
    ];

    private const GROUPS = ['resolution', 'langue-audio', 'source', 'decoupage', 'codec-video', 'codec-audio'];

    public function __construct(
        private readonly MigratedTorrentRepository $torrents,
        private readonly TorrentReleaseTagsRepository $tags,
        private readonly ModerationLogRepository $log,
    ) {
    }

    /**
     * @return array{
     *     rows: list<array{id: int, title: string, category: string, sheet: string, files: string, nfo: string, status: string, proposed: string|null, reason: string|null}>,
     *     counts: array<string, int>,
     *     reasons: array<string, int>,
     *     readable: int,
     *     changed: int,
     *     examples: list<array{id: int, before: string, after: string, action: string}>
     * }
     */
    public function preview(int $memberId, bool $migratedOnly = true): array
    {
        return $this->build($this->torrents->titleRowsOf($memberId, $migratedOnly));
    }

    /**
     * Même aperçu pour des fiches désignées par leur identifiant, reprises ou non.
     *
     * Sert aux fiches qui ne portent pas la marque de reprise, par exemple
     * restaurées sous un autre compte. Même analyse, même lecture seule.
     *
     * @param list<int> $ids
     * @return array{
     *     rows: list<array{id: int, title: string, category: string, sheet: string, files: string, nfo: string, status: string, proposed: string|null, reason: string|null}>,
     *     counts: array<string, int>,
     *     reasons: array<string, int>,
     *     readable: int,
     *     changed: int,
     *     examples: list<array{id: int, before: string, after: string, action: string}>
     * }
     */
    public function previewIds(array $ids): array
    {
        return $this->build($this->torrents->titleRowsByIds($ids));
    }

    /**
     * @param list<array{id: int, title: string, category_slug: string, nfo: string, description: string}> $sheets
     * @return array{
     *     rows: list<array{id: int, title: string, category: string, sheet: string, files: string, nfo: string, status: string, proposed: string|null, reason: string|null}>,
     *     counts: array<string, int>,
     *     reasons: array<string, int>,
     *     readable: int,
     *     changed: int,
     *     examples: list<array{id: int, before: string, after: string, action: string}>
     * }
     */
    private function build(array $sheets): array
    {
        $rows = [];
        $counts = [MigratedTitleCatchUp::CONFORME => 0, MigratedTitleCatchUp::A_CORRIGER => 0, MigratedTitleCatchUp::A_VERIFIER => 0];
        $reasons = [];
        $readable = 0;

        foreach (array_chunk($sheets, self::CHUNK) as $chunk) {
            $ids = array_map(static fn (array $sheet): int => $sheet['id'], $chunk);
            $grouped = $this->tags->slugsFor($ids, self::GROUPS);
            $files = $this->torrents->filePathsFor($ids);

            foreach ($chunk as $sheet) {
                $sheetValues = $grouped[$sheet['id']] ?? [];
                $measured = $sheet['nfo'] === '' ? null : MediaInfoReader::resolutionSlug($sheet['nfo']);
                $verdict = MigratedTitleCatchUp::classify(
                    $sheet['title'],
                    $sheet['category_slug'],
                    $sheetValues,
                    $measured,
                    $files[$sheet['id']] ?? [],
                    $sheet['description'],
                );

                $counts[$verdict['status']]++;

                if ($verdict['reason'] !== null) {
                    // L'indice « (fichiers : …) » ne fait pas une raison de plus : on le compte à part.
                    $reason = (string) preg_replace('/ \(fichiers : [^)]*\)$/u', '', $verdict['reason']);
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                    $readable += $reason !== $verdict['reason'] ? 1 : 0;
                }

                $rows[] = [
                    'id' => $sheet['id'],
                    'title' => $sheet['title'],
                    'category' => $sheet['category_slug'],
                    'sheet' => implode(', ', $sheetValues['resolution'] ?? []),
                    'files' => implode(', ', MigratedTitleCatchUp::fileResolutions($files[$sheet['id']] ?? [])),
                    'nfo' => $measured ?? '',
                    'values' => $sheetValues,
                    'description' => $sheet['description'],
                    'dimensions' => $sheet['nfo'] === '' ? '' : (string) MediaInfoReader::dimensions($sheet['nfo']),
                ] + $verdict;
            }
        }

        arsort($reasons);

        return ['rows' => $rows, 'counts' => $counts, 'reasons' => $reasons, 'readable' => $readable] + $this->history($rows);
    }

    /**
     * Fiches dont le titre a déjà été corrigé depuis la publication, d'après le journal.
     *
     * @param list<array{id: int, title: string, category: string, sheet: string, files: string, nfo: string, status: string, proposed: string|null, reason: string|null}> $rows
     * @return array{changed: int, examples: list<array{id: int, before: string, after: string, action: string}>}
     */
    private function history(array $rows): array
    {
        $titles = [];

        foreach ($rows as $row) {
            $titles[$row['id']] = $row['title'];
        }

        $changed = 0;
        $examples = [];

        foreach (array_chunk(array_keys($titles), self::CHUNK) as $ids) {
            foreach ($this->log->changesFor($ids, self::TITLE_ACTIONS) as $id => $changes) {
                $changed++;

                if (count($examples) < 10) {
                    $examples[] = ['id' => $id, 'before' => $changes[0]['detail'], 'after' => $titles[$id], 'action' => $changes[0]['action']];
                }
            }
        }

        return ['changed' => $changed, 'examples' => $examples];
    }
}
