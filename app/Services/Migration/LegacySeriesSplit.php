<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Découpage d'une série de l'ancien site : un épisode, une saison complète,
 * plusieurs saisons ou la série entière.
 *
 * Certaines réponses sont démontrées (le titre le dit, ou les fichiers couvrent
 * plusieurs saisons). « Saison complète » d'après les seuls fichiers ne l'est
 * pas : un pack de huit épisodes sur dix a le même profil. Elle est donc
 * marquée `proposed`, pour que le formulaire demande de la vérifier.
 */
final class LegacySeriesSplit
{
    /** Épisodes contigus minimum pour proposer une saison complète d'après les fichiers. */
    private const MIN_PROPOSED_EPISODES = 6;

    /**
     * @param array<int, string> $videoNames Noms des fichiers vidéo, sans sample ni trailer.
     * @return array{slug: string, proposed: bool}|null
     */
    public static function detect(string $title, string $episode, array $videoNames): ?array
    {
        if (preg_match('/\b(?:série complète|complete series)\b/ui', $title) === 1) {
            return ['slug' => 'serie-complete', 'proposed' => false];
        }

        if (preg_match('/\b(?:saison complète|complete season)\b/ui', $title) === 1) {
            return ['slug' => 'saison-complete', 'proposed' => false];
        }

        // Le champ « épisode » de l'ancien site ne vaut que pour un torrent d'un
        // seul fichier : un pack de plusieurs vidéos le remplit aussi, et ce sont
        // alors les fichiers qui disent ce qu'il contient.
        if ((ctype_digit($episode) && (int) $episode > 0 && count($videoNames) < 2)
            || (count($videoNames) === 1
                && preg_match('/\bS\d{1,2}E\d{1,3}\b(?![-_. ]?E\d)/i', $videoNames[0]) === 1)) {
            return ['slug' => 'episode', 'proposed' => false];
        }

        $seasons = self::episodesBySeason($videoNames);
        $titleSeason = preg_match('/\bsaisons?\s*0*(\d{1,2})\b/ui', $title, $found) === 1 ? (int) $found[1] : null;

        // « L'intégrale » sans numéro de saison : la série entière.
        if ($titleSeason === null && preg_match('/\bint[ée]grale\b/ui', $title) === 1) {
            return ['slug' => 'serie-complete', 'proposed' => false];
        }

        if (count($seasons) >= 2 || self::titleListsSeveralSeasons($title)) {
            return ['slug' => 'plusieurs-saisons', 'proposed' => false];
        }

        if ($titleSeason !== null && count($seasons) === 1 && isset($seasons[$titleSeason])) {
            $episodes = array_keys($seasons[$titleSeason]);
            sort($episodes);

            if (count($episodes) >= self::MIN_PROPOSED_EPISODES && $episodes === range(1, max($episodes))) {
                return ['slug' => 'saison-complete', 'proposed' => true];
            }
        }

        return null;
    }

    /** « Saison 1, 2, 3 et 4 », « Saisons 1 à 3 », « Saison 1 & 2 » : au moins deux saisons nommées. */
    private static function titleListsSeveralSeasons(string $title): bool
    {
        return preg_match('/\bsaisons?\s*0*\d{1,2}(?:\s*(?:,|et|&|à|-)\s*0*\d{1,2})+(?!\d)/ui', $title) === 1;
    }

    /**
     * Épisodes lus dans les noms de fichiers, par saison (« S01E03 », « S01E01E02 »).
     *
     * @param array<int, string> $videoNames
     * @return array<int, array<int, true>>
     */
    private static function episodesBySeason(array $videoNames): array
    {
        $seasons = [];

        foreach ($videoNames as $name) {
            if (preg_match('/S(\d{1,2})((?:[ ._-]?E\d{1,3})+)/i', $name, $found) !== 1) {
                continue;
            }

            preg_match_all('/E(\d{1,3})/i', $found[2], $episodes);

            foreach ($episodes[1] as $episode) {
                $seasons[(int) $found[1]][(int) $episode] = true;
            }
        }

        return $seasons;
    }
}
