<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;

/**
 * Liens vers les fiches publiques d'une œuvre (TMDB, IMDb, MusicBrainz).
 *
 * Un membre qui doute de la correspondance veut pouvoir la vérifier en un
 * clic : la fiche affiche le lien, il voit tout de suite si l'œuvre associée
 * est la bonne, et le signale sinon.
 *
 * Règle unique, et elle ne souffre pas d'exception : un lien n'est proposé
 * que s'il est certain. TMDB numérote les films et les séries séparément,
 * `/movie/603` et `/tv/603` désignant deux œuvres sans rapport ; tant que la
 * nature de la fiche est inconnue, rien ne s'affiche, car un lien faux serait
 * pire que pas de lien du tout.
 */
final class ExternalLinks
{
    private const TMDB = 'https://www.themoviedb.org/';
    private const IMDB = 'https://www.imdb.com/title/';
    private const MUSICBRAINZ = 'https://musicbrainz.org/release-group/';

    /**
     * @param array<string, mixed> $torrent
     * @return list<array{source: string, label: string, url: string}>
     */
    public function forTorrent(array $torrent): array
    {
        $liens = [];
        $tmdb = $this->tmdb($torrent);

        if ($tmdb !== null) {
            $liens[] = ['source' => 'tmdb', 'label' => 'TMDB', 'url' => $tmdb];
        }

        $imdb = $this->imdb($torrent);

        if ($imdb !== null) {
            $liens[] = ['source' => 'imdb', 'label' => 'IMDb', 'url' => $imdb];
        }

        $album = $this->musicbrainz($torrent);

        if ($album !== null) {
            $liens[] = ['source' => 'musicbrainz', 'label' => 'MusicBrainz', 'url' => $album];
        }

        return $liens;
    }

    /**
     * MusicBrainz : l'identifiant est un UUID, et seul un UUID devient un lien.
     *
     * @param array<string, mixed> $torrent
     */
    private function musicbrainz(array $torrent): ?string
    {
        $id = strtolower(trim((string) ($torrent['musicbrainz_id'] ?? '')));

        return SuggestionFactory::isMusicBrainzId($id) ? self::MUSICBRAINZ . $id : null;
    }

    /** @param array<string, mixed> $torrent */
    private function tmdb(array $torrent): ?string
    {
        $id = $torrent['tmdb_id'] ?? null;
        $type = $torrent['tmdb_type'] ?? null;

        if (!is_numeric($id) || (int) $id <= 0) {
            return null;
        }

        if ($type !== 'movie' && $type !== 'tv') {
            return null;
        }

        return self::TMDB . $type . '/' . (int) $id;
    }

    /**
     * IMDb n'a qu'une numérotation : l'identifiant suffit, à condition d'en
     * être un. Le champ se saisit à la main sur le formulaire d'envoi.
     *
     * @param array<string, mixed> $torrent
     */
    private function imdb(array $torrent): ?string
    {
        $id = trim((string) ($torrent['imdb_id'] ?? ''));

        return preg_match('/^tt\d{7,10}$/', $id) === 1 ? self::IMDB . $id : null;
    }
}
