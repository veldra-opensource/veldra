<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Met un titre de publication à la convention du site.
 *
 *   Titre.Numéro.Langue.Résolution.Plateforme.Source.Profondeur.Audio.Codec-GROUPE
 *
 * Le numéro vaut l'année pour un film, SxxEyy pour un épisode.
 *
 * Deux règles tiennent tout le reste :
 *
 * 1. Rien n'est inventé. Chaque étiquette doit déjà figurer dans le titre
 *    d'origine ; ce qui manque reste absent.
 * 2. Rien n'est perdu. Si une étiquette du titre d'origine ne se retrouve pas
 *    dans la proposition, celle-ci est refusée — c'est `safe()` qui le dit.
 *    Sur un tracker, le titre est ce par quoi les membres retrouvent une
 *    publication : mieux vaut un titre mal rangé qu'un titre amputé.
 */
final class TitleNormalizer
{
    private const LANGUAGE_VARIANT = 'VFF|VFQ|VFB|VF2|VOF|VOQ|VOB';
    private const SOURCES = [
        'WEB' => 'WEB', 'WEBDL' => 'WEB-DL', 'WEBRIP' => 'WEBRip', 'BLURAY' => 'BluRay',
        'HDTV' => 'HDTV', 'DVDRIP' => 'DVDRip', 'BDRIP' => 'BDRip', 'BRRIP' => 'BRRip',
    ];

    /**
     * Proposition conforme à la convention, et sûre à appliquer telle quelle.
     *
     * Renvoie `null` quand le titre ne peut pas être décomposé avec certitude,
     * quand il est déjà conforme, ou quand la proposition perdrait quelque
     * chose : il n'y a alors rien à corriger automatiquement, sauf la
     * ponctuation (points, tirets) et une extension de fichier, corrigées seules.
     */
    public function propose(string $title): ?string
    {
        $propose = $this->normalize($title);

        if ($propose === '' || $propose === trim($title) || !$this->safe($title, $propose)) {
            // Repli : si le titre ne se range pas sans perte, on corrige au moins
            // la ponctuation et l'extension de fichier, qui ne sont pas de
            // l'information.
            return $this->tidyPunctuation($title);
        }

        return $propose;
    }

    /**
     * Repli : ne corrige que la ponctuation, sans rien déplacer ni retirer.
     *
     * Points en double, « .-. » devant le groupe (« AAC.5.1.-.QTZ »),
     * extension de fichier collée à la fin, point oublié avant le codec
     * (« DDP2.0x265 »). Les titres écrits avec des espaces restent du ressort
     * du rangement complet (ou de `dotted()`, réservé au modérateur). Le
     * résultat n'est rendu que s'il garde exactement les mêmes mots.
     */
    private function tidyPunctuation(string $title): ?string
    {
        $titre = trim($title);
        $propre = preg_replace('/\.(?:mkv|mp4|avi|m4v|webm|ts|torrent)$/i', '', $titre) ?? $titre;
        $propre = $this->unglueCodec($propre);

        $propre = preg_replace('/\.+-\.*|\.*-\.+/', '-', $propre) ?? $propre;
        $propre = trim(preg_replace('/\.{2,}/', '.', $propre) ?? $propre, '.');

        if ($propre === '' || $propre === $titre || !$this->safe($titre, $propre)) {
            return null;
        }

        return $propre;
    }

    /**
     * Le même titre avec des points à la place des espaces, des tirets
     * séparateurs et des parenthèses — rien ne change d'ordre, rien n'est retiré.
     *
     * Réservé au modérateur, qui voit la proposition avant de l'appliquer : le
     * site ne s'en sert jamais seul, car un titre à espaces qu'il ne sait pas
     * ranger reste ambigu (« h 264 », « 1x07 »…).
     */
    public function dotted(string $title): ?string
    {
        $titre = trim($title);

        if (!str_contains($titre, ' ')) {
            return null;
        }

        $propre = preg_replace('/\.(?:mkv|mp4|avi|m4v|webm|ts|torrent)$/i', '', $titre) ?? $titre;
        $propre = $this->unglueCodec($propre);
        // « Titre - Groupe » en fin de nom reste un groupe ; ailleurs, le tiret
        // entouré d'espaces n'est qu'un séparateur.
        $propre = preg_replace('/\s+-\s*([A-Za-z0-9_]+)$/u', '-$1', $propre) ?? $propre;
        $propre = preg_replace('/\s+-\s+/u', ' ', $propre) ?? $propre;
        $propre = preg_replace('/[()\[\]]/u', ' ', $propre) ?? $propre;
        $propre = preg_replace('/\s+/u', '.', trim($propre)) ?? $propre;
        $propre = preg_replace('/\.+-\.*|\.*-\.+/', '-', $propre) ?? $propre;
        $propre = trim(preg_replace('/\.{2,}/', '.', $propre) ?? $propre, '.');

        if ($propre === '' || $propre === $titre || !$this->safe($titre, $propre)) {
            return null;
        }

        return $propre;
    }

