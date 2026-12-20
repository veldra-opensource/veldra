<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\HitAndRunRepository;

/**
 * Historique Hit & Run d'un membre, pour le staff, sur son profil.
 *
 * Évite d'aller chercher le détail dans l'administration : le modérateur voit
 * sur le profil les obligations du membre, leur issue et la sanction posée.
 * Aucun appel au tracker : la page reste légère, le seed réalisé se lit sur la
 * page de modération Hit & Run, filtrée sur le membre.
 */
final class HitAndRunHistory
{
    /** Lignes affichées sur le profil ; le reste se lit sur la page dédiée. */
    private const LIMIT = 15;

    public function __construct(
        private readonly HitAndRunRepository $hitAndRuns,
        private readonly HitAndRunService $service,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, stats: array<string, int>, total: int}
     */
    public function forProfile(int $userId): array
    {
        $items = $this->hitAndRuns->historyForUser($userId, self::LIMIT);

        foreach ($items as &$item) {
            $item['sanction_label'] = $this->service->sanctionLabel((int) ($item['sanction_level'] ?? 0));
        }
        unset($item);

        $stats = $this->hitAndRuns->statsForUser($userId);

        return [
            'items' => $items,
            'stats' => $stats,
            'total' => array_sum($stats),
        ];
    }
}
