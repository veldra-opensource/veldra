<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Correspondances entre le catalogue de l'ancien site et celui de Veldra.
 *
 * Reprises de l'outil de migration d'origine, à l'identique : catégories de
 * l'ancien site vers les slugs de catégorie Veldra, genres TMDB vers les slugs
 * du groupe d'attributs « genre ».
 */
final class LegacyCatalogMap
{
    /** Catégorie de l'ancien site => slug de catégorie Veldra. */
    private const CATEGORIES = [
        1 => 'films',       // Film/Vidéo
        2 => 'musique',     // Audio/Musique
        3 => 'jeux-video',  // Jeux vidéo
        4 => 'logiciels',   // Logiciels
        5 => 'livres-bd',   // eBooks
        6 => 'series',      // Séries
        7 => 'series',      // Anime (affiné par la sous-catégorie)
        8 => 'films',       // Documentaires
        9 => 'xxx',         // XXX
        10 => 'autres',     // Autres
    ];

    /** Sous-catégories « Film » et « Films » de l'Anime : des films d'animation. */
    private const ANIME_FILMS = [16, 52];

    private const GENRES = [
        'Action' => 'action',
        'Animation' => 'animation',
        'Aventure' => 'aventure',
        'Adventure' => 'aventure',
        'Biopic' => 'biopic',
        'Comédie' => 'comedie',
        'Comedy' => 'comedie',
        'Familial' => 'comedie',
        'Family' => 'comedie',
        'Documentaire' => 'documentaire',
        'Documentary' => 'documentaire',
        'News' => 'documentaire',
        'Reality' => 'documentaire',
        'Talk' => 'documentaire',
        'Drame' => 'drame',
        'Drama' => 'drame',
        'Épouvante / Horreur' => 'epouvante-horreur',
        'Horreur' => 'epouvante-horreur',
        'Horror' => 'epouvante-horreur',
        'Fantastique' => 'fantastique',
        'Fantasy' => 'fantastique',
        'Guerre' => 'guerre',
        'War' => 'guerre',
        'Historique' => 'historique',
        'Histoire' => 'historique',
        'History' => 'historique',
        'Musical' => 'musical',
        'Musique' => 'musical',
        'Music' => 'musical',
        'Policier' => 'policier',
        'Crime' => 'policier',
        'Romance' => 'romance',
        'Science-fiction' => 'science-fiction',
        'Science-Fiction' => 'science-fiction',
        'Science Fiction' => 'science-fiction',
        'Thriller' => 'thriller',
        'Mystère' => 'thriller',
        'Mystery' => 'thriller',
        'Western' => 'western',
        'Téléfilm' => 'comedie',
        'TV Movie' => 'comedie',
        'XXX' => 'xxx',
    ];

    public static function categorySlug(int $category, int $subCategory = 0): string
    {
        if ($category === 7) {
            return in_array($subCategory, self::ANIME_FILMS, true) ? 'films' : 'series';
        }

        return self::CATEGORIES[$category] ?? 'autres';
    }

    public static function genreSlug(string $genre): ?string
    {
        return self::GENRES[trim($genre)] ?? null;
    }

    /**
     * Titre de release propre : tags de site retirés en tête
     * (« [.Torrent911.ps.] »…), espaces remplacés par des points.
     */
    public static function releaseTitle(string $name): string
    {
        $name = (string) preg_replace('#^(\[[^\]]*\]\.?)+#', '', trim($name));

        return str_replace(' ', '.', trim($name));
    }
}
