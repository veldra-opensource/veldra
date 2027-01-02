<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\MusicCoverBackfillService;

/**
 * Pose la pochette des torrents de musique qui n'ont aucune image.
 *
 * Par petits lots, pour rester loin de la limite d'appels d'iTunes.
 * Idempotente : un torrent qui a une image n'est plus examiné.
 */
final class MusicCoverTask implements Task
{
    public function __construct(
        private readonly MusicCoverBackfillService $covers,
    ) {
    }

    public function name(): string
    {
        return 'music-covers';
    }

    public function interval(): int
    {
        return 5;
    }

    public function run(): string
    {
        return sprintf('%d pochette(s) posée(s)', $this->covers->run(5));
    }
}
