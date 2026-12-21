<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Détecte les attributs techniques d'une release à partir de son nom.
 *
 * Les noms de release suivent des conventions implicites mais très répandues :
 * « Film.Name.2023.1080p.BluRay.x265.VOSTFR » ou « Film 2023 MULTI TRUEFRENCH
 * 1080p BluRay x265 ». Cette classe parcourt ces motifs et renvoie les slugs
 * des valeurs telles qu'elles existent dans `torrent_attribute_values`.
 *
 * Chaque groupe retourne un tableau de slugs (un seul pour les choix uniques,
 * plusieurs pour les choix multiples).
 */
final class ReleaseAttributeDetector
{
    /**
     * Analyse un nom de release et retourne les slugs d'attributs détectés.
     *
     * @return array<string, list<string>> groupe (slug) → liste de slugs de valeurs
     */
    public function detect(string $name): array
    {
        $detected = [];

        // --- Résolution (un seul choix) ---
        $resolutions = [
            '/(?<!\d)2160p(?!\d)/i' => '4k-2160p',
            '/(?<!\d)4k(?!p|light|video|youtube|downloader)/i' => '4k-2160p',
            '/\bultra[\.\-\s]?hd\b/i' => '4k-2160p',
            '/(?<!\d)uhd(?!blu)/i' => '4k-2160p',
            '/(?<!\d)1440p(?!\d)/i' => '1440p',
            '/(?<!\d)1080p(?!\d)/i' => '1080p',
            '/(?<!\d)1080i(?!\d)/i' => '1080i',
            '/(?<!\d)720p(?!\d)/i' => '720p',
            '/(?<!\d)576p(?!\d)/i' => '576p',
            '/(?<!\d)480p(?!\d)/i' => '480p',
            '/\bsd\b/i' => 'sd',
        ];
        foreach ($resolutions as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['resolution'] = [$slug];
                break;
            }
        }

