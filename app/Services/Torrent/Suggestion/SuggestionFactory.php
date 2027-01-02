<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent\Suggestion;

/**
 * Fabrique et formate une correspondance (forme commune à toutes les sources) :
 * libellés, catégorie du site, genres traduits, chemins d'image, textes courts.
 */
final class SuggestionFactory
{
    /** Libellé affiché de chaque type d'œuvre. */
    public const KINDS = [
        'movie' => 'Film',
        'tv' => 'Série',
        'music' => 'Musique',
        'book' => 'Livre',
        'software' => 'Logiciel',
        'game' => 'Jeu vidéo',
    ];

    /** Catégorie du site correspondant à chaque type d'œuvre. */
    public const CATEGORY_SLUGS = [
        'movie' => 'films',
        'tv' => 'series',
        'music' => 'musique',
        'book' => 'livres-bd',
        'software' => 'logiciels',
        'game' => 'jeux-video',
    ];

    /**
     * Genre TMDB (identifiant stable) → libellé du classement du site.
     *
     * TMDB partage le même espace d'identifiants entre films et séries ; les
     * genres sans équivalent dans le classement du site (Famille, Mystère,
     * Téléfilm…) sont simplement omis, et le JavaScript ne cochera que ce qui
     * existe vraiment dans le panneau.
     */
    public const GENRES = [
        28 => 'Action',
        12 => 'Aventure',
        16 => 'Animation',
        35 => 'Comédie',
        80 => 'Policier',
        99 => 'Documentaire',
        18 => 'Drame',
        14 => 'Fantastique',
        36 => 'Historique',
        27 => 'Épouvante / Horreur',
        10402 => 'Musical',
        10749 => 'Romance',
        878 => 'Science-fiction',
        53 => 'Thriller',
        10752 => 'Guerre',
        37 => 'Western',
        10759 => 'Action',
        10765 => 'Science-fiction',
        10764 => 'Téléréalité',
    ];

    /** CDN des images TMDB : seule provenance acceptée pour les affiches. */
    private const IMAGE_HOST = 'https://image.tmdb.org/t/p/';

    /**
     * @return array<string, mixed>
     */
    public function make(
        string $kind,
        string $title,
        ?int $year,
        string $summary,
        string $source,
        string $subtitle = '',
        array $genres = [],
        ?string $poster = null,
        ?string $backdrop = null,
        ?int $tmdbId = null,
        ?string $imdbId = null,
        ?int $tvdbId = null,
        ?string $musicbrainzId = null,
    ): array {
        return [
            'kind' => $kind,
            'kind_label' => self::KINDS[$kind] ?? $kind,
            'title' => $title,
            'subtitle' => $this->subtitle($subtitle, $year),
            'year' => $year,
            'summary' => $summary,
            'source' => $source,
            'category_slug' => self::CATEGORY_SLUGS[$kind] ?? '',
            'genres' => $genres,
            'poster' => $poster,
            'backdrop' => $backdrop,
            'tmdb_id' => $tmdbId,
            'imdb_id' => $imdbId,
            'tvdb_id' => $tvdbId,
            'musicbrainz_id' => $musicbrainzId,
        ];
    }

    /**
     * Pochette d'album iTunes en grand format, ou null si l'adresse n'a pas la
     * forme attendue : seul le CDN d'Apple, en HTTPS, avec un chemin d'image
     * classique, est accepté (le serveur télécharge ensuite cette adresse).
     */
    public function itunesArtwork(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }

        $grande = preg_replace('#/\d+x\d+bb\.jpg$#', '/600x600bb.jpg', $url) ?? $url;

        return preg_match('#^https://is\d-ssl\.mzstatic\.com/image/thumb/[A-Za-z0-9/._-]+/600x600bb\.jpg$#', $grande) === 1
            ? $grande
            : null;
    }

    /** Un identifiant MusicBrainz est un UUID : rien d'autre n'entre dans un lien. */
    public static function isMusicBrainzId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1;
    }

    /**
     * Chemin d'image TMDB, si tant est qu'il ressemble à un chemin d'image.
     *
     * Le chemin seul circule dans le JSON — pas l'URL complète : la page ne
     * touche jamais le CDN directement, et le serveur, seul, sait le joindre.
     */
    public function imagePath(mixed $path, string $size): ?string
    {
        if (!is_string($path) || !preg_match('/^\/[a-zA-Z0-9_-]+\.[a-z0-9]+$/i', $path)) {
            return null;
        }

        return self::IMAGE_HOST . $size . $path;
    }

    /**
     * Traduit les identifiants de genre TMDB en libellés du classement du site.
     *
     * @return list<string>
     */
    public function genresOf(mixed $ids): array
    {
        $genres = [];

        foreach (is_array($ids) ? $ids : [] as $id) {
            $libelle = self::GENRES[(int) $id] ?? null;

            if ($libelle !== null && !in_array($libelle, $genres, true)) {
                $genres[] = $libelle;
            }
        }

        return $genres;
    }

    /**
     * Une ligne « 2009 · Auteur » quand on a les deux, l'un des deux sinon.
     */
    public function subtitle(string $subtitle, ?int $year): string
    {
        $parts = array_values(array_filter([$subtitle, $year !== null ? (string) $year : '']));

        return implode(' · ', $parts);
    }

    /**
     * L'année d'une date « 2009-12-18 », ou null si ce n'est pas une date.
     */
    public function yearOf(string $date): ?int
    {
        $year = substr($date, 0, 4);

        return ctype_digit($year) && strlen($year) === 4 ? (int) $year : null;
    }

    /**
     * Raccourcit un texte sans couper un mot, borne affichage et API.
     */
    public function shorten(string $text, int $max = 600): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) <= $max ? $text : mb_substr($text, 0, $max - 1) . '…';
    }

    /**
     * Extrait la liste de résultats d'une réponse externe.
     *
     * @param array<string, mixed>|null $response
     * @return list<array<string, mixed>>
     */
    public function results(?array $response, string $key): array
    {
        $rows = is_array($response) ? ($response[$key] ?? []) : [];

        return array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row)));
    }
}
