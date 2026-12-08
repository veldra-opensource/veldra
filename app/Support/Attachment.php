<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * En-têtes d'un fichier servi en téléchargement.
 *
 * Centralisés ici pour que tout téléchargement du site parte avec les mêmes
 * garanties : un nom qui ne peut pas contrôler l'en-tête, aucun reniflage de
 * type par le navigateur, et rien gardé en cache partagé.
 */
final class Attachment
{
    /** @return array<string, string> */
    public static function headers(string $filename, string $contentType, int $length): array
    {
        return [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . self::quote($filename) . '"',
            'Content-Length' => (string) $length,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
    }

    /**
     * Repli ASCII : un retour à la ligne ou un guillemet dans un titre
     * couperait l'en-tête en deux.
     */
    public static function quote(string $filename): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? $filename;

        return str_replace(['"', '\\'], '_', $ascii);
    }
}
