<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Services\Torrent\TitleNormalizer;

/**
 * Range une fiche déjà publiée dans l'un de trois états, pour rattraper les
 * titres des fiches reprises avant la mise à la convention.
 *
 *   - conforme    : le titre suit déjà la convention, on n'y touche pas ;
 *   - a_corriger  : un titre sûr est proposé d'après la fiche (même règle que
 *                   la reprise : LegacyConventionTitle) ;
 *   - a_verifier  : donnée manquante ou contradictoire, un humain tranche.
 *
 * Les noms de fichiers ne servent qu'à recouper : s'ils disent autre chose que
 * la fiche (autre résolution, autre saison, autre année), la fiche passe en
 * « à vérifier » plutôt que de recevoir un titre faux. Rien n'est écrit ici.
 *
 * Un titre qui est déjà un nom de release écrit avec des espaces
 * (« Devil May Cry S02 MULTi 1080p WEBRiP x265-GROUPE Saison 2 ») passe par
 * le même rangement sans perte que la proposition de titre de l'upload
 * (`TitleNormalizer`), après retrait d'un « Saison N » redondant.
 */
final class MigratedTitleCatchUp
{
    public const CONFORME = 'conforme';
    public const A_CORRIGER = 'a_corriger';
    public const A_VERIFIER = 'a_verifier';

    private const RESOLUTION = '/(?<![A-Za-z0-9])(?:(?:480|576|720|1080|2160)[pi]|4K)(?![A-Za-z0-9])/i';
    private const SOURCE = '/(?<![A-Za-z0-9])(?:WEB-DL|WEBRip|BluRay|BDRip|HDTV|DVDRip)(?![A-Za-z0-9])/i';
    private const NUMBER = '/(?<![A-Za-z0-9])S\d{1,2}(?:E\d{1,3})?(?![A-Za-z0-9])|(?<![\dx])(?:19|20)\d{2}(?![\dx])|(?<![A-Za-z0-9])INTEGRALE(?![A-Za-z0-9])/i';

    /**
     * @param array<string, array<int, string>> $grouped Valeurs de la fiche, par groupe, en slugs.
     * @param list<string> $filePaths Chemins des fichiers du torrent.
     * @param string $description Description de la fiche : y sont lues l'année (« Première : 2005 ») et la source (« Source : WEBRip »).
     * @return array{status: string, proposed: string|null, reason: string|null}
     */
    public static function classify(
        string $title,
        string $categorySlug,
        array $grouped,
        ?string $measured,
        array $filePaths,
        string $description = '',
    ): array {
        if (self::isConventional($title)) {
            return ['status' => self::CONFORME, 'proposed' => null, 'reason' => null];
        }

        $diagnosis = LegacyConventionTitle::diagnose($title, $categorySlug, $grouped, $measured, $description);
        $proposed = $diagnosis['title'] ?? self::fromReleaseName($title);
        $fileResolutions = self::fileResolutions($filePaths);

        if ($proposed === null) {
            $reason = (string) $diagnosis['reason'];

            if (preg_match('/^(?:résolution de la fiche|plusieurs résolutions|résolution « )/u', $reason) === 1 && $fileResolutions !== []) {
                $reason .= ' (fichiers : ' . implode(', ', $fileResolutions) . ')';
            }

            return self::toCheck($reason);
        }

        $conflict = self::conflict($title, $categorySlug, $proposed, $fileResolutions, $filePaths);

        return $conflict === null
            ? ['status' => self::A_CORRIGER, 'proposed' => $proposed, 'reason' => null]
            : self::toCheck($conflict);
    }

