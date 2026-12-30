<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Adresse publique de la page de migration, affichée sous le formulaire de
 * connexion.
 *
 * La migration des anciens comptes se fait sur un serveur dédié : ce site n'en
 * connaît que l'adresse, posée dans l'environnement. Une valeur qui n'est pas
 * une adresse HTTPS nette est ignorée, et le lien n'apparaît pas : mieux vaut
 * pas de lien qu'un lien qui mène ailleurs que prévu.
 */
final class MigrationLink
{
    /** @return string Adresse à afficher, ou une chaîne vide s'il n'y a pas de lien. */
    public static function normalize(string $value): string
    {
        $value = trim($value);
        $parts = parse_url($value);

        if (
            $parts === false
            || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\s\x00-\x1f"\'<>\\\\]/', $value) === 1
        ) {
            return '';
        }

        return $value;
    }
}