    /** Forme conforme, sans garantie : `propose()` est la porte d'entrée sûre. */
    public function normalize(string $title): string
    {
        $base = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        $base = preg_replace('/\.(?:mkv|mp4|avi|m4v|webm|torrent)$/i', '', $base) ?: $base;

        if ($base === '') {
            return trim($title);
        }

        $base = $this->unglueCodec($base);

        $episode = [];
        $serie = preg_match('/(?<![A-Za-z0-9])(?:S)?(\d{1,2})(?:[ ._-]*E|x)(\d{1,3})(?!\d)/i', $base, $episode, PREG_OFFSET_CAPTURE) === 1;
        $annee = [];
        $aAnnee = preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/', $base, $annee, PREG_OFFSET_CAPTURE) === 1;

        $pack = [];
        $aPack = preg_match('/(?<![A-Za-z0-9])(S\d{2}|INTEGRALE)(?![A-Za-z0-9])/i', $base, $pack, PREG_OFFSET_CAPTURE) === 1;
        if ($serie) {
            $candidat = substr($base, 0, (int) $episode[0][1]);
            $numero = 'S' . str_pad((string) (int) $episode[1][0], 2, '0', STR_PAD_LEFT)
                . 'E' . str_pad((string) (int) $episode[2][0], 2, '0', STR_PAD_LEFT);
        } elseif ($aPack) {
            $candidat = substr($base, 0, (int) $pack[0][1]);
            $numero = strtoupper($pack[1][0]);
        } elseif ($aAnnee) {
            $candidat = substr($base, 0, (int) $annee[0][1]);
            $numero = (string) $annee[1][0];
        } else {
            // Sans année ni épisode, impossible de dire où s'arrête le titre.
            return '';
        }

        $titre = $this->safeTitle($candidat);

        if ($titre === '') {
            return '';
        }

        $parts = array_filter([
            $titre,
            $numero,
            $this->language($base),
            $this->first($base, '(?<!\d)(480p|576p|720p|1080p|2160p)(?!\d)', true),
            $this->platform($base),
            $this->source($base),
            $this->first($base, '(?<![A-Za-z0-9])((?:8|10|12)bits?)(?![A-Za-z0-9])', true),
            $this->audio($base),
            $this->codec($base),
        ], static fn (string $part): bool => $part !== '');

        $groupe = [];

        $suffixe = '';
        if (preg_match('/(?<![ ._-])-([A-Za-z0-9][A-Za-z0-9_]*)$/', $base, $groupe) === 1
            && preg_match('/^(?:DL|Rip|HD|MA|REMUX|480p|576p|720p|1080[pi]|1440p|2160p|x26[45]|XviD|h26[45]|HEVC|AV1|AAC|MP3|AC3|EAC3|DDP|DTS|FLAC|HDR10|(?:8|10|12)bits?)$/i', $groupe[1]) !== 1) {
            $suffixe = '-' . $groupe[1];
        }

        return implode('.', $parts) . $suffixe;
    }

    /**
     * La proposition dit-elle exactement la même chose que l'original ?
     *
     * Comparaison sur les suites de lettres et de chiffres, accents et
     * ponctuation neutralisés : seul compte ce qui porte du sens. Les deux
     * ensembles doivent coïncider — un jeton perdu ampute le titre, un jeton
     * apparu signifie que la décomposition a inventé quelque chose. Dans les
     * deux cas, on ne touche à rien.
     */
    public function safe(string $original, string $propose): bool
    {
        if ($propose === '' || mb_strlen($propose) > 255) {
            return false;
        }

        $extension = '/\.(?:mkv|mp4|avi|m4v|webm|torrent)$/i';
        $avant = $this->tokens($this->unglueCodec(preg_replace($extension, '', trim($original)) ?? $original));
        $apres = $this->tokens($this->unglueCodec(preg_replace($extension, '', trim($propose)) ?? $propose));
        sort($avant);
        sort($apres);

        return $avant === $apres;
    }

