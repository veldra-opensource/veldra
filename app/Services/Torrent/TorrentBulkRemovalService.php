<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\PermissionService;

/**
 * Retrait de plusieurs fiches à la fois, pour la modération (`bin/torrents-retire`).
 *
 * Chaque fiche passe par `TorrentRemovalService::remove()`, comme le bouton
 * « Retirer » : même statut, même journal, mêmes Hit & Run annulés. Ce service
 * ne fait que préparer la liste (simulation) et boucler.
 */
final class TorrentBulkRemovalService
{
    public const WOULD = 'would';
    public const REMOVED = 'removed';
    public const NOT_FOUND = 'not_found';
    public const ALREADY = 'already';
    public const FORBIDDEN = 'forbidden';

    public function __construct(
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentRemovalService $removal,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * Ce qui serait retiré, sans rien écrire.
     *
     * @param list<int> $ids
     * @return list<array{id: int, title: string, seeders: int, outcome: string}>
     */
    public function plan(array $ids, int $staffId): array
    {
        $allowed = $this->permissions->has($staffId, 'torrent.delete');
        $rows = [];

        foreach (array_values(array_unique($ids)) as $id) {
            $torrent = $this->publications->find($id);
            $outcome = match (true) {
                !$allowed => self::FORBIDDEN,
                $torrent === null => self::NOT_FOUND,
                (string) $torrent['status'] === 'removed' => self::ALREADY,
                default => self::WOULD,
            };

            $rows[] = [
                'id' => $id,
                'title' => (string) ($torrent['title'] ?? ''),
                'seeders' => (int) ($torrent['seeders'] ?? 0),
                'outcome' => $outcome,
            ];
        }

        return $rows;
    }

    /**
     * Retire les fiches qui le peuvent ; les autres sont rendues telles quelles.
     *
     * @param list<int> $ids
     * @return list<array{id: int, title: string, seeders: int, outcome: string}>
     */
    public function apply(array $ids, int $staffId): array
    {
        $rows = $this->plan($ids, $staffId);

        foreach ($rows as &$row) {
            if ($row['outcome'] !== self::WOULD) {
                continue;
            }

            try {
                $this->removal->remove($row['id'], $staffId);
                $row['outcome'] = self::REMOVED;
            } catch (NotFoundException) {
                $row['outcome'] = self::NOT_FOUND;
            } catch (ForbiddenException) {
                $row['outcome'] = self::FORBIDDEN;
            }
        }

        return $rows;
    }
}
