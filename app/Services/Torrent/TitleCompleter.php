<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Services\Migration\LegacyCodecTags;

/**
 * Ajoute à un titre vidéo la langue, la source et les codecs que la fiche connaît déjà.
 *
 *   Titre.Numéro.Langue.Résolution.Plateforme.Source.Profondeur.Audio.Codec-GROUPE
 *
 * Le titre n'est jamais réécrit : on y glisse seulement des étiquettes, à leur
 * place dans la convention, et tout ce qui y figurait reste, dans le même
 * ordre. Le résultat n'est rendu que si le contrôle de nommage ne signale plus
 * ce qu'on voulait ajouter. En cas de doute (plusieurs valeurs contradictoires
 * dans la fiche, résolution introuvable, titre écrit avec des espaces), rien
 * n'est ajouté : mieux vaut un titre incomplet qu'une étiquette fausse.
 *
 * Les codecs (audio commun puis vidéo, `LegacyCodecTags`) se glissent en fin de
 * titre, juste avant le `-GROUPE`, et seulement quand le titre n'en nomme aucun.
 */
final class TitleCompleter
{
    /** Valeurs de la fiche (groupe « Langue audio ») et étiquette de nommage. */
    private const LANGUAGES = [
        'VFF (France)' => 'VFF',
        'VFQ (Québec)' => 'VFQ',
        'VO' => 'VO',
        'VOSTFR' => 'VOSTFR',
        'MULTi' => 'MULTi',
    ];

    /** Valeurs de la fiche (groupe « Source ») dont l'étiquette ne perd rien. */
    private const SOURCES = [
        'WEB-DL' => 'WEB-DL',
        'WEBRip' => 'WEBRip',
        'WEB (non précisé)' => 'WEB',
        'BluRay' => 'BluRay',
        'BDRip' => 'BDRip',
        'HDTV' => 'HDTV',
        'DVDRip' => 'DVDRip',
    ];

    private const RESOLUTION = '/(?<![A-Za-z0-9])(?:480|576|720|1080|2160|4320)[pi](?![A-Za-z0-9])/i';
    private const PLATFORM = '/^\.(?:NF|AMZN|DSNP|HMAX|ATVP|CR)(?=[.\-]|$)/i';

    /**
     * @param list<string> $languages Valeurs « Langue audio » de la fiche.
     * @param list<string> $sources Valeurs « Source » de la fiche.
     * @param list<string> $videoCodecs Slugs « Codec vidéo » de la fiche.
     * @param list<string> $audioCodecs Slugs « Codec audio » de la fiche.
     * @return string|null Le titre complété, ou null s'il n'y a rien à ajouter sans risque.
     */
    public function complete(
        string $title,
        array $languages,
        array $sources,
        array $videoCodecs = [],
        array $audioCodecs = [],
    ): ?string {
        $title = trim($title);

        if ($title === '' || str_contains($title, ' ')) {
            return null;
        }

        $manque = TitleConventionChecker::missing($title);
        $langue = in_array('langue', $manque, true) ? $this->languageTag($languages) : null;
        $source = in_array('source', $manque, true) ? $this->sourceTag($sources) : null;

        $codecs = LegacyCodecTags::named($title) ? [] : LegacyCodecTags::tokens($videoCodecs, $audioCodecs);

        if ($langue === null && $source === null && $codecs === []) {
            return null;
        }

        $resolution = [];

        if (preg_match(self::RESOLUTION, $title, $resolution, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $debut = (int) $resolution[0][1];

        if ($debut === 0 || $title[$debut - 1] !== '.') {
            return null;
        }

        $complet = $title;

        // La source d'abord : elle vient après la résolution, donc sans
        // déplacer la position de la langue, qui la précède.
        if ($source !== null) {
            $fin = $debut + strlen($resolution[0][0]);
            $plateforme = [];

            if (preg_match(self::PLATFORM, substr($complet, $fin), $plateforme) === 1) {
                $fin += strlen($plateforme[0]);
            }

            $suite = $complet[$fin] ?? '';

            if ($suite !== '' && $suite !== '.' && $suite !== '-') {
                return null;
            }

            $complet = substr($complet, 0, $fin) . '.' . $source . substr($complet, $fin);
        }

        if ($langue !== null) {
            $complet = substr($complet, 0, $debut) . $langue . '.' . substr($complet, $debut);
        }

        if ($codecs !== []) {
            [$tete, $groupe] = $this->splitGroup($complet);
            $complet = $tete . '.' . implode('.', $codecs) . $groupe;
        }

        return $this->aboutit($complet, $langue !== null, $source !== null) ? $complet : null;
    }

    /**
     * Sépare le `-GROUPE` final du reste. « WEB-DL » et « DTS-HD » ne sont pas
     * des groupes : leur tiret fait partie d'une étiquette.
     *
     * @return array{0: string, 1: string} Le titre sans groupe, puis le groupe avec son tiret (ou '').
     */
    private function splitGroup(string $title): array
    {
        $morceaux = [];

        if (preg_match('/^(.*)(-[A-Za-z0-9]+)$/', $title, $morceaux) !== 1) {
            return [$title, ''];
        }

        $dernier = substr($morceaux[1], (int) strrpos($morceaux[1], '.') + 1);

        if (in_array(strtoupper($dernier . $morceaux[2]), ['WEB-DL', 'DTS-HD', 'DTS-X', 'DTS-ES', 'DD-EX'], true)) {
            return [$title, ''];
        }

        return [$morceaux[1], $morceaux[2]];
    }

    /** Le contrôle de nommage ne reproche-t-il plus ce qu'on vient d'ajouter ? */
    private function aboutit(string $titre, bool $langue, bool $source): bool
    {
        if (mb_strlen($titre) > 255) {
            return false;
        }

        $reste = TitleConventionChecker::missing($titre);

        return !($langue && in_array('langue', $reste, true))
            && !($source && in_array('source', $reste, true));
    }

    /** @param list<string> $noms */
    private function languageTag(array $noms): ?string
    {
        $etiquettes = [];

        foreach ($noms as $nom) {
            if (!isset(self::LANGUAGES[$nom])) {
                return null;
            }

            $etiquettes[self::LANGUAGES[$nom]] = true;
        }

        $etiquettes = array_keys($etiquettes);

        if (count($etiquettes) === 1) {
            return $etiquettes[0];
        }

        if (count($etiquettes) === 2 && in_array('MULTi', $etiquettes, true)) {
            $autre = $etiquettes[0] === 'MULTi' ? $etiquettes[1] : $etiquettes[0];

            return in_array($autre, ['VFF', 'VFQ'], true) ? 'MULTi.' . $autre : null;
        }

        return null;
    }

    /** @param list<string> $noms */
    private function sourceTag(array $noms): ?string
    {
        return count($noms) === 1 ? (self::SOURCES[$noms[0]] ?? null) : null;
    }
}
