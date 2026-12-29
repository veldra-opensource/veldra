<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;

/**
 * Paramètres modifiables depuis l'administration.
 *
 * Ne double jamais config/ : ce qui relève du déploiement (identifiants,
 * chemins, clés) reste dans .env et n'a rien à faire en base.
 */
return static function (Connection $connection): int {
    $settings = [
        // clé, valeur, type, groupe, public, description
        ['site.name', 'Veldra', 'string', 'identite', 1, 'Nom affiché du site'],
        ['site.tagline', 'Tracker privé nouvelle génération', 'string', 'identite', 1, 'Slogan'],
        ['site.registration_open', '1', 'boolean', 'inscription', 1, 'Inscriptions ouvertes'],
        ['site.invite_only', '0', 'boolean', 'inscription', 1, 'Inscription sur invitation uniquement'],
        ['site.maintenance', '0', 'boolean', 'maintenance', 0, 'Mode maintenance'],
        // Raccourci vers la catégorie Jeux vidéo, en bas de la barre latérale.
        ['site.games_link', '1', 'boolean', 'identite', 1, 'Afficher le raccourci « Jeux » dans la barre latérale'],
        // La maintenance ferme le site, pas le tracker : couper les annonces
        // arrêterait les téléchargements de tout le monde pour une opération
        // qui ne les concerne pas. À n'activer que pour une intervention qui
        // touche réellement aux compteurs de partage.
        ['site.maintenance_tracker', '0', 'boolean', 'maintenance', 0, 'Fermer aussi le tracker pendant la maintenance (arrête les téléchargements)'],

        ['torrent.freeleech_global', '0', 'boolean', 'freeleech', 1, 'Freeleech global actif'],
        ['torrent.freeleech_reason', '', 'string', 'freeleech', 1, 'Raison du freeleech en cours'],
        ['torrent.freeleech_until', '', 'string', 'freeleech', 1, 'Fin du freeleech global'],
        ['torrent.freeleech_weekly', '1', 'boolean', 'freeleech', 1, 'Freeleech hebdomadaire automatique'],
        ['torrent.freeleech_weekday', '3', 'integer', 'freeleech', 1, 'Jour du freeleech hebdomadaire (1 = lundi, 7 = dimanche)'],

        // Plafond du freeleech qu'un membre coche en déposant son torrent.
        // Sans échéance, le drapeau valait jusqu'à ce que quelqu'un pense à le
        // retirer — c'est-à-dire jamais.
        ['torrent.freeleech_upload_hours', '72', 'integer', 'freeleech', 1, 'Durée maximale, en heures, du freeleech coché à la publication'],

        // Événements d'upload : le pendant du freeleech, côté envoi. Le
        // freeleech allège ce qu'on prend, l'événement récompense ce qu'on
        // donne — et s'adresse donc à ceux qui seedent déjà.
        ['torrent.upload_multiplier', '100', 'integer', 'evenement', 1, 'Multiplicateur d\'upload, en pourcentage (100 = normal, 200 = double)'],
        ['torrent.upload_multiplier_until', '', 'string', 'evenement', 1, 'Fin de l\'événement d\'upload (AAAA-MM-JJ HH:MM). Vide : sans terme'],
        ['torrent.require_validation', '1', 'boolean', 'torrent', 0, 'Relecture du staff avant mise en ligne (sauf droit de publication directe)'],

        // Sur un torrent public, un membre envoie surtout vers l'extérieur
        // (pairs publics, DHT, PEX) : créditer ces octets au même titre que le
        // partage interne ferait du catalogue public la voie la plus courte
        // vers un bon ratio, sans rien apporter à la communauté.
        ['torrent.public_upload_percent', '30', 'integer', 'torrent', 1, 'Part de l\'upload créditée sur un torrent public, en pourcentage'],

        // Relevé des torrents publics : un lot par passage, les plus
        // anciennement relevés d'abord. Mesuré à 5,5 s par torrent en
        // séquentiel avant le parallélisme — sans lot, un gros catalogue
        // n'était jamais parcouru en entier.
        ['torrent.scrape_batch', '200', 'integer', 'diagnostic', 0, 'Torrents publics relevés à chaque passage (toutes les 15 min)'],

        ['diagnostic.fragile_seeders', '2', 'integer', 'diagnostic', 0, 'Nombre de seedeurs à partir duquel un torrent est signalé comme fragile'],
        ['diagnostic.decline_days', '14', 'integer', 'diagnostic', 0, 'Fenêtre, en jours, sur laquelle un effondrement d\'essaim est cherché'],
        ['diagnostic.decline_percent', '50', 'integer', 'diagnostic', 0, 'Chute de seedeurs, en pourcentage du sommet, à partir de laquelle alerter'],

        ['swarm.history_enabled', '1', 'boolean', 'swarm', 0, 'Relever chaque jour la population des essaims'],
        ['swarm.history_days', '90', 'integer', 'swarm', 0, 'Durée de conservation des relevés d\'essaim, en jours'],

        // Sauvetage automatique : agir pendant qu'un essaim s'effondre, pas
        // une fois qu'il est mort — à zéro seedeur, il n'y a plus personne à
        // qui offrir quoi que ce soit.
        ['swarm.rescue_enabled', '1', 'boolean', 'swarm', 1, 'Poser le freeleech automatiquement sur les essaims en difficulté'],
        ['swarm.rescue_max_seeders', '2', 'integer', 'swarm', 1, 'Nombre de seedeurs au-dessous duquel un torrent est secouru'],
        ['swarm.rescue_drop_percent', '60', 'integer', 'swarm', 1, 'Chute de seedeurs, en pourcentage du sommet récent, qui déclenche aussi le secours'],
        ['swarm.rescue_max_percent', '5', 'integer', 'swarm', 1, 'Part maximale du catalogue en freeleech automatique de sauvetage, en pourcentage (0 = sans plafond)'],
        ['swarm.rescue_lift', '1', 'boolean', 'swarm', 0, 'Lever le freeleech automatique quand l\'essaim est rétabli'],

        ['swarm.alert_enabled', '1', 'boolean', 'swarm', 1, 'Prévenir les membres qu\'un torrent de leurs favoris n\'a plus de seedeur'],
        ['swarm.alert_cooldown_days', '14', 'integer', 'swarm', 0, 'Délai minimum entre deux alertes pour un même torrent, en jours'],
        ['swarm.alert_uploader', '1', 'boolean', 'swarm', 0, 'Prévenir aussi l\'auteur d\'un torrent qui n\'a plus de seedeur'],

        ['user.default_invites', '0', 'integer', 'inscription', 0, 'Invitations accordées à chaque nouveau compte'],
        ['user.min_ratio_upload', '0', 'string', 'user', 1, 'Seuil d’alerte ratio (0 = aucune alerte)'],
        ['user.recovery_codes_count', '8', 'integer', 'inscription', 0, 'Codes de récupération générés à l\'inscription'],
        ['torrent.title_normalization', '1', 'boolean', 'torrent', 0, 'Remettre automatiquement les titres a la convention du site'],
        ['user.auto_promotion', '1', 'boolean', 'user', 0, 'Promotion automatique selon la réputation'],

        ['bonus.enabled', '1', 'boolean', 'bonus', 0, 'Gain de points bonus activé'],
        ['bonus.seed_rate_per_hour', '1', 'string', 'bonus', 0, 'Points bonus par heure de seed'],
        ['bonus.reputation_cap', '200', 'integer', 'bonus', 0, 'Réputation au-delà de laquelle le multiplicateur de bonus plafonne'],
        ['bonus.points_per_gb', '10', 'integer', 'bonus', 0, 'Points bonus requis pour un giga-octet d\'upload crédité'],
        ['bonus.daily_tiers_enabled', '1', 'boolean', 'bonus', 0, 'Paliers quotidiens des points de seed activés'],
        ['bonus.daily_full_limit', '2000', 'integer', 'bonus', 0, 'Points de seed par jour comptés au taux plein'],
        ['bonus.daily_half_limit', '5000', 'integer', 'bonus', 0, 'Points de seed par jour au-delà desquels le taux tombe au dernier palier'],
        ['bonus.daily_half_percent', '50', 'integer', 'bonus', 0, 'Part (en %) des points comptée entre les deux seuils quotidiens'],
        ['bonus.daily_over_percent', '10', 'integer', 'bonus', 0, 'Part (en %) des points comptée au-delà du second seuil quotidien'],

        // Prime au seed rare : seeder un torrent que presque plus personne ne
        // partage rapporte davantage. C'est le levier le plus direct pour
        // soigner un catalogue, bien plus qu'une règle de ratio.
        ['bonus.rare_seed_enabled', '1', 'boolean', 'bonus', 1, 'Prime bonus pour le seed des torrents rares'],
        ['bonus.rare_seed_threshold', '3', 'integer', 'bonus', 1, 'Nombre de seedeurs en dessous duquel un torrent est considéré comme rare'],
        ['bonus.rare_seed_multiplier', '2', 'string', 'bonus', 1, 'Multiplicateur de points appliqué au seed d\'un torrent rare'],

        // Boutique : ce qui se dépense. Sans dépense, les points bonus
        // s'accumulent sans piloter aucun comportement.
        ['shop.enabled', '1', 'boolean', 'shop', 1, 'Boutique accessible aux membres'],
        ['shop.invite_cost', '500', 'integer', 'shop', 1, 'Points bonus pour une invitation'],
        ['shop.invite_max', '3', 'integer', 'shop', 0, 'Invitations achetables au maximum par membre'],
        ['shop.freeleech_day_cost', '250', 'integer', 'shop', 1, 'Points bonus pour 24 h de freeleech personnel'],
        ['shop.freeleech_week_cost', '1200', 'integer', 'shop', 1, 'Points bonus pour 7 jours de freeleech personnel'],
        ['shop.gift_enabled', '1', 'boolean', 'shop', 1, 'Don de points bonus entre membres'],
        ['shop.gift_min', '50', 'integer', 'shop', 1, 'Don minimum de points bonus'],
        ['shop.gift_fee_percent', '10', 'integer', 'shop', 1, 'Part du don retenue à la transmission, en pourcentage'],
    ];

    foreach ($settings as [$key, $value, $type, $group, $public, $description]) {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES (:key, :value, :type, :group, :public, :description)
             ON DUPLICATE KEY UPDATE
                `type` = VALUES(`type`),
                `group` = VALUES(`group`),
                `is_public` = VALUES(`is_public`),
                `description` = VALUES(`description`)',
            [
                'key' => $key, 'value' => $value, 'type' => $type,
                'group' => $group, 'public' => $public, 'description' => $description,
            ],
        );
    }

    return count($settings);
};
