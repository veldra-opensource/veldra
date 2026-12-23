<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Lit la source et la résolution dans les lignes étiquetées d'une description
 * de l'ancien site (« Source : WEBRip », « Qualité : DVDRip (480p) »). La source
 * ne se lit que sur la ligne « Source » ; la résolution, sur « Résolution » ou
 * « Qualité ».
 *
 * Seule une ligne qui commence par son étiquette compte : le texte libre peut
 * citer un autre support (« aussi disponible en BluRay ») sans que ce soit
 * celui du fichier. Si deux lignes se contredisent, on ne répond pas.
 */
final class LegacyLabelledTags
{
    public static function source(string $description): ?string
    {
        // « Qualité : DVDRip (480p) » décrit le niveau d'encodage, pas l'origine : à côté de
        // « Source : WEBRip », la lire comme une source ferait croire à une contradiction.
        return self::single($description, 'source', 'source');
    }

    public static function resolution(string $description): ?string
    {
        return self::single($description, 'r[ée]solution|qualit[ée]|quality', 'resolution');
    }

    /**
     * Valeur brute d'une ligne étiquetée (« Genre : Drame, Comédie »), ou null si
     * l'étiquette est absente, vide ou répétée avec des valeurs différentes.
     *
     * @param string $labels Alternatives d'étiquettes, en expression régulière.
     */
    public static function value(string $description, string $labels): ?string
    {
        $found = [];

        foreach (self::lines($description) as $line) {
            if (preg_match('/^\s*(?:' . $labels . ')\s*:\s*(\S.*)$/iu', $line, $parts) === 1) {
                $found[trim($parts[1])] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private static function single(string $description, string $labels, string $group): ?string
    {
        $detector = new ReleaseAttributeDetector();
        $found = [];

        foreach (self::lines($description) as $line) {
            if (preg_match('/^\s*(?:' . $labels . ')\s*:\s*(.+)$/iu', $line, $parts) !== 1) {
                continue;
            }

            $slug = $detector->detect($parts[1])[$group][0] ?? null;

            if ($slug !== null) {
                $found[$slug] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * Lignes de texte, sans balisage BBCode, HTML ni Markdown.
     *
     * @return array<int, string>
     */
    private static function lines(string $description): array
    {
        $text = preg_replace(['/<br\s*\/?>/i', '/\[\/?[a-z*][^\]]*\]/i', '/<[^>]+>/', '/[*_`#>]/u', '/[\x{00A0}\x{202F}]/u'], ["\n", '', '', '', ' '], $description) ?? '';

        return preg_split('/\R/u', $text) ?: [];
    }
}
