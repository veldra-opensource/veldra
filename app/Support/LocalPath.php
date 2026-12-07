<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * Destination de retour bornée à un chemin local du site.
 *
 * Un paramètre `retour` vient de l'URL : il ne doit jamais mener hors du site.
 * Les navigateurs traitent `/\hote.tld` comme `//hote.tld`, et ignorent
 * tabulations et retours à la ligne dans une adresse : tout cela est refusé,
 * pas seulement `//` et `://`.
 */
final class LocalPath
{
    private const MAX_LENGTH = 255;

    /**
     * Retourne le chemin s'il est local et sûr, sinon `$fallback`.
     */
    public static function sanitize(string $path, string $fallback = ''): string
    {
        $path = trim($path);

        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return $fallback;
        }

        // Antislash, caractères de contrôle (dont CR, LF, tabulation), schéma.
        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
            return $fallback;
        }

        return mb_substr($path, 0, self::MAX_LENGTH);
    }
}
