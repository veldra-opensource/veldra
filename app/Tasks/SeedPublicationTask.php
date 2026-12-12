<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

final class SeedPublicationTask implements Task
{
    public function __construct(private readonly TorrentValidationService $validation)
    {
    }

    public function name(): string
    {
        return 'seed-publication';
    }

    public function interval(): int
    {
        return 1;
    }

    public function run(): string
    {
        return sprintf('%d publication(s) mise(s) en ligne après confirmation du seed', $this->validation->publishConfirmedSeeds());
    }
}