        // --- Source (un seul choix) ---
        $sources = [
            '/\buhd[\.\-\s]?blu[\.\-\s]?ray\b/i' => 'uhd-bluray',
            '/\bblu[\.\-\s]?ray[\.\-\s]?remux\b/i' => 'bluray-remux',
            '/\bremux[\.\-\s]?blu[\.\-\s]?ray\b/i' => 'bluray-remux',
            '/\buhd[\.\-\s]?remux\b/i' => 'bluray-remux',
            '/\bremux\b/i' => 'bluray-remux',
            '/\bblu[\.\-\s]?ray\b/i' => 'bluray',
            '/\bbdrip\b/i' => 'bdrip',
            '/\bweb[\.\-\s]?dl\b/i' => 'web-dl',
            '/\bwebrip\b/i' => 'webrip',
            '/\bweb\b(?!-?dl|rip)/i' => 'web-dl',
            '/\bhdtv\b/i' => 'hdtv',
            '/\bdvdrip\b/i' => 'dvdrip',
            '/\bdvd\b/i' => 'dvd',
            '/\bhdrip\b/i' => 'hdrip',
            '/\bscr\b/i' => 'scr',
            '/\bts[\.\-\s]?cam\b/i' => 'ts-cam',
            '/\bcam\b/i' => 'ts-cam',
        ];
        foreach ($sources as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['source'] = [$slug];
                break;
            }
        }

        // --- Codec vidéo (un seul choix) ---
        $codecsVideo = [
            '/\bx265\b/i' => 'x265-hevc',
            '/\bh[\.\-\s]?265\b/i' => 'x265-hevc',
            '/\bhevc\b/i' => 'x265-hevc',
            '/\bx264\b/i' => 'x264-h-264',
            '/\bh[\.\-\s]?264\b/i' => 'x264-h-264',
            '/\bavc\b/i' => 'x264-h-264',
            '/\bav1\b/i' => 'av1',
            '/\bvp9\b/i' => 'vp9',
            '/\bxvid\b/i' => 'xvid',
            '/\bmpeg[\.\-\s]?2\b/i' => 'mpeg-2',
            '/\bvc[\.\-\s]?1\b/i' => 'vc-1',
        ];
        foreach ($codecsVideo as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['codec-video'] = [$slug];
                break;
            }
        }

        // --- Codec audio (plusieurs choix) ---
        $codecsAudio = [
            '/\btruehd[\.\-\s]?atmos\b/i' => 'dolby-truehd-atmos',
            '/\btru[\.\-\s]?hd[\.\-\s]?atmos\b/i' => 'dolby-truehd-atmos',
            '/\btruehd\b/i' => 'dolby-truehd-atmos',
            '/\btru[\.\-\s]?hd\b/i' => 'dolby-truehd-atmos',
            '/\bdts[\.\-\s]?hd[\.\-\s]?ma\b/i' => 'dts-hd-ma',
            '/\bdts[\.\-\s]?x\b/i' => 'dts-x',
            '/\be[\.\-\s]?ac3\b/i' => 'e-ac3-dd',
            '/\bddp\b/i' => 'e-ac3-dd',
            '/\bdd[\.\-\s]?\+/i' => 'e-ac3-dd',
            '/\batmos\b/i' => 'dolby-truehd-atmos',
            '/\bac3\b/i' => 'ac3-dd',
            '/\bdd\b(?![\.\-\s]?\+)/i' => 'ac3-dd',
            '/\bdts\b(?![\.\-\s]?(?:hd|x|ma))/i' => 'dts',
            '/\bflac\b/i' => 'flac',
            '/\baac\b/i' => 'aac',
            '/\bopus\b/i' => 'opus',
            '/\bmp3\b/i' => 'mp3',
        ];
        foreach ($codecsAudio as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['codec-audio'][] = $slug;
            }
        }

        // --- Plage dynamique (plusieurs choix) ---
        $dynamics = [
            '/\bdolby[\.\-\s]?vision\b/i' => 'dolby-vision',
            '/(?<![\w])dv(?!d|r|p|c|s)/i' => 'dolby-vision',
            '/\bhdr10\+\b/i' => 'hdr10',
            '/\bhdr10\b/i' => 'hdr10',
            '/\bhdr\b/i' => 'hdr10',
            '/\bhlg\b/i' => 'hlg',
            '/\bsdr\b/i' => 'sdr',
        ];
        foreach ($dynamics as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['dynamique'][] = $slug;
            }
        }

        // --- Langue audio (plusieurs choix) ---
        $languages = [
            '/\bvostfr\b/i' => 'vostfr',
            '/\bsubfrench\b/i' => 'vostfr',
            '/\btruefrench\b/i' => 'vff-france',
            '/\bvff\b/i' => 'vff-france',
            '/\bvf2\b/i' => 'vff-france',
            '/\bfrench\b/i' => 'vff-france',
            '/\bvfq\b/i' => 'vfq-quebec',
            '/\bquebec\b/i' => 'vfq-quebec',
            '/\bvfi\b/i' => 'vfi',
            '/\bmulti\b/i' => 'multi',
            '/\bvo\b(?![\.\-\s]?stfr)/i' => 'vo',
        ];
        foreach ($languages as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['langue-audio'][] = $slug;
            }
        }

        // --- Sous-titres (plusieurs choix) ---
        if (preg_match('/\bvostfr\b/i', $name) || preg_match('/\bsubfrench\b/i', $name)) {
            $detected['sous-titres'][] = 'francais';
        }
        if (preg_match('/\bsub(?:title)?s?\b/i', $name)) {
            $detected['sous-titres'][] = 'anglais';
        }

        // --- Édition (plusieurs choix) ---
        $editions = [
            '/\bdirector[\.\-\s]?s[\.\-\s]?cut\b/i' => 'director-s-cut',
            '/\bextended\b/i' => 'version-longue',
            '/\bremaster/i' => 'remasterise',
            '/\bimax\b/i' => 'imax',
            '/\buncut\b/i' => 'non-censure',
            '/\buncensored\b/i' => 'non-censure',
            '/\bcomplete\b/i' => 'coffret-integrale',
            '/\bint[ée]grale\b/i' => 'coffret-integrale',
        ];
        foreach ($editions as $pattern => $slug) {
            if (preg_match($pattern, $name)) {
                $detected['edition'][] = $slug;
            }
        }

        // --- Décennie (un seul choix, déduite de l'année) ---
        if (preg_match('/(?<!\d)(19\d{2}|20\d{2})(?!\d)/', $name, $m)) {
            $year = (int) $m[1];
            $decade = (int) (floor($year / 10) * 10);
            $detected['annee'] = ["{$decade}s"];
        }

        // Dédupliquer les choix multiples
        foreach ($detected as $group => $values) {
            $detected[$group] = array_values(array_unique($values));
        }

        return $detected;
    }
}