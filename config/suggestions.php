<?php

declare(strict_types=1);

use AtlasTorrent\Core\Env;

/**
 * Suggestions de correspondance à la publication (TMDB et replis) : activation,
 * plafonds de résultats et limitation de débit.
 */
return [
    // Correspondances proposées à la publication (TMDB, TVMaze, Open Library,
    // iTunes). Le titre déposé est envoyé à un service externe : la page
    // l'annonce, et rien de la requête n'est journalisé (Zero Log). Cette clé
    // coupe le service globalement, si le choix du site devait changer.
    'enabled' => true,

    // Nombre de résultats par source, et longueur maximale de la requête.
    'max_results' => 10,
    'max_query_chars' => 120,

    // Garde-fou par session et par heure : un membre ne doit pas pouvoir se
    // servir de la page pour sonder les API tierces (ANTI_ABUSE.md). Les
    // affiches ajoutées aux captures comptent dans la même fenêtre, à part ;
    // les miniatures d'aperçu des cartes ont leur propre quota, plus élevé
    // car elles sont petites et éphémères (jusqu'à cinq par recherche).
    'rate_limit_per_hour' => 20,
    'max_images_per_hour' => 12,
    'max_thumbnails_per_hour' => 60,

    // Clé gratuite de themoviedb.org (films et séries, pochettes comprises).
    // Sans clé, le service retombe sur TVMaze (séries) et iTunes (films).
    'tmdb' => [
        'api_key' => Env::get('TMDB_API_KEY', ''),
    ],

    // Fiche TMDB demandée par la publication API (`tmdb_lookup=1`). Le serveur
    // interroge TMDB avec la clé ci-dessus, jamais transmise au client.
    // Quota par compte et par heure, plafond global d'appels réels par minute
    // (la clé est partagée), et durée de cache des réponses.
    'api' => [
        'lookups_per_hour' => max(1, (int) Env::get('API_TMDB_LOOKUPS_PER_HOUR', 300)),
        'calls_per_minute' => max(1, (int) Env::get('API_TMDB_CALLS_PER_MINUTE', 120)),
        'cache_ttl' => 86400,
    ],
];
