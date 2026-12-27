<?php

declare(strict_types=1);

use AtlasTorrent\Core\Env;

/**
 * Réglages fonctionnels du site : pagination, politique Hit & Run, thème,
 * limites d'envoi. Tout ce qui se règle sans toucher au code.
 */
return [
    'pagination' => [
        'torrents' => 25,
        // Vitrines de l'accueil : assez pour remplir la grille, assez peu
        // pour que la page reste un aperçu et non un second catalogue.
        'home' => 9,
        'forum_topics' => 30,
        'forum_posts' => 20,
        'users' => 30,
        'messages' => 25,
        'rankings' => 15,
        'staff' => 25,
        'announcements' => 15,
        'hit_and_runs' => 15,
        // Files de modération et boutique. Elles étaient lues depuis le code
        // avec une valeur de repli, donc absentes de ce fichier : personne ne
        // pouvait les régler sans modifier un service.
        'reports' => 25,
        'comments' => 30,
        'donations' => 20,
    ],

    'uploads' => [
        // Réencodés en WebP par ImageOptimizer : le fichier envoyé n'est jamais
        // servi tel quel.
        'avatar' => [
            'max_bytes' => 2 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            'max_dimension' => 256,
            'quality' => 85,
        ],
        'banner' => [
            'max_bytes' => 5 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 80,
        ],
        // Captures d'écran des torrents, réencodées en WebP comme le reste :
        // le fichier envoyé n'est jamais servi tel quel.
        'screens' => [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 82,
            'max_per_torrent' => 8,
        ],
        'torrent' => ['max_bytes' => 1024 * 1024, 'mimes' => ['application/x-bittorrent']],
        // Images du forum : toujours réencodées en WebP par ImageOptimizer.
        'forum' => [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 80,
            'cleanup_orphan_days' => 1,
        ],
        // Images des messages privés : même pipeline que le forum.
        'messages' => [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 80,
            'cleanup_orphan_days' => 1,
        ],
        // Images du chat global des membres : même pipeline WebP, dossier dédié.
        // Les images partent avec leur message (rétention du chat).
        'chat' => [
            'max_bytes' => 5 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'max_dimension' => 1280,
            'quality' => 80,
        ],
        // Images du chat staff : même pipeline WebP, dossier dédié.
        // Rétention maximale 14 jours — messages ET images supprimés.
        'staff-chat' => [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 82,
            'retention_days' => 14,
        ],
    ],

    'forum' => [
        // Points de réputation qu'un même membre peut accorder à un autre sur
        // 24 heures glissantes. Empêche un binôme de se gonfler mutuellement
        // (ANTI_ABUSE.md). 0 désactive le plafond.
        'reputation_daily_allowance' => 10,
    ],

    // Politique Hit & Run (H&R). La télémétrie (seed réel) est mesurée par le
    // tracker et relue via l'API interne — voir TRACKER_ENGINE.md.
    'hr' => [
        // Temps de seed exigé après un téléchargement privé, en secondes.
        'seedtime_seconds' => 259200, // 72 h
        // Délai accordé pour atteindre ce seed, en jours.
        'grace_days' => 7,
        // Fréquence d'évaluation des H&R en attente, en minutes (tâche cron).
        'evaluate_minutes' => 360, // 6 h
        // Rappel envoyé au membre quand l'échéance d'un H&R en cours tombe dans
        // ce nombre d'heures. Une passe toutes les 6 h : le rappel part donc
        // entre 24 h et 18 h avant l'échéance.
        'reminder_hours' => 24,
        // Un téléchargement gratuit ne crée pas d'obligation : torrent marqué
        // freeleech, freeleech global en vigueur ou freeleech personnel du
        // membre. Exiger du seed sur ce que le site offre est un faux positif.
        'skip_on_freeleech' => true,
        // Part du torrent à avoir réellement téléchargée pour que l'obligation
        // existe, en pourcentage. En dessous, c'est un téléchargement abandonné
        // ou un simple essai : levée sans sanction à l'échéance. 0 : le moindre
        // octet suffit (ancien comportement).
        'min_download_percent' => 5,

        // Sanction automatique à l'expiration (ANTI_ABUSE.md) : le nombre
        // d'infractions du membre (H&R expirés non levés) fixe le niveau.
        //   1re  → rappel (1)
        //   2e   → avertissement (2)
        //   3e   → avertissement sévère (3)
        //   à partir de `restriction_from` → restriction du compte (4).
        'sanctions' => [
            // Seuil d'infractions à partir duquel la sanction devient une
            // restriction du compte.
            'restriction_from' => 4,
            // Niveau de restriction posé sur le compte (users.restriction_level,
            // 1 = surveillance — ANTI_ABUSE.md).
            'restriction_level' => 1,
            // Escalade : nombre d'infractions → niveau de restriction posé.
            // Le niveau 3 bloque le téléchargement (site et tracker).
            'restriction_steps' => [4 => 1, 5 => 2, 6 => 3],
            // Fenêtre glissante (en jours) sur laquelle les infractions comptent
            // pour l'escalade. Une infraction plus ancienne que ce délai ne
            // pèse plus dans le décompte : un manquement isolé d'il y a
            // plusieurs années ne doit pas peser autant qu'une récidive
            // récente — sans quoi un compte assaini depuis longtemps
            // basculerait en restriction sur un incident ancien déjà purgé
            // de fait par le comportement qui a suivi.
            'decay_days' => 14,
        ],

        // Sursis unique à l'échéance : un membre qui a réellement engagé du
        // seed (au moins `progress_percent` du temps requis) mais n'a pas
        // atteint le seuil à temps peut avoir une connexion instable — les
        // annonces manquées au tracker ne comptent pas comme du seed
        // (ANTI_ABUSE.md), donc son temps réel peut être sous-évalué. Il
        // gagne `progress_grace_days` de plus, une seule fois par obligation,
        // avant toute sanction.
        'progress_grace_days' => 3,
        'progress_percent' => 50,
    ],

    'theme' => [
        'default' => 'dark',
        'available' => ['dark', 'light'],
    ],

];
