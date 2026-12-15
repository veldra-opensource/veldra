<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Reprend l'enregistrement des torrents que le tracker n'a pas confirmé.
 *
 * L'upload n'essaie qu'une fois, pour ne pas faire attendre le membre : si le
 * tracker était injoignable, redémarrait ou refusait la clé d'API à cet
 * instant, le torrent restait inconnu et chaque annonce de son client était
 * refusée, sans que rien ne le rattrape. Les torrents en attente de
 * validation sont repris comme les autres : leur auteur doit pouvoir annoncer
 * pour prouver son seed.
 */
final class TrackerRetryTask implements Task
{
    public function __construct(
        private readonly TrackerClient $tracker,
        private readonly TrackerSyncService $sync,
    ) {
    }

    public function name(): string
    {
        return 'tracker-retry';
    }

    public function interval(): int
    {
        return 5;
    }

    public function run(): string
    {
        if (!$this->tracker->isConfigured()) {
            return 'Tracker non configuré, ignoré.';
        }

        $bilan = $this->sync->retryUnsyncedTorrents();

        if ($bilan['repris'] === 0 && $bilan['echecs'] === 0) {
            return 'Aucun torrent en attente de synchronisation.';
        }

        return sprintf(
            '%d torrent(s) enregistré(s) au tracker, %d toujours refusé(s)',
            $bilan['repris'],
            $bilan['echecs'],
        );
    }
}
