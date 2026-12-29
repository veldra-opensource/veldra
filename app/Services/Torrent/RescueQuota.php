<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Plafond du freeleech automatique de sauvetage.
 *
 * Sur un tracker jeune, presque tous les torrents ont un ou deux seedeurs : sans
 * plafond, la règle « peu de seedeurs » rendrait tout le catalogue gratuit et le
 * freeleech ne distinguerait plus rien. Seuls les torrents les plus en danger
 * (le moins de seedeurs d'abord) gardent la prime ; les autres attendent leur tour.
 */
final class RescueQuota
{
    /**
     * Nombre maximal de torrents en freeleech automatique, ou null sans limite.
     */
    public static function limit(int $catalogueSize, int $percent): ?int
    {
        if ($percent <= 0) {
            return null;
        }

        return max(1, intdiv($catalogueSize * min(100, $percent), 100));
    }

    /**
     * Les torrents retenus parmi ceux en danger : les moins seedés d'abord,
     * puis les plus anciens (identifiant croissant) pour rester stable d'une passe à l'autre.
     *
     * @param array<int, int> $enDanger Seedeurs de chaque torrent en danger, par identifiant.
     * @return array<int, true> Identifiants retenus.
     */
    public static function select(array $enDanger, ?int $limit): array
    {
        $ids = array_keys($enDanger);
        usort($ids, static fn (int $a, int $b): int => [$enDanger[$a], $a] <=> [$enDanger[$b], $b]);

        $retenus = [];
        foreach (array_slice($ids, 0, $limit) as $id) {
            $retenus[$id] = true;
        }

        return $retenus;
    }
}
