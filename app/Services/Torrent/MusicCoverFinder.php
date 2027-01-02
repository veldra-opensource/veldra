<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;

/**
 * Cherche chez iTunes la pochette de l'album d'un torrent de musique.
 *
 * Aucune clé, aucune requête journalisée (Zero Log). Un album n'est retenu que
 * si `MusicCoverMatcher` l'accepte ; à défaut, rien n'est posé.
 */
final class MusicCoverFinder
{
    public const FOUND = 'found';
    public const NONE = 'none';
    public const UNAVAILABLE = 'unavailable';

    private const ITUNES = 'https://itunes.apple.com/search';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ReleaseNameParser $parser,
        private readonly SuggestionFactory $factory,
    ) {
    }

    /**
     * @return array{status: string, url: ?string}
     */
    public function find(string $torrentTitle): array
    {
        [$requete] = $this->parser->normalize($torrentTitle, 120);

        if ($requete === '') {
            return ['status' => self::NONE, 'url' => null];
        }

        $reponse = $this->http->get(self::ITUNES . '?' . http_build_query([
            'term' => $requete,
            'media' => 'music',
            'entity' => 'album',
            'limit' => 10,
        ]));

        // Réseau coupé, limitation ou panne : les suivants échoueraient de
        // même, et rien ne doit être marqué comme essayé.
        if (!$reponse['ok']) {
            return ['status' => self::UNAVAILABLE, 'url' => null];
        }

        $donnees = json_decode($reponse['body'], true);

        foreach (is_array($donnees['results'] ?? null) ? $donnees['results'] : [] as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }

            $url = $this->factory->itunesArtwork($ligne['artworkUrl100'] ?? null);

            if ($url !== null && MusicCoverMatcher::matches(
                $torrentTitle,
                (string) ($ligne['collectionName'] ?? ''),
                (string) ($ligne['artistName'] ?? ''),
            )) {
                return ['status' => self::FOUND, 'url' => $url];
            }
        }

        return ['status' => self::NONE, 'url' => null];
    }
}
