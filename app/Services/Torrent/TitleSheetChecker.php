<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Compare ce que dit le titre d'une publication vidéo à la fiche cochée par
 * l'auteur (résolution, source et codec audio) et signale les contradictions franches.
 *
 * Avertissement pour la modération, rien n'est refusé ni corrigé. Dans le doute
 * (titre ambigu, valeur de fiche vague) on ne dit rien : mieux vaut manquer une
 * divergence que de crier au loup.
 */
final class TitleSheetChecker
{
    /** Résolution du titre → valeur de la fiche. */
    private const RESOLUTIONS = [
        '4320p' => '4320p', '2160p' => '4K / 2160p', '4k' => '4K / 2160p', '1440p' => '1440p',
        '1080p' => '1080p', '1080i' => '1080i', '720p' => '720p', '576p' => '576p', '480p' => '480p',
    ];

    /** Valeurs de fiche trop vagues pour être contredites par le titre. */
    private const VAGUE_RESOLUTIONS = ['SD', 'Variable'];

    /** Nom de la source dans la fiche → famille. « bluray_any » reste ouverte (UHD BluRay : encodage ou remux). */
    private const SHEET_FAMILIES = [
        'BluRay Remux' => 'remux', 'UHD BluRay' => 'bluray_any', 'BluRay' => 'bluray', 'BDRip' => 'bdrip',
        'WEB-DL' => 'webdl', 'WEBRip' => 'webrip', 'WEB (non précisé)' => 'web', 'HDTV' => 'hdtv', 'DVDRip' => 'dvdrip',
    ];

    /** Familles que le titre peut aussi désigner sans contradiction. */
    private const COMPATIBLE = [
        'remux' => ['remux', 'bluray_any'],
        'bluray' => ['bluray', 'bdrip', 'bluray_any'],
        'bdrip' => ['bdrip', 'bluray', 'bluray_any'],
        'webdl' => ['webdl', 'web'],
        'webrip' => ['webrip', 'web'],
        'web' => ['web', 'webdl', 'webrip'],
        'hdtv' => ['hdtv'],
        'dvdrip' => ['dvdrip'],
    ];

    /** Jeton du titre → famille. HDLight est un réencodage de Blu-ray, jamais un remux. */
    private const TITLE_TOKENS = [
        'remux' => 'remux', 'hdlight' => 'bluray', 'bluray' => 'bluray', 'blu-ray' => 'bluray', 'bdrip' => 'bdrip',
        'web-dl' => 'webdl', 'webdl' => 'webdl', 'webrip' => 'webrip', 'web' => 'web', 'hdtv' => 'hdtv', 'dvdrip' => 'dvdrip',
    ];

    /** Famille du titre → nom de la valeur « Source » dans la fiche. */
    private const FAMILY_SHEET_NAME = [
        'remux' => 'BluRay Remux', 'bluray' => 'BluRay', 'bdrip' => 'BDRip', 'webdl' => 'WEB-DL',
        'webrip' => 'WEBRip', 'web' => 'WEB (non précisé)', 'hdtv' => 'HDTV', 'dvdrip' => 'DVDRip',
    ];

    /**
     * Mot du titre → valeurs de « Codec audio » qui l'acceptent.
     * « Opus » et « MP3 » n'y sont pas : « Magnum Opus » est un titre de film.
     */
    private const AUDIO_TOKENS = [
        'aac' => ['AAC'], 'he-aac' => ['AAC'], 'ac3' => ['AC3 / DD'], 'ac-3' => ['AC3 / DD'],
        'eac3' => ['E-AC3 / DD+'], 'e-ac3' => ['E-AC3 / DD+'], 'e-ac-3' => ['E-AC3 / DD+'], 'ddp' => ['E-AC3 / DD+'], 'dd+' => ['E-AC3 / DD+'],
        'truehd' => ['Dolby TrueHD Atmos'], 'flac' => ['FLAC'],
        'dts-x' => ['DTS-X'], 'dtsx' => ['DTS-X'],
        'dts-hd' => ['DTS-HD MA'], 'dts-hd.ma' => ['DTS-HD MA'], 'dts-hdma' => ['DTS-HD MA'], 'dtshd' => ['DTS-HD MA'],
        'dts' => ['DTS', 'DTS-HD MA', 'DTS-X'],
    ];

    private const LABELS = [
        'remux' => 'Remux', 'bluray' => 'BluRay / HDLight', 'bdrip' => 'BDRip', 'webdl' => 'WEB-DL',
        'webrip' => 'WEBRip', 'web' => 'WEB', 'hdtv' => 'HDTV', 'dvdrip' => 'DVDRip',
    ];

    /**
     * @param list<array{group: string, values: list<string>}> $sheet Fiche telle que la lit TorrentReleaseTagsRepository::sheetsFor().
     * @return list<string> Phrases courtes, vide si rien ne se contredit.
     */
    public static function mismatches(string $title, array $sheet): array
    {
        if ($sheet === [] || !self::looksVideo($title)) {
            return [];
        }

        $found = [];
        $resolution = self::resolutionMismatch($title, self::values($sheet, 'Résolution'));
        if ($resolution !== null) {
            $found[] = $resolution;
        }
        $source = self::sourceMismatch($title, self::values($sheet, 'Source'));
        if ($source !== null) {
            $found[] = $source;
        }
        $audio = self::audioMismatch($title, self::values($sheet, 'Codec audio'));
        if ($audio !== null) {
            $found[] = $audio;
        }

        return $found;
    }

