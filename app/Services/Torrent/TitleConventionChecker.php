<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Repère ce qui manque au nom d'une publication vidéo pour suivre la convention
 * (langue, source, année d'un film ; le groupe est facultatif).
 *
 *   Titre.Numéro.Langue.Résolution.Plateforme.Source.Profondeur.Audio.Codec-GROUPE
 *
 * Simple avertissement : rien n'est refusé ni corrigé ici. Le titre réécrit dans
 * le bon ordre est proposé par TitleNormalizer. Un titre sans résolution ni épisode n'est pas reconnu
 * comme une vidéo (livres, jeux, musique) et ne donne aucun avertissement.
 */
final class TitleConventionChecker
{
    private const RESOLUTION = '/(?<![A-Za-z0-9])(?:480|576|720|1080|2160|4320)[pi]?(?![A-Za-z0-9])|(?<![A-Za-z0-9])4K(?![A-Za-z0-9])/i';
    private const EPISODE = '/(?<![A-Za-z0-9])S\d{1,2}(?:E\d{1,3})?(?![A-Za-z0-9])/i';
    private const LANGUAGE = '/(?<![A-Za-z0-9])(?:MULTi\d?|VFF|VFQ|VFB|VFI|VF2|VOF|VOQ|VOB|VOSTFR|VOST|VO|VF|FRENCH|TRUEFRENCH|SUBFRENCH|FASTSUB|ENGLISH)(?![A-Za-z0-9])/i';
    private const SOURCE = '/(?<![A-Za-z0-9])(?:WEB|WEB-DL|WEBDL|WEBRip|BluRay|BDRip|BRRip|HDTV|DVDRip|REMUX|HDLight|HDRip|DVD|UHD|AMZN|NF|DSNP)(?![A-Za-z0-9])/i';
    private const YEAR = '/(?<!\d)(?:19|20)\d{2}(?!\d)/';

    /**
     * Libellés des éléments absents, dans l'ordre de la convention.
     *
     * @return list<string>
     */
    public static function missing(string $title): array
    {
        $title = trim($title);
        if ($title === '' || !self::isVideo($title)) {
            return [];
        }

        $manque = [];

        if (preg_match(self::YEAR, $title) !== 1 && preg_match(self::EPISODE, $title) !== 1) {
            $manque[] = 'année';
        }
        if (preg_match(self::LANGUAGE, $title) !== 1) {
            $manque[] = 'langue';
        }
        if (preg_match(self::SOURCE, $title) !== 1) {
            $manque[] = 'source';
        }

        return $manque;
    }

    /**
     * Texte collé après le nom du groupe (« …x265-QTZ.Back.To.The.Future »).
     *
     * Souvent un second nom recopié par un outil. Prudent : il faut une
     * résolution avant le groupe, puis au moins trois mots commençant par une
     * lettre jusqu'à la fin ; un titre sans suite de ce genre ne dit rien.
     *
     * @return array{clean: string, trailing: string}|null Titre sans la suite, et la suite.
     */
    public static function trailingText(string $title): ?array
    {
        $title = trim($title);

        if (preg_match('/^(.*(?:480|576|720|1080|2160|4320)[pi]\b.*-[A-Za-z0-9]{2,})((?:\.[A-Za-z][A-Za-z0-9]*){3,})$/s', $title, $m) !== 1) {
            return null;
        }

        return ['clean' => $m[1], 'trailing' => $m[2]];
    }

    /**
     * Le titre dans le bon ordre, quand il peut être rangé sans rien perdre.
     *
     * Null si le titre est déjà bien rangé, n'est pas une vidéo, ou ne peut pas
     * être réécrit avec certitude.
     */
    public static function suggestion(string $title): ?string
    {
        if (!self::isVideo(trim($title))) {
            return null;
        }

        return (new TitleNormalizer())->propose($title);
    }

    private static function isVideo(string $title): bool
    {
        return preg_match(self::RESOLUTION, $title) === 1 || preg_match(self::EPISODE, $title) === 1;
    }

    /** Phrase prête à afficher, ou chaîne vide quand le nom est complet. */
    public static function sentence(string $title): string
    {
        $manque = self::missing($title);

        return $manque === [] ? '' : 'Nommage incomplet : il manque ' . implode(', ', $manque) . '.';
    }
}