    /**
     * Remet le point oublié entre un chiffre et le codec vidéo qui le suit :
     * « DDP2.0x265 » se lit « DDP2.0 » puis « x265 ». Sans cela, le codec
     * est invisible et le nom passe pour incomplet.
     */
    private function unglueCodec(string $value): string
    {
        return preg_replace('/(?<=\d)(?=(?:x26[45]|XviD|HEVC|AV1)(?![A-Za-z0-9]))/i', '.', $value) ?? $value;
    }

    /** @return list<string> */
    private function tokens(string $value): array
    {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = mb_strtolower($ascii !== false && $ascii !== '' ? $ascii : $value, 'UTF-8');
        $trouves = [];
        preg_match_all('/[a-z0-9]+/', $value, $trouves);

        return array_values(array_unique($trouves[0] ?? []));
    }

    private function safeTitle(string $value): string
    {
        $value = preg_replace('/[._]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s*\((?:19|20)\d{2}\)\s*$/u', '', $value) ?? $value;
        $value = preg_replace('/[:\\\\\/*?"<>|]/u', ' ', $value) ?? $value;
        $value = preg_replace('/[\s.]+/u', '.', trim($value)) ?? $value;

        return trim($value, '.-');
    }

    private function first(string $base, string $pattern, bool $lower = false): string
    {
        $trouve = [];

        if (preg_match('/' . $pattern . '/i', $base, $trouve) !== 1) {
            return '';
        }

        return $lower ? mb_strtolower($trouve[1]) : $trouve[1];
    }

    private function language(string $base): string
    {
        $tags = '(?:(?:MULTi|FRENCH)[ ._-](?:' . self::LANGUAGE_VARIANT . ')|TRUEFRENCH|FRENCH|MULTi|VOSTFR|VOST|VO|'
            . self::LANGUAGE_VARIANT . ')';
        $trouve = $this->first($base, '(?<![A-Za-z0-9])(' . $tags . ')(?![A-Za-z0-9])');

        if ($trouve === '') {
            return '';
        }

        $trouve = preg_replace('/[ ._-]+/', '.', mb_strtoupper($trouve)) ?? $trouve;

        return preg_replace('/^MULTI(?=\.|$)/', 'MULTi', $trouve) ?? $trouve;
    }

    private function source(string $base): string
    {
        $trouve = $this->first($base, '(?<![A-Za-z0-9])(Blu[ ._-]?Ray|WEB[ ._-]?DL|WEB[ ._-]?Rip|WEB|HDTV|DVDRip|BDRip|BRRip)(?![A-Za-z0-9])');

        return self::SOURCES[strtoupper(preg_replace('/[ ._-]/', '', $trouve) ?? $trouve)] ?? '';
    }

    /** La plateforme n'a de sens que pour une source Web. */
    private function platform(string $base): string
    {
        if (!in_array($this->source($base), ['WEB', 'WEB-DL', 'WEBRip'], true)) {
            return '';
        }

        return mb_strtoupper($this->first($base, '(?<![A-Za-z0-9])(NF|AMZN|DSNP|HMAX|ATVP|CR)(?![A-Za-z0-9])'));
    }

    /** Piste sonore : « DDP5.1 », « DTS-HD.MA.7.1 », « Atmos »… */
    private function audio(string $base): string
    {
        $trouve = $this->first(
            $base,
            '(?<![A-Za-z0-9])((?:DDP?|E-?AC-?3|AC-?3|DTS(?:[ ._-]?HD)?(?:[ ._-]?MA)?|TrueHD|FLAC|AAC|MP3|Opus|Atmos)'
            . '(?:[ ._-]?\d(?:[ ._]\d)?)?)(?![A-Za-z0-9])',
        );

        if ($trouve === '') {
            return '';
        }

        // Le tiret de « DTS-HD » ou « E-AC-3 » fait partie du nom de la piste :
        // seuls les espaces et les soulignés deviennent des points.
        return trim(preg_replace('/[ _]+/', '.', $trouve) ?? $trouve, '.');
    }

    private function codec(string $base): string
    {
        $trouve = $this->first($base, '(?<![A-Za-z0-9])(x264|x265|XviD|H[ ._-]?264|H[ ._-]?265|HEVC|AV1)(?![A-Za-z0-9])');

        return preg_replace('/[ ._-]/', '', $trouve) ?? $trouve;
    }
}