    /**
     * Titre déjà écrit comme un nom de release (avec des espaces) : rangé sans
     * perte par le normaliseur de l'upload, ou rien. Un « Saison N » final n'est
     * retiré que s'il répète le S0N déjà présent. Les annotations laissées par
     * un ancien outil, « (non précisé) » ou « (auto, nom) », sont retirées d'abord.
     */
    private static function fromReleaseName(string $title): ?string
    {
        $original = trim($title);
        $title = trim((string) preg_replace('/\s*\((?:auto\b|non précisé)[^)]*\)/iu', '', $original));
        // « Film (2023) 2160p » : les parenthèses de l'année ne survivent pas au rangement.
        $title = (string) preg_replace('/\(\s*((?:19|20)\d{2})\s*\)/u', '$1', $title);

        if (preg_match('/(?<![A-Za-z0-9])S(\d{1,2})(?:E\d{1,3})?(?![A-Za-z0-9])/i', $title, $tag) === 1) {
            $title = (string) preg_replace('/\s+(?:Saison|Season)\s+0*' . (int) $tag[1] . '$/iu', '', $title);
        }

        $proposed = $title !== $original && self::isConventional($title) ? $title : (new TitleNormalizer())->propose($title);

        return $proposed !== null && $proposed !== $original && self::isConventional($proposed) && mb_strlen($proposed) <= 255
            ? $proposed
            : null;
    }

    /**
     * Déjà écrit à la convention : sans espace, avec une résolution (ou, en SD,
     * une source) et une saison, un épisode ou une année.
     */
    public static function isConventional(string $title): bool
    {
        $title = trim($title);

        return $title !== ''
            && preg_match('/\s/u', $title) !== 1
            && (preg_match(self::RESOLUTION, $title) === 1 || preg_match(self::SOURCE, $title) === 1)
            && preg_match(self::NUMBER, $title) === 1;
    }

    /**
     * Ce que disent les noms de fichiers, quand ils contredisent le titre proposé.
     *
     * @param list<string> $fileResolutions
     * @param list<string> $filePaths
     */
    private static function conflict(string $title, string $categorySlug, string $proposed, array $fileResolutions, array $filePaths): ?string
    {
        $resolution = preg_match(self::RESOLUTION, $proposed, $tag) === 1 ? self::normalizeResolution($tag[0]) : null;

        if ($fileResolutions !== [] && $fileResolutions !== [$resolution]) {
            return sprintf('noms de fichiers : %s ; fiche : %s', implode(', ', $fileResolutions), $resolution ?? 'SD');
        }

        $paths = implode("\n", $filePaths);

        if ($categorySlug === 'series' && preg_match('/(\d{1,2})$/', trim($title), $season) === 1) {
            preg_match_all('/(?<![A-Za-z0-9])S(\d{1,2})[ ._-]?E\d{1,3}/i', $paths, $found);
            $seasons = array_values(array_unique(array_map('intval', $found[1])));

            if ($seasons !== [] && $seasons !== [(int) $season[1]]) {
                sort($seasons);

                return sprintf('noms de fichiers : saison %s ; titre : saison %d', implode(', ', $seasons), (int) $season[1]);
            }
        }

        if ($categorySlug === 'films' && preg_match('/\((\d{4})\)$/', trim($title), $year) === 1) {
            preg_match_all('/(?<![\dx])((?:19|20)\d{2})(?![\dx])/i', $paths, $found);
            $years = array_values(array_unique($found[1]));

            if ($years !== [] && !in_array($year[1], $years, true)) {
                return sprintf('noms de fichiers : année %s ; titre : %s', implode(', ', $years), $year[1]);
            }
        }

        return null;
    }

    /**
     * Résolutions écrites dans les noms de fichiers (4K lu comme 2160p), sans doublon.
     *
     * @param list<string> $filePaths
     * @return list<string>
     */
    public static function fileResolutions(array $filePaths): array
    {
        preg_match_all(self::RESOLUTION, implode("\n", $filePaths), $found);
        $resolutions = array_unique(array_map(self::normalizeResolution(...), $found[0]));
        sort($resolutions);

        return array_values($resolutions);
    }

    /** Résolution écrite dans un titre (4K lu comme 2160p), ou null s'il n'en porte pas. */
    public static function titleResolution(string $title): ?string
    {
        return preg_match(self::RESOLUTION, $title, $tag) === 1 ? self::normalizeResolution($tag[0]) : null;
    }

    private static function normalizeResolution(string $tag): string
    {
        return strtoupper($tag) === '4K' ? '2160p' : strtolower($tag);
    }

    /** @return array{status: string, proposed: null, reason: string} */
    private static function toCheck(string $reason): array
    {
        return ['status' => self::A_VERIFIER, 'proposed' => null, 'reason' => $reason];
    }
}
