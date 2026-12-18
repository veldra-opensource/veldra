<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Traduit les genres d'une fiche TMDB en valeurs du groupe « genre » du site.
 *
 * Partagé par la publication par l'API et par le rattrapage : les deux
 * doivent poser exactement les mêmes genres pour une même fiche.
 */
final class TmdbGenreMapper
{
    /**
     * @param array{multiple: bool, values: array<int, array{id: int, name: string}>} $groupe
     * @param array<int, string> $genres Libellés du classement du site.
     * @return array<int, int> Identifiants des valeurs retenues.
     */
    public function valueIds(array $groupe, array $genres): array
    {
        if ($genres === []) {
            return [];
        }

        $voulus = array_map(static fn (string $g): string => mb_strtolower($g), $genres);
        $retenus = array_values(array_map(
            static fn (array $v): int => (int) $v['id'],
            array_filter($groupe['values'], static fn (array $v): bool => in_array(mb_strtolower($v['name']), $voulus, true)),
        ));

        return $groupe['multiple'] ? $retenus : array_slice($retenus, 0, 1);
    }
}