    /**
     * Valeur de « Source » que le titre désigne, quand la fiche le contredit.
     *
     * Sert au geste « Aligner la fiche sur le titre » du modérateur : null
     * quand la fiche et le titre s'accordent, ou quand le titre ne tranche pas.
     *
     * @param list<array{group: string, values: list<string>}> $sheet
     */
    public static function sourceFix(string $title, array $sheet): ?string
    {
        if ($sheet === [] || !self::looksVideo($title)) {
            return null;
        }
        if (self::sourceMismatch($title, self::values($sheet, 'Source')) === null) {
            return null;
        }
        $family = self::titleSourceFamily($title);

        return $family === null ? null : self::FAMILY_SHEET_NAME[$family['family']];
    }

    private static function looksVideo(string $title): bool
    {
        return preg_match('/(?<![A-Za-z0-9])(?:480|576|720|1080|2160|4320)[pi](?![A-Za-z0-9])|(?<![A-Za-z0-9])4K(?![A-Za-z0-9])/i', $title) === 1;
    }

    /**
     * @param list<array{group: string, values: list<string>}> $sheet
     * @return list<string>
     */
    private static function values(array $sheet, string $group): array
    {
        foreach ($sheet as $row) {
            if ($row['group'] === $group) {
                return $row['values'];
            }
        }

        return [];
    }

    /** @param list<string> $values */
    private static function resolutionMismatch(string $title, array $values): ?string
    {
        if ($values === [] || array_intersect($values, self::VAGUE_RESOLUTIONS) !== []) {
            return null;
        }
        preg_match_all('/(?<![A-Za-z0-9])(4320p|2160p|1440p|1080[pi]|720p|576p|480p|4K)(?![A-Za-z0-9])/i', $title, $m);
        $expected = array_values(array_unique(array_map(static fn (string $t): string => self::RESOLUTIONS[strtolower($t)], $m[1])));
        if (count($expected) !== 1 || in_array($expected[0], $values, true)) {
            return null;
        }

        return 'Résolution : le titre dit ' . $m[1][0] . ', la fiche dit ' . implode(', ', $values) . '.';
    }

    /**
     * Codec audio du titre en contradiction nette avec la fiche.
     *
     * Une release MULTi a souvent plusieurs pistes (TrueHD d'origine, AC3 en
     * français) et le titre comme la fiche n'en nomment que certaines : on ne
     * signale donc que le cas sans équivoque, un seul codec dans le titre et un
     * seul coché dans la fiche, qui ne s'accordent pas. Fiche vide : rien.
     *
     * @param list<string> $values
     */
    private static function audioMismatch(string $title, array $values): ?string
    {
        if (count($values) !== 1) {
            return null;
        }
        preg_match_all('/(?<![A-Za-z0-9])(he-aac|aac|ac-?3|e-?ac-?3|ddp|dd\+|truehd|flac|dts-x|dtsx|dts-hd(?:\.?ma)?|dtshd|dts)(?![A-Za-z])/i', $title, $m);
        $missing = [];
        $familles = [];
        foreach ($m[1] as $word) {
            $accepted = self::AUDIO_TOKENS[strtolower($word)] ?? null;
            if ($accepted === null) {
                continue;
            }
            $familles[implode('|', $accepted)] = true;
            if (array_intersect($accepted, $values) === []) {
                $missing[strtoupper($word)] = true;
            }
        }
        // Plusieurs codecs dans le titre : plusieurs pistes, la fiche peut n'en porter qu'une.
        if ($missing === [] || count($familles) !== 1) {
            return null;
        }

        return 'Codec audio : le titre dit ' . implode(', ', array_keys($missing)) . ', la fiche dit ' . implode(', ', $values) . '.';
    }

    /** @param list<string> $values */
    private static function sourceMismatch(string $title, array $values): ?string
    {
        if ($values === []) {
            return null;
        }
        $families = [];
        foreach ($values as $name) {
            if (!isset(self::SHEET_FAMILIES[$name])) {
                return null;
            }
            $families[] = self::SHEET_FAMILIES[$name];
        }

        $inTitle = self::titleSourceFamily($title);
        if ($inTitle === null) {
            return null;
        }

        foreach ($families as $candidate) {
            if (in_array($candidate, self::COMPATIBLE[$inTitle['family']], true)) {
                return null;
            }
        }

        return 'Source : le titre dit ' . $inTitle['word'] . ' (' . self::LABELS[$inTitle['family']] . '), la fiche dit ' . implode(', ', $values) . '.';
    }

    /**
     * Source que le titre désigne sans ambiguïté, null s'il n'en dit aucune ou se contredit.
     *
     * @return array{family: string, word: string}|null
     */
    private static function titleSourceFamily(string $title): ?array
    {
        // Le groupe suit la source après un tiret (« BluRay-GRP ») : on cherche les jetons dans le titre, sans le découper.
        $inTitle = [];
        preg_match_all('/(?<![A-Za-z0-9])(remux|hdlight|blu-ray|bluray|bdrip|web-dl|webdl|webrip|web|hdtv|dvdrip)(?![A-Za-z0-9])/i', $title, $found);
        foreach ($found[1] as $word) {
            // Le mot le plus parlant pour le message : HDLight plutôt que BluRay.
            $family = self::TITLE_TOKENS[strtolower($word)];
            if (!isset($inTitle[$family]) || strtolower($word) === 'hdlight') {
                $inTitle[$family] = $word;
            }
        }
        // « WEB » seul accompagne souvent WEB-DL ou WEBRip : il ne compte que s'il est le seul indice.
        if (count($inTitle) > 1) {
            unset($inTitle['web']);
        }
        // Remux et HDLight dans un même titre : le titre se contredit lui-même, on ne tranche pas.
        if (count($inTitle) !== 1) {
            return null;
        }

        $family = (string) array_key_first($inTitle);

        return ['family' => $family, 'word' => $inTitle[$family]];
    }
}
