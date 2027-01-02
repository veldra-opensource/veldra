<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Repère ce qui manque au nom d'une publication vidéo pour suivre la convention
 * (langue, source, codec vidéo, année d'un film ; le groupe est facultatif).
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
    private const EPISODE = '/(?<![A-Za-z0-9])(?:S\d{1,2}(?:E\d{1,3})?|INTEGRALE)(?![A-Za-z0-9])/i';
    private const LANGUAGE = '/(?<![A-Za-z0-9])(?:MULTi\d?|VFF|VFQ|VFB|VFI|VF2|VOF|VOQ|VOB|VOSTFR|VOST|VO|VF|FRENCH|TRUEFRENCH|SUBFRENCH|FASTSUB|ENGLISH)(?![A-Za-z0-9])/i';
    private const SOURCE = '/(?<![A-Za-z0-9])(?:WEB|WEB-DL|WEBDL|WEBRip|BluRay|BDRip|BRRip|HDTV|DVDRip|REMUX|HDLight|HDRip|DVD|UHD|AMZN|NF|DSNP)(?![A-Za-z0-9])/i';
    private const YEAR = '/(?<!\d)(?:19|20)\d{2}(?!\d)/';
    private const VIDEO_CODEC = '/(?<![A-Za-z0-9])(?:x26[45]|H\.?26[45]|HEVC|AVC|XviD|DivX|AV1|VP9|MPEG-?[24])(?![A-Za-z0-9])/i';

    /**
     * Noms de sites de téléchargement parfois recopiés à la place du groupe
     * (« …x264-Wawacity.red »). Un site n'est pas une équipe de publication.
     * Liste prudente (casse ignorée) ; à compléter ici.
     */
    private const SITE_NAMES = [
        'wawacity', 'zonetelechargement', 'zone-telechargement', 'zone-téléchargement', 'torrent9', 'torrent911',
        'cpasbien', 'yggtorrent', 'oxtorrent', 'sharewood', 'darkiworld', 'lacale',
    ];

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
        if (preg_match(self::VIDEO_CODEC, $title) !== 1) {
            $manque[] = 'codec vidéo';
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
     * Nom du film recopié après les informations techniques, avant le groupe
     * (« Romeo.+Juliette.1996.MULTi.1080p.BluRay.x265.Romeo.+Juliet-VMPP »).
     *
     * Prudent : on cherche, après la résolution et avant le groupe, le premier
     * mot du nom (au moins 4 lettres, pris avant l'année). Sans année, sans
     * résolution ou sans reprise de ce mot, on ne dit rien.
     *
     * @return array{clean: string, repeated: string}|null Titre sans la reprise, et la reprise.
     */
    public static function repeatedName(string $title): ?array
    {
        $title = trim($title);
        $tiret = strrpos($title, '-');

        if ($tiret === false) {
            return null;
        }

        $mots = explode('.', substr($title, 0, $tiret));
        $groupe = substr($title, $tiret);
        $annee = null;
        $resolution = null;

        foreach ($mots as $i => $mot) {
            if ($annee === null && preg_match('/^(?:19|20)\d{2}$/', $mot) === 1) {
                $annee = $i;
            }
            if ($resolution === null && preg_match('/^(?:480|576|720|1080|2160|4320)[pi]$/i', $mot) === 1) {
                $resolution = $i;
            }
        }

        if ($annee === null || $resolution === null || $annee < 1) {
            return null;
        }

        $cle = null;
        foreach (array_slice($mots, 0, $annee) as $mot) {
            $net = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $mot));
            if (strlen($net) >= 4) {
                $cle = $net;

                break;
            }
        }

        if ($cle === null) {
            return null;
        }

        for ($i = $resolution + 1; $i < count($mots); ++$i) {
            if (strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $mots[$i])) === $cle) {
                return [
                    'clean' => implode('.', array_slice($mots, 0, $i)) . $groupe,
                    'repeated' => implode('.', array_slice($mots, $i)),
                ];
            }
        }

        return null;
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

    /**
     * Proposition faite au modérateur : le rangement sûr si le site en connaît
     * un, sinon le même titre avec des points à la place des espaces.
     *
     * Le site n'applique jamais seul la seconde forme (voir `suggestion()`).
     */
    public static function moderatorSuggestion(string $title): ?string
    {
        $titre = trim($title);

        if (!self::isVideo($titre)) {
            return null;
        }

        return self::suggestion($titre) ?? (new TitleNormalizer())->dotted($titre);
    }

    /**
     * Le titre corrigé quand seule la casse change.
     *
     * « Multi » pour « MULTi », « Bluray » pour « BluRay » : aucune information
     * n'est touchée, il n'y a donc rien à
     * signaler au membre. Tout ce qui déplace ou retire un mot reste une
     * suggestion que la modération décide.
     */
    public static function cosmeticFix(string $title): ?string
    {
        $titre = trim($title);
        $propose = self::suggestion($titre);

        if ($propose === null || $propose === $titre) {
            return null;
        }

        return strcasecmp($titre, $propose) === 0 ? $propose : null;
    }

    private static function isVideo(string $title): bool
    {
        return preg_match(self::RESOLUTION, $title) === 1 || preg_match(self::EPISODE, $title) === 1;
    }

    /** Phrase prête à afficher, ou chaîne vide quand le nom est complet. */
    public static function sentence(string $title): string
    {
        $manque = self::missing($title);
        $phrases = [];

        if ($manque !== []) {
            $phrases[] = 'Nommage incomplet : il manque ' . implode(', ', $manque) . '.';
        }

        $site = self::siteAsGroup($title);

        if ($site !== null) {
            $phrases[] = self::siteSentence($site);
        }

        return implode(' ', $phrases);
    }

    /**
     * Nom de site écrit à la place du groupe (texte après le dernier tiret), tel
     * qu'il apparaît dans le titre, ou null. Seule une publication vidéo est
     * concernée, et le nom doit être exactement celui d'un site connu (avec ou
     * sans extension : « Wawacity », « Wawacity.red »).
     */
    public static function siteAsGroup(string $title): ?string
    {
        $title = trim($title);

        if (!self::isVideo($title)) {
            return null;
        }

        $noms = implode('|', array_map(static fn (string $nom): string => preg_quote($nom, '/'), self::SITE_NAMES));

        if (preg_match('/-((?:' . $noms . ')(?:\.[a-z]{2,6})?)$/iu', $title, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** Phrase d'avertissement pour un nom de site à la place du groupe. */
    public static function siteSentence(string $site): string
    {
        return 'Nom de site à la place du groupe : « ' . $site . ' » n\'est pas une équipe de publication, retire-le ou mets le vrai groupe.';
    }
}
