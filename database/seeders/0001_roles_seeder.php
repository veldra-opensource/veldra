<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;

/**
 * Rôles définis par DATABASE.md.
 *
 * `priority` porte la hiérarchie : un rôle ne peut agir que sur des rôles de
 * priorité strictement inférieure. Les paliers sont espacés pour laisser place
 * à des rôles intermédiaires sans renuméroter l'existant.
 *
 * `is_system` marque les rôles dont la suppression casserait l'application.
 *
 * Idempotent : relancer le seeder met à jour les libellés sans dupliquer ni
 * écraser les personnalisations de priorité faites en administration.
 */
return static function (Connection $connection): int {
    $roles = [
        // nom, libellé, priorité, niveau, staff, système, couleur
        ['visitor', 'Visiteur', 0, 0, 0, 1, '#6e7681'],
        ['newcomer', 'Nouveau membre', 50, 1, 0, 1, '#8b949e'],
        ['member', 'Membre', 100, 2, 0, 1, '#58a6ff'],
        ['confirmed', 'Membre confirmé', 150, 3, 0, 0, '#39c5cf'],
        ['power_user', 'Power User', 200, 4, 0, 0, '#00d2b8'],
        ['uploader', 'Uploader', 300, 5, 0, 0, '#3fb950'],
        ['super_uploader', 'Super Uploader', 350, 6, 0, 0, '#2ea043'],

        // Rôles d'animation et de modération
        ['animator', 'Animateur', 400, 7, 1, 0, '#d29922'],
        ['support', 'Support', 450, 7, 1, 0, '#e3b341'],
        ['forum_moderator', 'Modérateur Forum', 600, 8, 1, 0, '#db6d28'],
        ['torrent_moderator', 'Modérateur Torrent', 600, 8, 1, 0, '#f0883e'],
        ['global_moderator', 'Modérateur Global', 700, 9, 1, 0, '#f85149'],

        // Rôles techniques et administratifs
        ['developer', 'Développeur', 800, 10, 1, 0, '#a371f7'],
        ['administrator', 'Administrateur', 900, 11, 1, 1, '#bc8cff'],
        ['head_administrator', 'Administrateur Principal', 950, 12, 1, 1, '#d2a8ff'],
        ['owner', 'Propriétaire', 1000, 13, 1, 1, '#ffd700'],

        // Rôles spéciaux, cumulables avec un rôle principal. Priorité nulle :
        // ils accordent des avantages, jamais de pouvoir hiérarchique.
        ['vip', 'VIP', 0, 0, 0, 0, '#ff7b72'],
        ['donator', 'Donateur', 0, 0, 0, 0, '#ffa657'],

        // Statuts restrictifs. ANTI_ABUSE.md interdit le bannissement définitif :
        // ces rôles correspondent à des restrictions réversibles, pas à une
        // suppression de compte.
        ['suspended', 'Compte suspendu', 0, 0, 0, 1, '#8b949e'],
        ['restricted', 'Compte limité', 0, 0, 0, 1, '#6e7681'],
    ];

    $descriptions = [
        'visitor' => 'Utilisateur non connecté. Aucun accès au contenu privé.',
        'newcomer' => 'Compte récemment créé, aux permissions limitées.',
        'member' => 'Utilisateur validé disposant des fonctions courantes.',
        'confirmed' => 'Membre avec ancienneté ou activité suffisante.',
        'power_user' => 'Utilisateur expérimenté au bon ratio et à la bonne réputation.',
        'uploader' => 'Utilisateur spécialisé dans l\'ajout de contenu.',
        'super_uploader' => 'Uploader reconnu. Mêmes droits qu\'Uploader, rang supérieur.',
        'animator' => 'Anime la communauté et les événements.',
        'support' => 'Assiste les utilisateurs.',
        'forum_moderator' => 'Modère le forum.',
        'torrent_moderator' => 'Modère le contenu torrent.',
        'global_moderator' => 'Modération complète, hors paramètres système.',
        'developer' => 'Accès technique limité à la maintenance et aux tests.',
        'administrator' => 'Gestion complète du site.',
        'head_administrator' => 'Responsable du système et des administrateurs.',
        'owner' => 'Rôle ultime. Doit rester unique.',
        'vip' => 'Récompense communautaire. Avantages cosmétiques.',
        'donator' => 'Reconnaissance. N\'accorde aucun avantage injuste.',
        'suspended' => 'Restriction temporaire. Le compte est conservé.',
        'restricted' => 'Compte limité en attente de réhabilitation.',
    ];

    $count = 0;

    foreach ($roles as [$name, $label, $priority, $level, $staff, $system, $color]) {
        $connection->execute(
            'INSERT INTO `roles`
                (`name`, `display_name`, `description`, `color`, `priority`, `level`, `is_staff`, `is_system`)
             VALUES (:name, :label, :description, :color, :priority, :level, :staff, :system)
             ON DUPLICATE KEY UPDATE
                `display_name` = VALUES(`display_name`),
                `description` = VALUES(`description`),
                `color` = VALUES(`color`),
                `is_staff` = VALUES(`is_staff`),
                `is_system` = VALUES(`is_system`)',
            [
                'name' => $name,
                'label' => $label,
                'description' => $descriptions[$name] ?? null,
                'color' => $color,
                'priority' => $priority,
                'level' => $level,
                'staff' => $staff,
                'system' => $system,
            ],
        );

        ++$count;
    }

    return $count;
};
