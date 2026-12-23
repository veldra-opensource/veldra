<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Devine les attributs d'une fiche de l'ancien site (format, langue, etc.)
 * depuis la catégorie, les fichiers du .torrent et le texte de la fiche.
 */
final class LegacyReleaseAttributes
{
    private const AUDIO = ['mp3', 'm4b', 'm4a', 'ogg', 'opus', 'flac', 'wav', 'aac'];

    /**
     * Attributs devinés depuis la catégorie, les fichiers du torrent et la
     * fiche de l'ancien site. Ne devine que ce qui se lit sans hésiter : le
     * reste est laissé au membre.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $legacy
     * @return array<string, array<int, string>>
     */
    public static function attributesFor(string $categorySlug, array $meta, array $legacy): array
    {
        $detector = new ReleaseAttributeDetector();
        $title = (string) ($legacy['name'] ?? '');
        $grouped = $detector->detect((string) ($meta['name'] ?? $title));

        if ($categorySlug !== 'livres-bd') {
            $legacyTags = (string) ($legacy['video_quality'] ?? '') . ' ' . (string) ($legacy['audio_language'] ?? '');
            $reusable = array_fill_keys(['resolution', 'source', 'langue-audio'], true);
            $grouped += array_intersect_key($detector->detect($legacyTags), $reusable);
            $grouped += array_intersect_key($detector->detect($title), $reusable);
            $videoNames = self::videoNames($meta);

            // Cette source complète les fiches seulement si les vidéos concordent.
            $agreed = null;
            foreach ($videoNames as $name) {
                $tags = array_intersect_key($detector->detect($name), $reusable);
                foreach ($tags as &$values) {
                    sort($values, SORT_STRING);
                }
                unset($values);
                $agreed = $agreed === null ? $tags : array_filter(
                    $agreed,
                    static fn (array $values, string $key): bool => $values === ($tags[$key] ?? null),
                    ARRAY_FILTER_USE_BOTH,
                );
            }
            $grouped += $agreed ?? [];

            // En dernier : la taille mesurée dans le NFO ne remplace jamais ce que
            // le titre ou les fichiers disent déjà, elle comble seulement le vide.
            $nfo = (string) ($legacy['nfo'] ?? '');
            $description = (string) ($legacy['description'] ?? '');
            $measured = MediaInfoReader::resolutionSlug($nfo);
            if ($measured !== null && !isset($grouped['resolution'])) {
                $grouped['resolution'] = [$measured];
            }

            // Même règle pour le codec audio : le rapport MediaInfo ne comble que le vide,
            // et seulement si toutes les pistes sont reconnues.
            $audioCodecs = MediaInfoReader::audioCodecSlugs($nfo);
            if ($audioCodecs !== [] && !isset($grouped['codec-audio'])) {
                $grouped['codec-audio'] = $audioCodecs;
            }

            // Codec vidéo, sous-titres, genres, décennie : seulement ce qui est écrit, et
            // jamais à la place d'une valeur déjà trouvée par le nom de release.
            $grouped += LegacySheetAttributes::attributesFor($categorySlug, $description, $nfo);

            $labelled = LegacyLabelledTags::resolution($description);
            if ($labelled !== null && !isset($grouped['resolution'])) {
                $grouped['resolution'] = [$labelled];
            }

            // La source vient du nom d'origine dans le NFO, ou d'une ligne
            // « Source : … » de la description. Si les deux se contredisent,
            // on ne propose rien : c'est au membre de choisir.
            if (!isset($grouped['source'])) {
                $fromNfo = $detector->detect(implode(' ', MediaInfoReader::releaseNames($nfo)))['source'][0] ?? null;
                $fromText = LegacyLabelledTags::source($description);

                if ($fromNfo !== null && $fromText !== null && $fromNfo !== $fromText) {
                    $fromNfo = $fromText = null;
                }

                $source = $fromNfo ?? $fromText;
                if ($source !== null) {
                    $grouped['source'] = [$source];
                }
            }

            if ($categorySlug === 'series') {
                $split = LegacySeriesSplit::detect($title, (string) ($legacy['episode'] ?? ''), $videoNames);
                if ($split !== null) {
                    $grouped['decoupage'] = [$split['slug']];
                }
            }

            return $grouped;
        }

        // Les fiches archive.org écrivent parfois les accents décomposés
        // (« c » + cédille) : on les recompose avant de chercher des mots.
        $title = self::normalize((string) ($legacy['name'] ?? ''));
        $text = $title . ' ' . self::normalize((string) ($legacy['description'] ?? ''));
        $extension = self::dominantExtension((array) ($meta['files'] ?? []));
        $audio = in_array($extension, self::AUDIO, true) || str_contains($text, 'librivox');

        $format = $audio ? 'mp3-m4b-audio' : self::bookFormat((array) ($meta['files'] ?? []));

        if ($format !== null) {
            $grouped['format'] = [$format];
        }

        $type = match (true) {
            $audio => 'livre-audio',
            (bool) preg_match('/\b(dictionnaire|dictionary|glossary|glossaire|vocabulaire|vocabulary|grammaire|grammar|lexique|tables|manuel|manual|cours|méthode|guide|traité pratique|scolaires?|grammar|exercises|exercices)\b/u', $text) => 'manuel',
            (bool) preg_match('/\b(revue|magazine|journal|bulletin|almanach|annuaire)\b/u', $text) => 'magazine',
            (bool) preg_match('/\b(catalogue|exposition|exhibition|architecture|sculpture|peinture|painting|planches|plates|album|ornement|ornament|artistique|icones|iconographie|porcelaines?|faïences?)\b/u', $text) => 'beau-livre',
            (bool) preg_match('/\b(roman|novel|nouvelles|contes?|tales?|récit|feuilleton|aventures)\b/u', $text) => 'roman',
            (bool) preg_match('/\b(histoire|history|étude|study|essai|essay|traité|treatise|mémoires?|biograph\w*|index|recherches|considérations|discours|leçons|lectures|archives|inventaire|documents|lettres|letters|origines?|prophéties|spirituel\w*|geometry|géométrie)\b/u', $text) => 'essai',
            default => null,
        };

        if ($type !== null) {
            $grouped['type'] = [$type];
        }

        $language = self::language($text) ?? self::titleLanguage($title);

        if ($language !== null) {
            $grouped['langue'] = [$language];
        }

        if (!$audio && preg_match('/(\d{2}[a-z]{4}(uoft|goog|rich|unse|holy))|bub_gb_|cihm_|gri_|archive\.org/u', $text) === 1) {
            $grouped['qualite'] = ['scan-standard'];
        }

        return $grouped;
    }

