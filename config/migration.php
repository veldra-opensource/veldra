<?php

declare(strict_types=1);

use AtlasTorrent\Core\Env;

/**
 * Reprise des fiches « à compléter » de l'ancien site (Les Rescapés de YGG).
 *
 * L'identification de l'ancien compte, la création ou le rattachement du
 * compte Veldra et la migration initiale se font sur le serveur de migration :
 * ce site ne fait que reprendre les fiches que le membre doit compléter.
 */
return [
    // Adresse HTTPS publique de la page de migration (serveur dédié). Le lien
    // « Migrer mon ancien compte » n'apparaît sous le formulaire de connexion
    // que si elle est renseignée et valide ; vide, il disparaît.
    'public_url' => (string) Env::get('MIGRATION_PUBLIC_URL', ''),

    // Page « À compléter » : introuvable tant que ce réglage est faux.
    'deferred_enabled' => filter_var(Env::get('MIGRATION_DEFERRED_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Réservée aux administrateurs (contrôle côté serveur) tant que ce réglage
    // n'est pas explicitement faux. Une valeur illisible garde la page
    // réservée : on n'ouvre la page aux membres que par un « false » ou « 0 »
    // écrit tel quel.
    'deferred_admin_only' => !in_array(strtolower(trim((string) Env::get('MIGRATION_DEFERRED_ADMIN_ONLY', true))), ['0', 'false', 'no', 'off', ''], true),

    // Fichiers .torrent et images gardés de l'ancien site. Une fiche dont le
    // fichier n'y figure pas n'est jamais reprise.
    'torrents_path' => Env::get('LEGACY_TORRENTS_PATH', ''),
    'images_path' => Env::get('LEGACY_IMAGES_PATH', ''),

    // Fiches traitées par appel : assez peu pour que chaque requête reste
    // courte (TMDB, images, tracker).
    'batch_size' => (int) Env::get('LEGACY_MIGRATION_BATCH', 3),
];
