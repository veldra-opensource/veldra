<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

/**
 * Où en est le seed des obligations Hit & Run en cours, vu du staff.
 *
 * « En cours » ne dit pas si le membre seede vraiment : la page de modération
 * distingue donc un membre en seed (avec le temps qu'il lui reste) d'un membre
 * qui n'a pas de seed actif (« en attente de seed »). Tout vient du tracker,
 * lu en direct par l'API interne ; un tracker muet laisse l'état inconnu, il
 * ne fait jamais passer un membre pour absent.
 */
final class HitAndRunSeedProgress
{
    public const EN_SEED = 'seeding';
    public const EN_ATTENTE = 'waiting';
    public const INCONNU = 'unknown';

    public function __construct(
        private readonly TrackerClient $tracker,
    ) {
    }

    /**
     * Ajoute `seed_state` et `seedtime_remaining_seconds` (null si inconnu)
     * aux lignes en cours, et `seedtime_done_seconds` (seed réellement
     * réalisé, null si inconnu) aux infractions ; les autres lignes ne sont
     * pas touchées.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function enrich(array $items): array
    {
        $pairs = [];

        foreach ($items as $index => $item) {
            if (in_array($item['status'] ?? '', ['pending', 'expired'], true)) {
                $pairs[(string) $index] = [
                    'torrent_id' => (int) $item['torrent_id'],
                    'user_id' => (int) $item['user_id'],
                ];
            }
        }

        if ($pairs === []) {
            return $items;
        }

        $snapshot = $this->tracker->seedSnapshot($pairs);

        foreach (array_keys($pairs) as $key) {
            $index = (int) $key;
            $etat = $snapshot[$key] ?? ['seed' => TrackerClient::SEED_INCONNU, 'seedtime_seconds' => null];
            $requis = (int) $items[$index]['seedtime_required_seconds'];

            // Une infraction se juge sur ce que le membre a réellement seedé :
            // le seed cumulé relevé par le tracker, sans état « en direct ».
            if (($items[$index]['status'] ?? '') === 'expired') {
                $items[$index]['seedtime_done_seconds'] = $etat['seedtime_seconds'];

                continue;
            }

            $items[$index]['seed_state'] = match ($etat['seed']) {
                TrackerClient::SEED_ACTIF => self::EN_SEED,
                TrackerClient::SEED_ABSENT => self::EN_ATTENTE,
                default => self::INCONNU,
            };

            // Sans relevé de seed, un membre qui ne seede pas n'a encore rien
            // fait : il lui reste tout. Un tracker muet, lui, ne sait rien.
            $seedtime = $etat['seedtime_seconds']
                ?? ($items[$index]['seed_state'] === self::INCONNU ? null : 0);

            $items[$index]['seedtime_remaining_seconds'] = $seedtime === null
                ? null
                : max(0, $requis - $seedtime);
        }

        return $items;
    }
}
