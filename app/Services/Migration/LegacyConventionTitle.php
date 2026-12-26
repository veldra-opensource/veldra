<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Titre à la convention du site pour une fiche vidéo de l'ancien site.
 *
 *   « Shameless US Saison 1 »  →  Shameless.US.S01.VFF.1080p.WEB-DL
 *   « Le Parrain (1972) »      →  Le.Parrain.1972.VFF.1080p.BluRay
 *   fiche en SD                →  Nom.S03.VFF.DVDRip (pas de résolution, la source est obligatoire)
 *
 * Prudent : seules les formes « Nom Saison N » (séries, « Saison12 » collé admis),
 * « Nom Intégrale » (série entière, donne `Nom.INTEGRALE`)
 * et « Nom (année) » (films, suffixe « [BLURAY] » admis) sont reconnues (« & » devient « and », « , » un point), et seules les étiquettes que la fiche donne sans
 * ambiguïté sont ajoutées. La résolution est obligatoire (sans elle, le titre
 * n'est pas reconnu comme une vidéo) ; dans tous les autres cas, le titre de
 * l'ancien site est gardé tel quel, et `diagnose()` dit pourquoi.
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

    /** Découpages qui contredisent un titre « Intégrale » : une saison ou un épisode seul. */
    private const CONFLICTING_FULL_SPLITS = ['saison-complete', 'episode'];

    /** « Nom Intégrale », « Nom L'integrale » : la série entière, sans numéro. */
    private const FULL_SERIES = '/^(?<name>[^()]+?)\s+(?:l[\'’]\s*)?int[ée]grale$/iu';

    /** Étiquette de release déjà écrite dans le nom : le titre est déjà un nom de release. */
    private const RELEASE_TAG = '/(?<![A-Za-z0-9])(?:S\d{1,2}(?:E\d{1,3})?|(?:480|576|720|1080|2160)[pi]|4K|WEB(?:-?DL|-?Rip)?|BluRay|BDRip|HDTV|DVDRip|REMUX|x26[45]|H\.?26[45]|HEVC|MULTi|VFF|VFQ|VOSTFR|TRUEFRENCH)(?![A-Za-z0-9])/i';

    /**
     * @param array<string, array<int, string>> $grouped Valeurs proposées, par groupe d'attributs.
     * @param string|null $measured Résolution mesurée dans le rapport MediaInfo du NFO, si lisible :
     *                              quand elle contredit celle de la fiche, le titre n'est pas réécrit.
     */
    public static function build(string $title, string $categorySlug, array $grouped, ?string $measured = null): ?string
    {
        return self::diagnose($title, $categorySlug, $grouped, $measured)['title'];
    }

    /**
     * Comme `build()`, mais dit aussi pourquoi le titre est gardé tel quel.
     *
     * @param array<string, array<int, string>> $grouped
     * @param string $description Description de la fiche : sert à lire l'année d'un film dont le titre n'en porte pas,
     *                            et la source quand la fiche SD en coche plusieurs.
     * @return array{title: string|null, reason: string|null}
     */
    public static function diagnose(string $title, string $categorySlug, array $grouped, ?string $measured = null, string $description = ''): array
    {
        $isSeries = $categorySlug === 'series';

        if (!$isSeries && $categorySlug !== 'films') {
            return self::refused('catégorie non reprise (ni série ni film)');
        }

        $pattern = $isSeries
            ? '/^(?<name>[^()]+?)\s+Saison\s*(?<number>\d{1,2})$/iu'
            : '/^(?<name>[^()]+?)\s*\((?<number>(?:19|20)\d{2})\)(?:\s*\[(?<tag>BLURAY)\])?$/u';

        // « & » et « , » sont admis dans le nom (« Fast & Furious 6 »), sauf entre
        // deux nombres (« Saisons 1 & 2 », « Vol 1, 2 ») : plusieurs œuvres, un humain tranche.
        $full = false;

        if ($isSeries && preg_match(self::FULL_SERIES, trim($title), $found) === 1) {
            $full = true;
        } elseif (preg_match($pattern, trim($title), $found) !== 1) {
            $year = $isSeries ? null : self::descriptionYear($description);

            // Film dont le titre n'a pas d'année (« Kaamelott Premier volet ») : l'année
            // de la description, écrite à la reprise, la fournit. Sans elle, un humain tranche.
            if ($year === null || preg_match('/^[^()]+$/u', trim($title)) !== 1) {
                return self::refused('forme du titre non reconnue');
            }

            $found = ['name' => trim($title), 'number' => $year];
        }

        if (preg_match('/\d\s*[&,]\s*\d/u', $found['name']) === 1) {
            return self::refused('forme du titre non reconnue');
        }

        if ($full && array_intersect($grouped['decoupage'] ?? [], self::CONFLICTING_FULL_SPLITS) !== []) {
            return self::refused('découpage de la fiche contradictoire avec « Intégrale »');
        }

        if ($isSeries && !$full && array_intersect($grouped['decoupage'] ?? [], self::CONFLICTING_SPLITS) !== []) {
            return self::refused('découpage de la fiche contradictoire avec « Saison N »');
        }

        if (preg_match(self::RELEASE_TAG, $found['name']) === 1) {
            return self::refused('le nom contient déjà des étiquettes de release');
        }

        $resolutions = $grouped['resolution'] ?? [];

        if ($measured !== null && $resolutions !== [$measured]) {
            return self::refused(sprintf(
                'résolution du NFO (%s) différente de la fiche (%s)',
                $measured,
                $resolutions === [] ? 'vide' : implode(', ', $resolutions),
            ));
        }

        $sources = $grouped['source'] ?? [];

        // Le suffixe « [BLURAY] » de l'ancien site tient lieu de source : accepté si la fiche
        // n'en dit pas plus, ou dit la même chose. Toute autre source est une contradiction.
        if (($found['tag'] ?? '') !== '') {
            if ($sources !== [] && $sources !== ['bluray']) {
                return self::refused('source de la fiche (' . implode(', ', $sources) . ') différente du suffixe [BLURAY]');
            }

            $sources = ['bluray'];
        }

        $name = self::name($found['name']);
        $standard = $resolutions === ['sd'];

        // En SD la source est obligatoire : quand la fiche en coche plusieurs, celle que la
        // description annonce l'emporte, si elle est parmi les cochées.
        if ($standard && count($sources) > 1) {
            $announced = self::descriptionSource($description);
            $sources = $announced !== null && in_array($announced, $sources, true) ? [$announced] : $sources;
        }

        $source = self::only($sources, self::SOURCES);
        $resolution = self::only($resolutions, self::RESOLUTIONS);

        if ($name === '') {
            return self::refused('nom vide après nettoyage');
        }

        // Une vidéo SD ne porte pas de résolution dans son nom : c'est la source
        // (DVDRip, HDTV…) qui la décrit, donc elle devient obligatoire.
        if ($standard && $source === null) {
            return self::refused('fiche en SD sans source unique pour nommer la version');
        }

        if ($resolution === null && !$standard) {
            return self::refused(match (true) {
                $resolutions === [] => 'résolution de la fiche vide',
                count($resolutions) > 1 => 'plusieurs résolutions cochées dans la fiche (' . implode(', ', $resolutions) . ')',
                default => 'résolution « ' . $resolutions[0] . ' » de la fiche sans équivalent pour un titre',
            });
        }

        $number = match (true) {
            $full => 'INTEGRALE',
            $isSeries => sprintf('S%02d', (int) $found['number']),
            default => $found['number'],
        };
        $parts = [$name, $number];

        if (count($grouped['langue-audio'] ?? []) === 1) {
            $language = self::only($grouped['langue-audio'], self::LANGUAGES);

            if ($language === null) {
                return self::refused('langue audio de la fiche sans équivalent exact');
            }

            $parts[] = $language;
        }

        if ($resolution !== null) {
            $parts[] = $resolution;
        }

        if ($source !== null) {
            $parts[] = $source;
        }

        $built = implode('.', $parts);
        $built = LegacyCodecTags::append($built, $grouped['codec-video'] ?? [], $grouped['codec-audio'] ?? []) ?? $built;

        return mb_strlen($built) <= 255 ? ['title' => $built, 'reason' => null] : self::refused('titre proposé trop long');
    }

    /** Année écrite « Première : 2005 » dans la description, ou null. */
    private static function descriptionYear(string $description): ?string
    {
        return preg_match('/^\s*Premi[eè]re\s*:\s*((?:19|20)\d{2})\s*$/imu', $description, $found) === 1 ? $found[1] : null;
    }

    /** Slug de la source écrite « Source : WEBRip » dans la description, ou null si inconnue. */
    private static function descriptionSource(string $description): ?string
    {
        if (preg_match('/^\s*Source\s*:\s*(.+?)\s*$/imu', $description, $found) !== 1) {
            return null;
        }

        $key = strtolower((string) preg_replace('/[^A-Za-z]+/', '', $found[1]));

        return ['webdl' => 'web-dl', 'webrip' => 'webrip', 'bluray' => 'bluray', 'bdrip' => 'bdrip', 'hdtv' => 'hdtv', 'dvdrip' => 'dvdrip'][$key] ?? null;
    }

    /** @return array{title: null, reason: string} */
    private static function refused(string $reason): array
    {
        return ['title' => null, 'reason' => $reason];
    }

    /** Nom écrit avec des points, sans accent ni signe : « Fais pas ci » → « Fais.pas.ci ». */
    private static function name(string $name): string
    {
        // Les titres de l'ancien site portent parfois des entités HTML (« l&#039;Ordre »).
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = class_exists(\Normalizer::class)
            ? (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($name, \Normalizer::FORM_D))
            : $name;
        $plain = str_replace(["'", '’'], '', $plain);
        $plain = str_replace('&', ' and ', $plain);

        // Un nom tout en minuscules (« kaamelott ») prend une majuscule par mot ;
        // un nom qui en porte déjà (« Shameless US ») est gardé tel quel.
        if ($plain === mb_strtolower($plain)) {
            $plain = mb_convert_case($plain, MB_CASE_TITLE, 'UTF-8');
        }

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
