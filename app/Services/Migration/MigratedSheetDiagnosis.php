<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Constats, en lecture seule, sur une fiche reprise dont le titre n'est pas conforme.
 *
 * Recoupe ce que la fiche coche, ce que la description annonce (« Source : WEBRip »,
 * « Qualité : DVDRip (480p) », « Première : 2011 »), la taille mesurée dans le
 * MediaInfo et les noms de fichiers, puis dit ce qui se contredit et ce qui
 * corrigerait la fiche. Ne décide rien : chaque constat porte un niveau de
 * confiance, et c'est une personne qui choisit ce qu'on applique.
 *
 *   - sûr         : une mesure (MediaInfo) contredit la fiche ;
 *   - probable    : la fiche est vide ou incomplète et la description la complète ;
 *   - à confirmer : la fiche et la description se contredisent, sans mesure pour trancher ;
 *   - à la main   : aucune donnée ne permet de proposer quoi que ce soit.
 */
final class MigratedSheetDiagnosis
{
    public const SURE = 'sûr';
    public const PROBABLE = 'probable';
    public const TO_CONFIRM = 'à confirmer';
    public const MANUAL = 'à la main';

    /** Sources que la convention sait écrire dans un titre. */
    private const NAMEABLE_SOURCES = ['web-dl', 'webrip', 'bluray', 'bdrip', 'hdtv', 'dvdrip'];

    private const SOURCE_NAMES = ['webdl' => 'web-dl', 'webrip' => 'webrip', 'bluray' => 'bluray', 'bdrip' => 'bdrip', 'hdtv' => 'hdtv', 'dvdrip' => 'dvdrip'];

    /**
     * @param array{category: string, title: string, status: string, reason: string|null, nfo: string, values: array<string, array<int, string>>, description: string, dimensions?: string} $row
     * @return list<array{type: string, from: string, to: string, confidence: string, evidence: string}>
     */
    public static function findings(array $row): array
    {
        $findings = array_merge(self::resolution($row), self::source($row), self::year($row));

        if ($findings === [] && $row['status'] === MigratedTitleCatchUp::A_VERIFIER) {
            $findings[] = self::finding('titre', $row['title'], '', self::MANUAL, (string) $row['reason']);
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{type: string, from: string, to: string, confidence: string, evidence: string}>
     */
    private static function resolution(array $row): array
    {
        $fiche = $row['values']['resolution'] ?? [];
        $measured = $row['nfo'] !== '' ? $row['nfo'] : null;
        $declared = self::descriptionResolution((string) $row['description']);
        $size = (string) ($row['dimensions'] ?? '');
        $from = implode(', ', $fiche);

        if ($measured !== null && !self::sameResolution($fiche, $measured)) {
            return [self::finding('résolution', $from, $measured, self::SURE, 'MediaInfo ' . $size)];
        }

        if ($declared !== null && !self::sameResolution($fiche, $declared)) {
            $confidence = count($fiche) === 1 ? self::TO_CONFIRM : self::PROBABLE;

            return [self::finding('résolution', $from, $declared, $confidence, 'description « Qualité » : ' . $declared)];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{type: string, from: string, to: string, confidence: string, evidence: string}>
     */
    private static function source(array $row): array
    {
        $fiche = $row['values']['source'] ?? [];
        $declared = self::descriptionSource((string) $row['description']);
        $nameable = array_values(array_intersect($fiche, self::NAMEABLE_SOURCES));
        $from = implode(', ', $fiche);

        // Une source nommable et seule, d'accord avec la description (ou sans avis) : rien à dire.
        if (count($fiche) === 1 && $nameable !== [] && ($declared === null || $declared === $nameable[0])) {
            return [];
        }

        if ($declared === null) {
            return $row['status'] === MigratedTitleCatchUp::A_VERIFIER && str_contains((string) $row['reason'], 'source')
                ? [self::finding('source', $from, '', self::MANUAL, 'la description ne donne pas de source')]
                : [];
        }

        if ($fiche === []) {
            return [self::finding('source', '', $declared, self::PROBABLE, 'fiche sans source ; description : ' . $declared)];
        }

        return [self::finding('source', $from, $declared, self::TO_CONFIRM, 'fiche et description se contredisent ; image ' . ((string) ($row['dimensions'] ?? '') ?: 'non mesurée'))];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{type: string, from: string, to: string, confidence: string, evidence: string}>
     */
    private static function year(array $row): array
    {
        if ($row['category'] !== 'films' || $row['reason'] !== 'forme du titre non reconnue') {
            return [];
        }

        return preg_match('/^\s*Premi[eè]re\s*:\s*((?:19|20)\d{2})\s*$/imu', (string) $row['description'], $found) === 1
            ? [self::finding('année', '', $found[1], self::PROBABLE, 'description « Première »')]
            : [self::finding('année', '', '', self::MANUAL, 'ni dans le titre ni dans la description : à lire sur TMDB')];
    }

    /** Résolution annoncée par « Qualité : DVDRip (480p) » ou « Qualité : 720p HD », en slug de fiche. */
    private static function descriptionResolution(string $description): ?string
    {
        if (preg_match('/^\s*Qualit[eé]\s*:\s*(.+?)\s*$/imu', $description, $line) !== 1
            || preg_match('/(?<![\dA-Za-z])(2160p|4K|1080[pi]|720p|576p|480p)(?![\dA-Za-z])/i', $line[1], $found) !== 1) {
            return null;
        }

        return strtoupper($found[1]) === '4K' || strtolower($found[1]) === '2160p' ? '4k-2160p' : strtolower($found[1]);
    }

    /** Source annoncée par « Source : WEBRip », en slug de fiche. */
    private static function descriptionSource(string $description): ?string
    {
        if (preg_match('/^\s*Source\s*:\s*(.+?)\s*$/imu', $description, $found) !== 1) {
            return null;
        }

        return self::SOURCE_NAMES[strtolower((string) preg_replace('/[^A-Za-z]+/', '', $found[1]))] ?? null;
    }

    /**
     * La fiche et une résolution lue ailleurs s'accordent si c'est la même, ou si la
     * fiche dit « sd » et que l'autre est 480p ou 576p.
     *
     * @param array<int, string> $fiche
     */
    private static function sameResolution(array $fiche, string $other): bool
    {
        if ($fiche === []) {
            return false;
        }

        return $fiche === [$other] || ($fiche === ['sd'] && in_array($other, ['sd', '480p', '576p'], true));
    }

    /** @return array{type: string, from: string, to: string, confidence: string, evidence: string} */
    private static function finding(string $type, string $from, string $to, string $confidence, string $evidence): array
    {
        return ['type' => $type, 'from' => $from, 'to' => $to, 'confidence' => $confidence, 'evidence' => $evidence];
    }
}
