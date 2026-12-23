<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Lit la résolution dans un rapport MediaInfo recopié dans le NFO d'une fiche.
 *
 * Contrairement au nom de la release, la taille de l'image est mesurée sur le
 * fichier. On ne répond que lorsque la lecture est sûre : un seul rapport
 * vidéo (ou plusieurs qui concordent) et une taille qui tombe franchement dans
 * une résolution connue. Sinon on se tait et le membre choisit.
 */
final class MediaInfoReader
{
    /**
     * Slug de résolution tel qu'il existe dans `torrent_attribute_values`,
     * ou null si le NFO ne permet pas de trancher.
     */
    public static function resolutionSlug(string $nfo): ?string
    {
        $slugs = [];

        foreach (self::videoBlocks($nfo) as $block) {
            $width = self::pixels($block, 'Width|Largeur');
            $height = self::pixels($block, 'Height|Hauteur');

            if ($width === null || $height === null) {
                return null;
            }

            $slug = self::slugFor($width, $height, preg_match('/^\s*(?:Scan type|Type de balayage)\s*:\s*(?:Interlaced|Entrelac)/imu', $block) === 1);

            if ($slug === null) {
                return null;
            }

            $slugs[$slug] = true;
        }

        return count($slugs) === 1 ? (string) array_key_first($slugs) : null;
    }

    /**
     * Noms inscrits dans le bloc « General » du rapport (« Complete name »,
     * « Movie name », « Title ») : c'est le nom de la release d'origine, qui
     * porte souvent sa source (WEB-DL, HDTV…).
     *
     * @return array<int, string>
     */
    public static function releaseNames(string $nfo): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $nfo);

        if (preg_match('/^(?:General|Général)[ \t]*\n((?:[^\n]+\n?)+)/mu', $text, $block) !== 1) {
            return [];
        }

        preg_match_all('/^\s*(?:Complete name|Movie name|Title|Nom complet|Titre)\s*:\s*(\S.*)$/imu', $block[1], $names);

        return array_map('trim', $names[1]);
    }

    /**
     * Un bloc par piste vidéo : de la ligne « Video » (ou « Video #2 ») à la
     * ligne vide qui la suit.
     *
     * @return array<int, string>
     */
    private static function videoBlocks(string $nfo): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $nfo);

        if (preg_match_all('/^(?:Video|Vidéo)(?: #\d+)?[ \t]*\n((?:[^\n]+\n?)+)/mu', $text, $matches) < 1) {
            return [];
        }

        return $matches[1];
    }

    /** Valeur en pixels d'un champ, les espaces des milliers (« 1 920 ») retirés. */
    private static function pixels(string $block, string $labels): ?int
    {
        if (preg_match('/^\s*(?:' . $labels . ')\s*:\s*([\d \x{00A0}\x{202F}]+)\s*(?:pixels?|px)\b/imu', $block, $found) !== 1) {
            return null;
        }

        $value = (int) preg_replace('/\D/u', '', $found[1]);

        return $value > 0 ? $value : null;
    }

    /**
     * La hauteur utile est la plus grande de la hauteur réelle et de celle d'une
     * image 16:9 de même largeur : un film en cinémascope (1920 × 800) reste du
     * 1080p. Entre deux résolutions connues, on ne devine pas.
     */
    private static function slugFor(int $width, int $height, bool $interlaced): ?string
    {
        $effective = max($height, (int) round($width * 9 / 16));

        return match (true) {
            $effective >= 2000 && $effective < 2400 => '4k-2160p',
            $effective >= 1300 && $effective < 1500 => '1440p',
            $effective >= 1000 && $effective < 1200 => $interlaced ? '1080i' : '1080p',
            $effective >= 680 && $effective < 800 => '720p',
            $effective >= 560 && $effective < 620 => '576p',
            $effective >= 460 && $effective < 500 => '480p',
            $effective > 0 && $effective < 460 => 'sd',
            default => null,
        };
    }
}
