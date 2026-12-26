<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Étiquettes de codec ajoutées en fin de titre d'une fiche reprise
 * (`Steak.2007.VFF.WEBRip.MP3.XviD`) : codec audio commun, puis codec vidéo,
 * dans l'ordre du wiki « Publier un torrent ».
 *
 * Elles viennent des valeurs de la fiche. Un codec vidéo inconnu ou multiple
 * fait taire l'ensemble ; plusieurs codecs audio : on omet l'audio et on ne garde que le codec vidéo.
 */
final class LegacyCodecTags
{
    private const VIDEO = [
        'x265-hevc' => 'x265',
        'x264-h-264' => 'x264',
        'xvid' => 'XviD',
        'av1' => 'AV1',
        'vp9' => 'VP9',
        'mpeg-2' => 'MPEG2',
        'vc-1' => 'VC1',
    ];

    private const AUDIO = [
        'aac' => 'AAC',
        'ac3-dd' => 'AC3',
        'e-ac3-dd' => 'DDP',
        'dts' => 'DTS',
        'dts-hd-ma' => 'DTS-HD.MA',
        'dts-x' => 'DTS-X',
        'flac' => 'FLAC',
        'opus' => 'Opus',
        'mp3' => 'MP3',
        'dolby-truehd-atmos' => 'TrueHD.Atmos',
    ];

    /** Un codec déjà nommé dans le titre : on n'ajoute rien. */
    private const ALREADY = '/(?<![A-Za-z0-9])(?:x26[45]|H\.?26[45]|HEVC|AVC|XviD|DivX|AV1|VP9|AAC|AC3|DDP?|E-?AC-?3|DTS|FLAC|Opus|MP3|TrueHD)(?![A-Za-z0-9])/i';

    /**
     * @param list<string> $video slugs « codec-video » de la fiche
     * @param list<string> $audio slugs « codec-audio » de la fiche
     * @return list<string>
     */
    public static function tokens(array $video, array $audio): array
    {
        if (count($video) !== 1 || !isset(self::VIDEO[$video[0]])) {
            return [];
        }

        $tokens = [];

        if (count($audio) === 1 && isset(self::AUDIO[$audio[0]])) {
            $tokens[] = self::AUDIO[$audio[0]];
        }

        $tokens[] = self::VIDEO[$video[0]];

        return $tokens;
    }

    /** Le titre nomme-t-il déjà un codec, audio ou vidéo ? */
    public static function named(string $title): bool
    {
        return preg_match(self::ALREADY, $title) === 1;
    }

    /**
     * Le titre complété, ou null s'il porte déjà un codec ou si la fiche n'en donne pas.
     *
     * @param list<string> $video
     * @param list<string> $audio
     */
    public static function append(string $title, array $video, array $audio): ?string
    {
        $tokens = self::tokens($video, $audio);

        if ($tokens === [] || self::named($title)) {
            return null;
        }

        $detailed = $title . '.' . implode('.', $tokens);

        return mb_strlen($detailed) <= 255 ? $detailed : null;
    }
}
