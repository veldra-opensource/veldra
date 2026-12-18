<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\TmdbPosterBackfillService;

/**
 * Pose l'affiche TMDB des torrents qui n'ont que des captures.
 *
 * Par petits lots, pour rester loin du plafond d'appels de TMDB. Idempotente :
 * un torrent qui a son affiche n'est plus examiné.
 */
final class TmdbPosterTask implements Task
{
    public function __construct(
        private readonly TmdbPosterBackfillService $posters,
    ) {
    }

    public function name(): string
    {
        return 'tmdb-posters';
    }

    public function interval(): int
    {
        return 5;
    }

    public function run(): string
    {
        return sprintf('%d affiche(s) posée(s)', $this->posters->run(10));
    }
}
