<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerReconciliationService;

/**
 * Demande au tracker s'il connaît bien les torrents du site, et réenregistre
 * ceux qu'il a perdus (voir TrackerReconciliationService).
 */
final class TrackerReconcileTask implements Task
{
    public function __construct(
        private readonly TrackerClient $tracker,
        private readonly TrackerReconciliationService $reconciliation,
    ) {
    }

    public function name(): string
    {
        return 'tracker-reconcile';
    }

    public function interval(): int
    {
        return 10;
    }

    public function run(): string
    {
        if (!$this->tracker->isConfigured()) {
            return 'Tracker non configuré, ignoré.';
        }

        $bilan = $this->reconciliation->run();

        if ($bilan['injoignable']) {
            return sprintf('Tracker injoignable après %d torrent(s) vérifié(s), reprise à la prochaine passe.', $bilan['verifies']);
        }

        return sprintf(
            '%d torrent(s) vérifié(s), %d inconnu(s) du tracker, %d réenregistré(s).',
            $bilan['verifies'],
            $bilan['absents'],
            $bilan['repris'],
        );
    }
}
