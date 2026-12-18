<?php

declare(strict_types=1);

/**
 * Fonctions globales.
 *
 * Volontairement minimales : seules les opérations utilisées dans les vues, où
 * l'injection n'est pas praticable, méritent une fonction globale. Tout le
 * reste passe par un service injecté (ARCHITECTURE.md).
 */

if (!function_exists('e')) {
    /**
     * Échappe une valeur pour insertion dans du HTML.
     *
     * Toute donnée interpolée dans une vue doit passer par ici — c'est la
     * défense de première ligne contre le XSS (SECURITY.md).
     */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return htmlspecialchars(
            (string) (is_scalar($value) || $value instanceof Stringable ? $value : ''),
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8',
        );
    }
}

if (!function_exists('member_link')) {
    /**
     * Pseudo cliquable, qui mène à la page de profil du membre.
     *
     * Renvoie du HTML déjà échappé : à afficher tel quel, sans `e()`. À ne pas
     * utiliser dans un lien existant (un lien ne s'imbrique pas dans un lien)
     * ni pour un auteur masqué ou retiré, dont le nom ne doit pas être donné.
     */
    function member_link(string $username): string
    {
        return '<a class="member-link" href="/profil/pseudo/' . rawurlencode($username) . '">' . e($username) . '</a>';
    }
}

if (!function_exists('e_attr')) {
    /**
     * Échappe une valeur destinée à un attribut HTML non entouré de guillemets
     * ou à un contexte ambigu.
     */
    function e_attr(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
}

if (!function_exists('format_bytes')) {
    /**
     * Formate une taille en octets pour affichage (tailles de torrents, quotas).
     */
    function format_bytes(int $bytes, int $precision = 2): string
    {
        if ($bytes <= 0) {
            return '0 o';
        }

        $units = ['o', 'Ko', 'Mo', 'Go', 'To', 'Po'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return sprintf('%s %s', round($bytes / 1024 ** $power, $precision), $units[$power]);
    }
}

if (!function_exists('format_ratio')) {
    /**
     * Formate un ratio (solde par tranches de 10 Gio, voir User::ratio()).
     */
    function format_ratio(int $uploaded, int $downloaded): string
    {
        return number_format(\AtlasTorrent\Models\User::ratioOf($uploaded, $downloaded), 2, ',', ' ');
    }
}

if (!function_exists('short_date')) {
    /**
     * Date courte (jj/mm/aaaa), tolérante à une valeur absente.
     *
     * Une date manquante rend un tiret plutôt qu'une erreur : une page entière
     * ne doit pas tomber parce qu'un enregistrement n'a pas la date qu'on lui
     * supposait.
     */
    function short_date(?string $datetime, string $fallback = '—'): string
    {
        if ($datetime === null || $datetime === '') {
            return $fallback;
        }

        $timestamp = strtotime($datetime);

        return $timestamp === false ? $fallback : date('d/m/Y', $timestamp);
    }
}

if (!function_exists('relative_time')) {
    /**
     * Date relative en français pour les fils d'activité.
     *
     * Moins de 60 secondes : « à l'instant » ; puis minutes, heures, jours ;
     * au-delà d'une semaine, la date courte. Une date future (fuseaux, horloges
     * désaccordées) retombe sur « à l'instant ».
     */
    function relative_time(string $datetime): string
    {
        $timestamp = strtotime($datetime);
        $diff = $timestamp === false ? 0 : time() - $timestamp;

        if ($diff < 60) {
            return 'à l\'instant';
        }

        $minutes = (int) floor($diff / 60);

        if ($minutes < 60) {
            return $minutes . ' min';
        }

        $hours = (int) floor($minutes / 60);

        if ($hours < 24) {
            return $hours . ' h';
        }

        $days = (int) floor($hours / 24);

        if ($days < 7) {
            return 'il y a ' . $days . ' j';
        }

        return date('d/m/Y', $timestamp);
    }
}

if (!function_exists('asset')) {
    /**
     * Génère le chemin absolu d'un asset statique.
     *
     * En environnement de production avec CDN ou sous-chemin, la fonction
     * préfixe le chemin avec la base configurée. En dev local, elle renvoie
     * simplement le chemin tel quel — les assets sont servis depuis /assets/.
     */
    function asset(string $path): string
    {
        $base = rtrim((string) ($_ENV['APP_ASSET_BASE'] ?? ''), '/');

        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('versioned_asset')) {
    /**
     * Chemin d'un point d'entrée CSS/JS avec la version dans le chemin.
     *
     * Une version en paramètre (?v=) ne protège que le fichier racine : les
     * modules importés par main.js et les @import de main.css se résolvent sans
     * elle et restent servis depuis le cache du navigateur après un
     * déploiement. Dans le chemin, la version se propage à tous les imports
     * relatifs. public/index.php sert ces chemins (voir VERSIONED_ASSET).
     */
    function versioned_asset(string $path): string
    {
        static $version = null;

        if ($version === null) {
            $files = glob(dirname(__DIR__, 2) . '/public/assets/{css,js}/*.{css,js}', GLOB_BRACE) ?: [];
            $version = max(array_map('filemtime', $files) ?: [0]);
        }

        return asset('/assets/v' . $version . '/' . ltrim(substr($path, strlen('/assets/')), '/'));
    }
}

if (!function_exists('format_duration')) {    /**
     * Formate une durée en secondes pour affichage.
     *
     * Le temps de seed se compte en jours sur un tracker : on privilégie donc
     * l'unité la plus parlante plutôt qu'un décompte exhaustif.
     *
     * Zéro s'écrit « 0 min » et non « — ». Le tiret disait « je ne sais pas »
     * là où la réponse était « rien », et une carte dont tous les autres
     * chiffres valent zéro se lit alors comme une panne d'affichage. Le tiret
     * reste réservé aux valeurs réellement inconnues, que les appelants
     * traitent avant d'arriver ici — le seed d'un pair quand le tracker est
     * muet, par exemple.
     */
    function format_duration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0 min';
        }

        $days = intdiv($seconds, 86400);

        if ($days >= 1) {
            $hours = intdiv($seconds % 86400, 3600);

            return $days . ' j' . ($hours > 0 ? ' ' . $hours . ' h' : '');
        }

        $hours = intdiv($seconds, 3600);

        if ($hours >= 1) {
            return $hours . ' h';
        }

        return max(1, intdiv($seconds, 60)) . ' min';
    }
}
