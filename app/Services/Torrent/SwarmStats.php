<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Services\TrackerClient;

/**
 * Compteurs d'essaim affichés : ceux du tracker, à jour, plutôt que ceux
 * recopiés en base.
 *
 * Les colonnes `seeders` et `leechers` ne sont réécrites que par la passe de
 * synchronisation : entre deux passes, elles sont en retard, et un torrent
 * tout juste mis en seed s'affiche à zéro. Chaque liste qui montre ces
 * nombres doit donc passer par ici, sans quoi la même release se lit
 * différemment selon la page — ce qui s'est vu sur la recherche globale.
 *
 * Les relevés publics (PublicScrapeTask) s'ajoutent aux nombres du tracker :
 * pour un torrent public, les deux populations coexistent. Quand le tracker
 * ne répond pas ou ne connaît pas encore le torrent, les valeurs stockées
 * font foi : jamais d'écrasement par des zéros.
 */
final class SwarmStats
{
    public function __construct(
        private readonly TrackerClient $tracker,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function hydrate(array &$items): void
    {
        if ($items === []) {
            return;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $items);
        $stats = $this->tracker->torrentStats($ids);

        foreach ($items as $index => $item) {
            $this->apply($items[$index], $stats[(int) $item['id']] ?? null);
        }
    }

    /**
     * @param array<string, mixed> $torrent
     * @param array{seeders: int, leechers: int, completed: int}|null $stats
     */
    public function apply(array &$torrent, ?array $stats): void
    {
        $publicSeeders = (int) ($torrent['public_seeders'] ?? 0);
        $publicLeechers = (int) ($torrent['public_leechers'] ?? 0);
        $publicCompleted = (int) ($torrent['public_completed'] ?? 0);

        if ($stats === null) {
            $torrent['seeders'] = (int) $torrent['seeders'] + $publicSeeders;
            $torrent['leechers'] = (int) $torrent['leechers'] + $publicLeechers;
            $torrent['times_completed'] = (int) $torrent['times_completed'] + $publicCompleted;

            return;
        }

        $torrent['seeders'] = $stats['seeders'] + $publicSeeders;
        $torrent['leechers'] = $stats['leechers'] + $publicLeechers;
        $torrent['times_completed'] = $stats['completed'] + $publicCompleted;
    }
}