    /**
     * Remarque quand la résolution de la fiche n'est pas celle mesurée dans le NFO.
     *
     * Un NFO de lot peut ne décrire qu'une vidéo : c'est un signal à vérifier,
     * pas une certitude. Rien n'est corrigé.
     *
     * @param array<string, array<int, string>> $grouped
     */
    public static function resolutionNote(array $grouped, ?string $measured): ?string
    {
        $retained = $grouped['resolution'] ?? [];

        if ($measured === null || count($retained) !== 1 || $retained[0] === $measured) {
            return null;
        }

        $labels = ['4k-2160p' => '4K / 2160p', 'sd' => 'SD'];
        $label = static fn (string $slug): string => $labels[$slug] ?? $slug;

        return sprintf(
            'Résolution de la fiche : %s ; mesurée dans le NFO : %s. Vérifiez laquelle est la bonne.',
            $label($retained[0]),
            $label($measured),
        );
    }

    /**
     * Remarques à afficher sur la fiche : ce qui a été proposé sans preuve et que
     * le membre doit vérifier.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $legacy
     * @return array<int, string>
     */
    public static function notesFor(string $categorySlug, array $meta, array $legacy): array
    {
        if ($categorySlug !== 'series') {
            return [];
        }

        $split = LegacySeriesSplit::detect((string) ($legacy['name'] ?? ''), (string) ($legacy['episode'] ?? ''), self::videoNames($meta));

        return $split !== null && $split['proposed']
            ? ['Découpage proposé d\'après les fichiers : vérifiez qu\'il ne manque aucun épisode de la saison.']
            : [];
    }

    /**
     * Fichiers vidéo du torrent, sans sample ni trailer.
     *
     * @param array<string, mixed> $meta
     * @return array<int, string>
     */
    private static function videoNames(array $meta): array
    {
        $names = [];
        $all = [];

        foreach ((array) ($meta['files'] ?? []) as $file) {
            $name = basename((string) ($file['path'] ?? ''));
            if (preg_match('/\.(?:mkv|mp4|avi|m4v|mov|wmv|ts|m2ts|webm)$/i', $name) !== 1) {
                continue;
            }

            $all[] = $name;

            if (preg_match('/(?:^|[ ._-])(?:sample|trailer)(?:[ ._-]|$)/i', $name) !== 1) {
                $names[] = $name;
            }
        }

        // Si « sample » ou « trailer » écarte tous les fichiers, c'est que le mot
        // est dans le nom de la série (Trailer Park Boys) : on les garde.
        return $names === [] ? $all : $names;
    }

