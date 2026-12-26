<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\RefusedTorrentRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Remise en attente d'une publication refusée.
 *
 * Corrige un refus fait à tort (ou devenu sans objet, comme un seed qui
 * n'était pas encore lancé). La publication repasse dans la file de
 * validation et doit y prouver son seed comme n'importe quelle autre ; rien
 * n'est mis en ligne ici.
 */
final class TorrentReopenService
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly RefusedTorrentRepository $refused,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, page: int, pages: int, total: int}
     */
    public function page(int $page): array
    {
        $total = $this->refused->total();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        return [
            'items' => $this->refused->page(self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ];
    }

    /**
     * @throws NotFoundException si la publication n'est pas (ou plus) un refus
     */
    public function reopen(int $torrentId, int $staffId): void
    {
        if (!$this->refused->isRefused($torrentId) || !$this->refused->reopen($torrentId)) {
            throw new NotFoundException();
        }

        $this->log->record($staffId, 'torrent.reopened', 'torrent', $torrentId, 'Remise en attente après refus');
    }
}
