<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Attributs de fiche qui se lisent tels quels sur l'ancien site : codec vidéo
 * (rapport MediaInfo du NFO ou ligne « Encodage »), sous-titres, genres et
 * décennie (lignes étiquetées de la description).
 *
 * On ne retient que ce qui est écrit sans ambiguïté : un mot inconnu dans la
 * ligne « Sous-titres » fait taire toute la ligne, un genre inconnu est
 * simplement ignoré (TMDB complète ensuite). Rend des slugs de valeurs, comme
 * `ReleaseAttributeDetector`.
 */
final class LegacySheetAttributes
{
    /** Genres de l'ancien site => slug de valeur du site. */
    private const GENRES = [
        'action' => 'action',
        'animation' => 'animation',
        'aventure' => 'aventure',
        'biopic' => 'biopic',
        'biographie' => 'biopic',
        'comedie' => 'comedie',
        'documentaire' => 'documentaire',
        'drame' => 'drame',
        'horreur' => 'epouvante-horreur',
        'epouvante' => 'epouvante-horreur',
        'fantastique' => 'fantastique',
        'guerre' => 'guerre',
        'historique' => 'historique',
        'histoire' => 'historique',
        'musical' => 'musical',
        'policier' => 'policier',
        'crime' => 'policier',
        'romance' => 'romance',
        'science-fiction' => 'science-fiction',
        'science fiction' => 'science-fiction',
        'thriller' => 'thriller',
        'western' => 'western',
    ];

    /** Sous-titres de l'ancien site => slug de valeur du site. */
    private const SUBTITLES = [
        'aucun' => 'aucun',
        'aucuns' => 'aucun',
        'non' => 'aucun',
        'francais' => 'francais',
        'fr' => 'francais',
        'vff' => 'francais',
        'anglais' => 'anglais',
        'en' => 'anglais',
        'forces' => 'forces',
        'force' => 'forces',
    ];

    /**
     * @return array<string, list<string>> slug de groupe => slugs de valeurs
     */
    public static function attributesFor(string $categorySlug, string $description, string $nfo): array
    {
        $found = [];

        $video = MediaInfoReader::videoCodecSlug($nfo);

        if ($video === null) {
            $encoding = LegacyLabelledTags::value($description, 'encodage|codec vid[ée]o|video codec');
            $video = $encoding === null ? null : (new ReleaseAttributeDetector())->detect($encoding)['codec-video'][0] ?? null;
        }

        if ($video !== null) {
            $found['codec-video'] = [$video];
        }

        $subtitles = self::subtitles(LegacyLabelledTags::value($description, 'sous[\s\-]?titres?|subtitles?'));

        if ($subtitles !== []) {
            $found['sous-titres'] = $subtitles;
        }

        $genres = self::genres(LegacyLabelledTags::value($description, 'genres?'));

        if ($genres !== []) {
            $found['genre'] = $genres;
        }

        if ($categorySlug === 'films') {
            $decade = self::decade(LegacyLabelledTags::value($description, 'ann[ée]e|year|premiere|sortie'));

            if ($decade !== null) {
                $found['annee'] = [$decade];
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function subtitles(?string $line): array
    {
        if ($line === null) {
            return [];
        }

        $slugs = [];

        foreach (self::words($line) as $word) {
            $slug = self::SUBTITLES[$word] ?? null;

            if ($slug === null) {
                return [];
            }

            $slugs[$slug] = true;
        }

        // « Aucun » avec une autre valeur est contradictoire : on ne dit rien.
        return count($slugs) > 1 && isset($slugs['aucun']) ? [] : array_keys($slugs);
    }

    /** @return list<string> */
    private static function genres(?string $line): array
    {
        if ($line === null) {
            return [];
        }

        $slugs = [];

        foreach (preg_split('/\s*[,\/;&]\s*|\s+et\s+/u', self::fold($line)) ?: [] as $word) {
            $word = trim($word);

            if (isset(self::GENRES[$word])) {
                $slugs[self::GENRES[$word]] = true;
            }
        }

        return array_keys($slugs);
    }

    private static function decade(?string $line): ?string
    {
        if ($line === null || preg_match('/\b((?:19|20)\d{2})\b/', $line, $found) !== 1) {
            return null;
        }

        $year = (int) $found[1];

        return match (true) {
            $year >= 2020 => '2020s',
            $year >= 2010 => '2010s',
            $year >= 2000 => '2000s',
            $year >= 1990 => '1990s',
            $year >= 1980 => '1980s',
            $year >= 1970 => '1970s',
            $year >= 1960 => '1960s',
            default => 'avant-1960',
        };
    }

    /** @return list<string> */
    private static function words(string $line): array
    {
        return array_values(array_filter(
            preg_split('/[\s,\/;&+]+|\bet\b/u', self::fold($line)) ?: [],
            static fn (string $word): bool => $word !== '',
        ));
    }

    /** Minuscules sans accents, pour comparer sans se soucier de la graphie. */
    private static function fold(string $text): string
    {
        $text = mb_strtolower($text);

        return strtr($text, [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'œ' => 'oe',
        ]);
    }
}