    /**
     * Format du livre d'après ses fichiers. Un dépôt archive.org contient le
     * même livre sous plusieurs formats (PDF, EPUB, DjVu) à côté des scans
     * bruts : on retient le format de lecture le plus courant présent, pas
     * l'archive la plus lourde.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private static function bookFormat(array $files): ?string
    {
        $present = [];

        foreach ($files as $file) {
            $present[strtolower(pathinfo((string) ($file['path'] ?? $file['name'] ?? ''), PATHINFO_EXTENSION))] = true;
        }

        foreach (['pdf' => 'pdf', 'epub' => 'epub', 'djvu' => 'djvu', 'cbz' => 'cbz-cbr', 'cbr' => 'cbz-cbr', 'mobi' => 'mobi-azw3', 'azw3' => 'mobi-azw3'] as $extension => $format) {
            if (isset($present[$extension])) {
                return $format;
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $files */
    private static function dominantExtension(array $files): ?string
    {
        $sizes = [];

        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? $file['name'] ?? '');
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if ($extension === '' || in_array($extension, ['xml', 'txt', 'jpg', 'png', 'gif', 'sqlite', 'torrent', 'json', 'html'], true)) {
                continue;
            }

            $sizes[$extension] = ($sizes[$extension] ?? 0) + (int) ($file['size'] ?? $file['length'] ?? 0);
        }

        if ($sizes === []) {
            return null;
        }

        arsort($sizes);

        return (string) array_key_first($sizes);
    }

    /**
     * Langue du livre : dite par la fiche (« Read in French », « en
     * français »), ou bilingue pour un dictionnaire entre deux langues.
     */
    private static function language(string $text): ?string
    {
        $languages = '(français|francais|french|anglais|english|arabe|arabic|wolof|kabyle|bambara|basque|sanskrit|espagnol|spanish|allemand|german|latin)';

        if (preg_match('/' . $languages . '\s*[-–]\s*' . $languages . '/u', $text) === 1
            || preg_match('/\b(english|anglais|arabic|arabe)\b.*\b(french|français)\b|\b(french|français)\b.*\b(english|anglais|arabic|arabe)\b/u', $text) === 1
                && preg_match('/\b(dictionnaire|dictionary|glossary|vocabulary)\b/u', $text) === 1) {
            return 'multilingue';
        }

        if (preg_match('/\b(in french|en français|read in french|lus? pour librivox|enregistrée? pour librivox|enregistrée? en français)\b/u', $text) === 1) {
            return 'francais';
        }

        if (preg_match('/\b(in english|read in english|librivox recording of)\b/u', $text) === 1
            && preg_match('/\bfrench\b/u', $text) !== 1) {
            return 'anglais';
        }

        // Sinon, les mots les plus courants de chaque langue tranchent.
        $french = preg_match_all('/\b(le|la|les|des|du|et|un|une|dans|pour|par|sur|est|qui|que|nous|chaque|au|aux|ce|cette|son|sa|ses|il|elle|sont|pas)\b/u', $text)
            + preg_match_all("/\\bl'|\\bd'/u", $text);
        $english = preg_match_all('/\b(the|and|of|for|with|by|from|in)\b/u', $text);

        if ($french >= 3 && $french > $english * 1.5) {
            return 'francais';
        }

        if ($english >= 3 && $english > $french * 2) {
            return 'anglais';
        }

        return null;
    }

    /**
     * Langue devinée du seul titre, quand la fiche ne dit rien : un titre qui
     * porte des mots français et aucun mot anglais est en français.
     */
    private static function titleLanguage(string $title): ?string
    {
        $french = preg_match_all("/\\b(?:(?:le|la|les|des|du|et|un|une|de|sur|pour)\\b|[ld]')/u", $title);
        $english = preg_match_all('/\b(the|and|of|for|with|a|an|to)\b/u', $title);

        return match (true) {
            $french > 0 && $english === 0 => 'francais',
            $english > 0 && $french === 0 => 'anglais',
            default => null,
        };
    }

    private static function normalize(string $value): string
    {
        $value = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($value, \Normalizer::FORM_C) : $value;

        return mb_strtolower($value);
    }
}
