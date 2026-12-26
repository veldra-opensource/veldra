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

    /** Taille de l'image de la première piste vidéo (« 720x406 »), pour l'afficher à côté d'un constat. */
    public static function dimensions(string $nfo): ?string
    {
        foreach (self::videoBlocks($nfo) as $block) {
            $width = self::pixels($block, 'Width|Largeur');
            $height = self::pixels($block, 'Height|Hauteur');

            return $width !== null && $height !== null ? $width . 'x' . $height : null;
        }

        return null;
    }

    /**
     * Slug du codec vidéo lu dans le rapport (un seul, toutes pistes vidéo
     * d'accord), ou null si le NFO ne permet pas de trancher.
     *
     * Un « MPEG-4 Visual » n'est lu comme XviD que si le rapport le dit
     * (Codec ID ou bibliothèque d'encodage) : DivX et autres restent au membre.
     */
    public static function videoCodecSlug(string $nfo): ?string
    {
        $slugs = [];

        foreach (self::videoBlocks($nfo) as $block) {
            $format = preg_match('/^\s*Format\s*:\s*(\S.*)$/imu', $block, $found) === 1 ? trim($found[1]) : '';

            $slug = match (true) {
                preg_match('/^HEVC\b/i', $format) === 1 => 'x265-hevc',
                preg_match('/^AVC\b/i', $format) === 1 => 'x264-h-264',
                preg_match('/^AV1\b/i', $format) === 1 => 'av1',
                preg_match('/^VP9\b/i', $format) === 1 => 'vp9',
                preg_match('/^VC-1\b/i', $format) === 1 => 'vc-1',
                preg_match('/^MPEG Video\b/i', $format) === 1 && preg_match('/Format version\s*:\s*Version 2/i', $block) === 1 => 'mpeg-2',
                preg_match('/^MPEG-4 Visual\b/i', $format) === 1 && preg_match('/xvid/i', $block) === 1 => 'xvid',
                default => null,
            };

            if ($slug === null) {
                return null;
            }

            $slugs[$slug] = true;
        }

        return count($slugs) === 1 ? (string) array_key_first($slugs) : null;
    }

    /**
     * Slugs de codec audio lus dans les blocs « Audio » du rapport (un par codec
     * reconnu), ou un tableau vide si le NFO n'en donne aucun de sûr.
     *
     * Les formats ambigus (DTS sans précision, « MLP FBA » sans Atmos…) ne sont
     * pas devinés : mieux vaut laisser le membre cocher que cocher faux.
     *
     * @return list<string>
     */
    public static function audioCodecSlugs(string $nfo): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $nfo);

        if (preg_match_all('/^Audio(?: #\d+)?[ \t]*\n((?:[^\n]+\n?)+)/mu', $text, $blocks) < 1) {
            return [];
        }

        $slugs = [];

        foreach ($blocks[1] as $block) {
            $slug = self::audioSlugFor($block);

            if ($slug === null) {
                return [];
            }

            $slugs[$slug] = true;
        }

        return array_keys($slugs);
    }

    private static function audioSlugFor(string $block): ?string
    {
        $format = preg_match('/^\s*Format\s*:\s*(\S.*)$/imu', $block, $found) === 1 ? trim($found[1]) : '';
        $commercial = preg_match('/^\s*(?:Commercial name|Nom commercial)\s*:\s*(\S.*)$/imu', $block, $found) === 1 ? trim($found[1]) : '';
        $haystack = $format . ' ' . $commercial;

        return match (true) {
            preg_match('/atmos/i', $haystack) === 1 => 'dolby-truehd-atmos',
            preg_match('/^E-AC-3\b/i', $format) === 1 => 'e-ac3-dd',
            preg_match('/^AC-3\b/i', $format) === 1 => 'ac3-dd',
            preg_match('/^AAC\b/i', $format) === 1 => 'aac',
            preg_match('/^FLAC\b/i', $format) === 1 => 'flac',
            preg_match('/^Opus\b/i', $format) === 1 => 'opus',
            preg_match('/^MPEG Audio\b/i', $format) === 1 && preg_match('/Layer 3/i', $block) === 1 => 'mp3',
            preg_match('/^DTS\b/i', $format) === 1 && preg_match('/\bMA\b|HD Master/i', $haystack . ' ' . $block) === 1 => 'dts-hd-ma',
            preg_match('/^DTS\b/i', $format) === 1 && preg_match('/\bXLL\b|\bX\b|HRA|ES/i', $block) !== 1 => 'dts',
            default => null,
        };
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
