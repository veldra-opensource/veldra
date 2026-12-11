<?php

declare(strict_types=1);

use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Http\ClientIp;

/**
 * Paramètres de sécurité : coût du hachage Argon2id, clés de chiffrement et
 * limitation des tentatives d'authentification.
 */
return [
    // Argon2id — imposé par SECURITY.md pour le mot de passe et le code secret.
    'hash' => [
        'memory_cost' => (int) Env::get('HASH_MEMORY_COST', 65536),
        'time_cost' => (int) Env::get('HASH_TIME_COST', 4),
        'threads' => (int) Env::get('HASH_THREADS', 2),
    ],

    // Chiffrement au repos (chat du staff). La clé hexadécimale de 32 octets
    // vient de .env (STAFF_CHAT_KEY), jamais du code.
    'encryption' => [
        'staff_chat_key' => Env::get('STAFF_CHAT_KEY', ''),
    ],

    // Protection brute force. Le message d'échec reste identique quelle que
    // soit la cause, pour ne jamais révéler l'existence d'un pseudo.
    //
    // Huit essais : sans code secret, une faute de frappe sur le mot de passe
    // ne doit pas fermer le compte pour un quart d'heure. Le compteur est
    // commun à la connexion et à la récupération, sinon un compte bloqué d'un côté resterait attaquable de
    // l'autre. Il n'est pas repoussé par les tentatives suivantes — un tiers
    // pourrait sinon maintenir le compte d'autrui fermé indéfiniment.
    // Connexion au site confirmée depuis le téléphone : avec `number_match`, la page
    // de connexion affiche un nombre à deux chiffres que le membre doit retrouver
    // dans l'application. À activer une fois l'application à jour.
    'phone_login' => [
        'number_match' => Env::get('PHONE_LOGIN_NUMBER_MATCH', false) === true,
    ],

    'auth' => [
        'max_attempts' => (int) Env::get('AUTH_MAX_ATTEMPTS', 8),
        'decay_seconds' => (int) Env::get('AUTH_DECAY_SECONDS', 900),
    ],

    // Reverse proxys de confiance : l'adresse réelle du visiteur (limitation
    // des tentatives) n'est lue dans X-Forwarded-For / CF-Connecting-IP que
    // pour les connexions venant de ces adresses. Sans eux, derrière un proxy,
    // tous les visiteurs partagent l'adresse du proxy — et le même compteur.
    // TRUSTED_PROXIES : adresses ou CIDR séparés par des virgules (ex. le
    // proxy local) ; TRUST_CLOUDFLARE ajoute les plages de Cloudflare.
    'trusted_proxies' => array_values(array_filter(array_merge(
        Env::get('TRUST_CLOUDFLARE', false) ? ClientIp::CLOUDFLARE_RANGES : [],
        array_map('trim', explode(',', (string) Env::get('TRUSTED_PROXIES', ''))),
    ))),

    // Anti-scraper (LoginSuccessLimit) : plafond de connexions RÉUSSIES par
    // fenêtre et par compte. Distinct de max_attempts, qui ne compte que les
    // échecs. Un bot qui aspire le catalogue se reconnecte en boucle (ex.
    // toutes les 15 minutes, 24 h/24) : un humain ne dépasse jamais quelques
    // connexions par heure. Le compteur est volatil et haché — jamais
    // persisté, aucune IP (politique Zero Log).
    'success_limit' => [
        'max_per_window' => (int) Env::get('AUTH_SUCCESS_MAX_PER_WINDOW', 24),
        'window_seconds' => (int) Env::get('AUTH_SUCCESS_WINDOW_SECONDS', 3600),
    ],

    // Anti-scraper (ThrottleCatalog) : plafond de pages du catalogue
    // consultées par session et par fenêtre. Les flux RSS et Torznab ne
    // passent pas par ce verrou — ils sont faits pour être consommés par des
    // clients.
    'scrape' => [
        'max_per_window' => (int) Env::get('SCRAPE_MAX_PER_WINDOW', 60),
        'window_seconds' => (int) Env::get('SCRAPE_WINDOW_SECONDS', 60),
    ],

    // En-têtes de sécurité appliqués à toutes les réponses HTML.
    'headers' => [
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Permissions-Policy' => 'geolocation=(), camera=(), microphone=(), interest-cohort=()',
        // Sans `includeSubDomains` : les adresses d'announce injectées dans
        // les .torrent peuvent vivre sur un sous-domaine, et imposer HTTPS
        // à un sous-domaine qui ne le sert pas le coupe pour un an, sans
        // retour en arrière possible côté navigateur. À ajouter le jour où
        // chaque sous-domaine est vérifié en HTTPS.
        'Strict-Transport-Security' => 'max-age=31536000',
        // Site privé : même consigne que la balise <meta name="robots">, portée
        // par le protocole pour couvrir les réponses qui n'ont pas de <head>
        // (JSON, fichiers, pages d'erreur en texte brut).
        'X-Robots-Tag' => 'noindex, nofollow, noarchive, noimageindex, max-image-preview:none',
    ],

    // CSP stricte : aucun script ni style inline n'est autorisé, ce qui est
    // cohérent avec l'interdiction de CSS et JS inline (CLAUDE.md).
    'csp' => [
        "default-src 'self'",
        "script-src 'self'",
        "style-src 'self'",
        // blob: sert aux aperçus locaux avant envoi (captures d'écran de la
        // publication) : ces URL désignent un fichier choisi par le membre.
        // image.tmdb.org et zupimages.net : seuls hôtes d'images tiers, pour
        // les affiches, castings et bannières des descriptions (SECURITY.md).
        "img-src 'self' data: blob: https://image.tmdb.org https://zupimages.net https://www.zupimages.net",
        "font-src 'self'",
        "connect-src 'self'",
        "form-action 'self'",
        "frame-ancestors 'none'",
        "base-uri 'self'",
        "object-src 'none'",
        // Intégrations vidéo du forum : lecture de YouTube (nocookie, respect
        // de la vie privée), Vimeo et Dailymotion ; rien d'autre n'est affiché
        // en iframe (SECURITY.md).
        "frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com https://www.dailymotion.com",
    ],
];
