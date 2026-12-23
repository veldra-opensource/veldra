<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedTitleCatchUp;
use AtlasTorrent\Services\Migration\MigratedTitlePreviewService;

/**
 * « Titres non convertis » : fiches reprises d'un membre dont le titre n'est
 * pas encore à la convention, avec la raison et, quand elle existe, la proposition.
 *
 * Lecture seule. Un seul membre est analysé à la fois : l'analyse lit toutes
 * ses fiches, ce qui serait trop lourd pour tous les membres à chaque affichage.
 * Le renommage passe par `PublishedSheetAuditService::rename()`, journalisé.
 */
final class UnconvertedTitleService
{
    public function __construct(
        private readonly MigratedTorrentRepository $migrated,
        private readonly MigratedTitlePreviewService $preview,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Membres ayant des fiches reprises en ligne, par pseudo.
     *
     * @return list<array{id: int, username: string}>
     */
    public function members(): array
    {
        $members = [];

        foreach ($this->migrated->memberIdsWithMigratedTorrents() as $id) {
            $user = $this->users->findById($id);

            if ($user !== null) {
                $members[] = ['id' => $id, 'username' => $user->username];
            }
        }

        usort($members, static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username']));

        return $members;
    }

    /**
     * @return array{
     *     items: list<array{id: int, title: string, status: string, proposed: string|null, reason: string|null}>,
     *     total: int, page: int, pages: int, toFix: int, toCheck: int
     * }
     */
    public function forMember(int $memberId, int $page, int $perPage): array
    {
        $rows = array_values(array_filter(
            $this->preview->preview($memberId)['rows'],
            static fn (array $row): bool => $row['status'] !== MigratedTitleCatchUp::CONFORME,
        ));

        // « À corriger » d'abord (un clic suffit), puis « à vérifier » groupés par raison.
        usort($rows, static fn (array $a, array $b): int => [$a['status'] === MigratedTitleCatchUp::A_CORRIGER ? 0 : 1, (string) $a['reason'], $a['id']]
            <=> [$b['status'] === MigratedTitleCatchUp::A_CORRIGER ? 0 : 1, (string) $b['reason'], $b['id']]);

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $toFix = count(array_filter($rows, static fn (array $row): bool => $row['status'] === MigratedTitleCatchUp::A_CORRIGER));

        return [
            'items' => array_map(
                static fn (array $row): array => ['id' => $row['id'], 'title' => $row['title'], 'status' => $row['status'], 'proposed' => $row['proposed'], 'reason' => $row['reason']],
                array_slice($rows, ($page - 1) * $perPage, $perPage),
            ),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'toFix' => $toFix,
            'toCheck' => $total - $toFix,
        ];
    }
}
