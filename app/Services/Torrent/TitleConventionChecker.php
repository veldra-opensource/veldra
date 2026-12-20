<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Repère ce qui manque au nom d'une publication vidéo pour suivre la convention.
 *
 *   Titre.Numéro.Langue.Résolution.Plateforme.Source.Profondeur.Audio.Codec-GROUPE
 *
 * Simple avertissement : rien n'est refusé ni corrigé ici (voir TitleNormalizer
 * pour la correction). Un titre sans résolution ni épisode n'est pas reconnu
 * comme une vidéo (livres, jeux, musique) et ne donne aucun avertissement.
 */
final class TitleConventionChecker
{
    private const RESOLUTION = '/(?<![A-Za-z0-9])(?:480|576|720|1080|2160|4320)[pi]?(?![A-Za-z0-9])|(?<![A-Za-z0-9])4K(?![A-Za-z0-9])/i';
    private const EPISODE = '/(?<![A-Za-z0-9])S\d{1,2}(?:E\d{1,3})?(?![A-Za-z0-9])/i';
    private const LANGUAGE = '/(?<![A-Za-z0-9])(?:MULTi\d?|VFF|VFQ|VFB|VFI|VF2|VOF|VOQ|VOB|VOSTFR|VOST|VO|VF|FRENCH|TRUEFRENCH|SUBFRENCH|FASTSUB|ENGLISH)(?![A-Za-z0-9])/i';
    private const SOURCE = '/(?<![A-Za-z0-9])(?:WEB|WEB-DL|WEBDL|WEBRip|BluRay|BDRip|BRRip|HDTV|DVDRip|REMUX|HDLight|HDRip|DVD|UHD|AMZN|NF|DSNP)(?![A-Za-z0-9])/i';
    private const YEAR = '/(?<!\d)(?:19|20)\d{2}(?!\d)/';
    /** Mots composés qui contiennent un tiret sans annoncer de groupe. */
    private const COMPOUNDS = '/WEB-DL|E-AC-?3|DTS-HD|DTS-X|DD-EX|H-?26[45]/i';

    /**
     * Libellés des éléments absents, dans l'ordre de la convention.
     *
     * @return list<string>
     */
    public static function missing(string $title): array
    {
        // Un nom de fichier collé tel quel (« …x265-GRP.mkv ») garde son groupe.
        $title = trim(preg_replace('/\.(?:mkv|mp4|avi|m4v|webm|ts|torrent)$/i', '', trim($title)) ?? $title);
        $video = preg_match(self::RESOLUTION, $title) === 1 || preg_match(self::EPISODE, $title) === 1;

        if ($title === '' || !$video) {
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

        $sansComposes = preg_replace(self::COMPOUNDS, '', $title) ?? $title;
        if (preg_match('/-[A-Za-z0-9]+$/', $sansComposes) !== 1) {
            $manque[] = 'groupe';
        }

        return $manque;
    }

    /** Phrase prête à afficher, ou chaîne vide quand le nom est complet. */
    public static function sentence(string $title): string
    {
        $manque = self::missing($title);

        return $manque === [] ? '' : 'Nommage incomplet : il manque ' . implode(', ', $manque) . '.';
    }
}
