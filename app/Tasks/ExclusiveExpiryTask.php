<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\ExclusiveExpiryService;

/**
 * Retire le marquage « exclusif » des torrents dont le délai est écoulé.
 */
final class ExclusiveExpiryTask implements Task
{
    public function __construct(
        private readonly ExclusiveExpiryService $expiry,
    ) {
    }

    public function name(): string
    {
        return 'exclusive-expiry';
    }

    public function interval(): int
    {
        return 3600;
    }

    public function run(): string
    {
        return sprintf('%d exclusivité(s) terminée(s)', $this->expiry->run());
    }
}
