<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Titre à la convention du site pour une saison de série de l'ancien site.
 *
 *   « Shameless US Saison 1 »  →  Shameless.US.S01.VFF.1080p.WEB-DL
 *
 * Prudent : seule la forme « Nom Saison N » est reconnue, et seules les
 * étiquettes que la fiche donne sans ambiguïté sont ajoutées. La résolution
 * est obligatoire (sans elle, le titre n'est pas reconnu comme une vidéo) ;
 * dans tous les autres cas, le titre de l'ancien site est gardé tel quel.
 * C'est une proposition : le membre la relit et peut la corriger.
 */
final class LegacyConventionTitle
{
    private const LANGUAGES = [
        'vff-france' => 'VFF',
        'vfq-quebec' => 'VFQ',
        'vo' => 'VO',
        'vostfr' => 'VOSTFR',
        'multi' => 'MULTi',
    ];

    private const RESOLUTIONS = [
        '4k-2160p' => '2160p',
        '1080p' => '1080p',
        '1080i' => '1080i',
        '720p' => '720p',
        '576p' => '576p',
        '480p' => '480p',
    ];

    private const SOURCES = [
        'web-dl' => 'WEB-DL',
        'webrip' => 'WEBRip',
        'bluray' => 'BluRay',
        'bdrip' => 'BDRip',
        'hdtv' => 'HDTV',
        'dvdrip' => 'DVDRip',
    ];

    /** Découpages qui contredisent un titre « Saison N » : on ne touche à rien. */
    private const CONFLICTING_SPLITS = ['plusieurs-saisons', 'serie-complete', 'episode'];

    /** Étiquette de release déjà écrite dans le nom : le titre est déjà un nom de release. */
    private const RELEASE_TAG = '/(?<![A-Za-z0-9])(?:S\d{1,2}(?:E\d{1,3})?|(?:480|576|720|1080|2160)[pi]|4K|WEB(?:-?DL|-?Rip)?|BluRay|BDRip|HDTV|DVDRip|REMUX|x26[45]|H\.?26[45]|HEVC|MULTi|VFF|VFQ|VOSTFR|TRUEFRENCH)(?![A-Za-z0-9])/i';

    /**
     * @param array<string, array<int, string>> $grouped Valeurs proposées, par groupe d'attributs.
     * @param string|null $measured Résolution mesurée dans le rapport MediaInfo du NFO, si lisible :
     *                              quand elle contredit celle de la fiche, le titre n'est pas réécrit.
     */
    public static function build(string $title, string $categorySlug, array $grouped, ?string $measured = null): ?string
    {
        if ($categorySlug !== 'series') {
            return null;
        }

        if (preg_match('/^(?<name>[^()&,]+?)\s+Saison\s+(?<number>\d{1,2})$/iu', trim($title), $found) !== 1) {
            return null;
        }

        if (array_intersect($grouped['decoupage'] ?? [], self::CONFLICTING_SPLITS) !== []) {
            return null;
        }

        if (preg_match(self::RELEASE_TAG, $found['name']) === 1) {
            return null;
        }

        if ($measured !== null && ($grouped['resolution'] ?? []) !== [$measured]) {
            return null;
        }

        $name = self::name($found['name']);
        $resolution = self::only($grouped['resolution'] ?? [], self::RESOLUTIONS);

        if ($name === '' || $resolution === null) {
            return null;
        }

        $parts = [$name, sprintf('S%02d', (int) $found['number'])];

        if (count($grouped['langue-audio'] ?? []) === 1) {
            $language = self::only($grouped['langue-audio'], self::LANGUAGES);

            if ($language === null) {
                return null;
            }

            $parts[] = $language;
        }

        $parts[] = $resolution;
        $source = self::only($grouped['source'] ?? [], self::SOURCES);

        if ($source !== null) {
            $parts[] = $source;
        }

        $built = implode('.', $parts);

        return mb_strlen($built) <= 255 ? $built : null;
    }

    /** Nom écrit avec des points, sans accent ni signe : « Fais pas ci » → « Fais.pas.ci ». */
    private static function name(string $name): string
    {
        $plain = class_exists(\Normalizer::class)
            ? (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($name, \Normalizer::FORM_D))
            : $name;
        $plain = str_replace(["'", '’'], '', $plain);

        return trim((string) preg_replace('/[^A-Za-z0-9]+/', '.', $plain), '.');
    }

    /**
     * @param array<int, string> $values
     * @param array<string, string> $map
     */
    private static function only(array $values, array $map): ?string
    {
        return count($values) === 1 ? ($map[$values[0]] ?? null) : null;
    }
}
