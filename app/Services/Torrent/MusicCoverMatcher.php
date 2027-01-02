<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Dit si un album trouvé chez iTunes est bien celui du torrent.
 *
 * Une pochette posée sur le mauvais album est pire que pas de pochette : la
 * règle est donc stricte. Chaque mot de l'artiste et chaque mot de l'album
 * (sans « (Deluxe Edition) », « [Remastered] » ni « - EP », mais avec « (White
 * Album) ») doivent figurer
 * dans le titre du torrent. L'année n'entre pas en compte : les rééditions
 * n'ont pas celle de l'original.
 */
final class MusicCoverMatcher
{
    /** Mentions d'édition : elles précisent la sortie, pas l'album. */
    private const EDITION = '/deluxe|remaster|edition|version|expanded|bonus|anniversary|explicit|special|mono|stereo|re-?issue|collector|single|\bEP\b/i';

    public static function matches(string $torrentTitle, string $album, string $artist): bool
    {
        $titre = self::tokens($torrentTitle);
        $noyau = self::tokens(self::core($album));
        $auteur = self::tokens($artist);

        if ($noyau === [] || $auteur === []) {
            return false;
        }

        return array_diff($noyau, $titre) === [] && array_diff($auteur, $titre) === [];
    }

    /**
     * Titre de l'album sans ses mentions d'édition, ni « - Single » / « - EP ».
     *
     * Seules les mentions qui ne changent pas l'album (Deluxe, Remastered…) sont
     * retirées : « (White Album) » ou « (Blue Album) » fait partie du titre, et
     * deux albums du même groupe ne doivent pas se confondre.
     */
    private static function core(string $album): string
    {
        $noyau = preg_replace_callback(
            '/\s*[(\[]([^)\]]*)[)\]]/u',
            static fn (array $m): string => preg_match(self::EDITION, $m[1]) === 1 ? ' ' : $m[0],
            $album,
        ) ?? $album;
        $noyau = preg_replace('/\s+-\s+(?:Single|EP)\s*$/iu', '', $noyau) ?? $noyau;
        $noyau = trim($noyau);

        return $noyau === '' ? $album : $noyau;
    }

    /** @return list<string> */
    private static function tokens(string $value): array
    {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = mb_strtolower($ascii !== false && $ascii !== '' ? $ascii : $value, 'UTF-8');
        $trouves = [];
        preg_match_all('/[a-z0-9]+/', $value, $trouves);

        return array_values(array_unique($trouves[0] ?? []));
    }
}
