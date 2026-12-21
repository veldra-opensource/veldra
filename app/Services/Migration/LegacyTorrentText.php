<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Titre et description d'une fiche de l'ancien site, nettoyés pour Veldra.
 */
final class LegacyTorrentText
{
    public static function title(string $legacyName, string $torrentName): string
    {
        $title = trim($legacyName) !== '' ? trim($legacyName) : trim($torrentName);

        return mb_substr((string) preg_replace('/\s+/u', ' ', $title), 0, 255);
    }

    /**
     * Description de l'ancien site, débarrassée des puces cassées et des
     * liens magnet.
     */
    public static function description(string $legacy): string
    {
        $lines = [];

        foreach (preg_split('/\R/u', $legacy) ?: [] as $line) {
            $line = trim((string) preg_replace('/^[?\x{FFFD}\s]+/u', '', $line));

            if (str_starts_with(strtolower($line), 'magnet:')) {
                continue;
            }

            $lines[] = $line;
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }
}
