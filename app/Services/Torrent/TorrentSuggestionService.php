<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionResultMapper;

/**
 * Correspondances proposées pour un titre déposé à la publication.
 *
 * Le nom d'une release ne dit rien de l'œuvre : « Avatar.2009.1080p.BluRay »
 * doit devenir un titre propre, puis une liste de films/séries/livres/musique
 * correspondants. Les sources (TMDB, TVMaze, Open Library, iTunes) sont des
 * API ouvertes sans inscription payante ; quand aucune n'est configurée, le
 * service se replie sur les sources sans clé.
 *
 * Ce service est « best effort » par construction : une panne ou une lenteur
 * externe ne doit jamais bloquer la publication. Il ne jette pas, ne journalise
 * aucun contenu de requête (Zero Log), et se borne à un quota par session pour
 * ne pas transformer la page en sonde sur des API tierces (ANTI_ABUSE.md).
 */
final class TorrentSuggestionService
{
    private const TMDB_MOVIE = 'https://api.themoviedb.org/3/search/movie';
    private const TMDB_TV = 'https://api.themoviedb.org/3/search/tv';
    private const TVMAZE = 'https://api.tvmaze.com/search/shows';
    private const ITUNES = 'https://itunes.apple.com/search';
    private const MUSICBRAINZ = 'https://musicbrainz.org/ws/2/release-group/';
    private const OPENLIBRARY = 'https://openlibrary.org/search.json';

    /** Fenêtre glissante du quota de suggestions par session. */
    private const RATE_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly Config $config,
        private readonly HttpClientInterface $http,
        private readonly Logger $logger,
        private readonly SessionStore $session,
        private readonly ReleaseNameParser $parser,
        private readonly SuggestionResultMapper $mapper,
        private readonly SuggestionImageFetcher $images,
    ) {
    }

    /**
     * Cherche des correspondances pour un titre.
     *
     * @param ?string $kindHint Indice de type détecté des extensions de fichiers
     *        du .torrent (plus fiable que le nom seul).
     *
     * @return list<array{
     *     kind: string,
     *     kind_label: string,
     *     title: string,
     *     subtitle: string,
     *     year: ?int,
     *     summary: string,
     *     source: string,
     *     category_slug: string,
     *     genres: list<string>,
     *     poster: ?string,
     *     backdrop: ?string
     * }>
     */
    public function suggest(string $title, ?string $categorySlug = null, ?string $kindHint = null): array
    {
        return $this->lookup($title, $categorySlug, $kindHint, 'suggestions', 'suggestions.rate_limit_per_hour');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lookup(
        string $title,
        ?string $categorySlug,
        ?string $kindHint,
        string $bucket,
        string $limitKey,
    ): array {
        if (!$this->enabled() || !$this->consumeQuota($bucket, $limitKey)) {
            return [];
        }

        $kind = $this->parser->detectKind($title, $categorySlug, $kindHint);
        [$query, $year] = $this->parser->normalize($title, $this->maxQueryChars());

        if ($query === '' || $kind === null) {
            return [];
        }

        return match ($kind) {
            'movie' => $this->movies($query, $year),
            'tv' => $this->series($query, $year),
            'music' => $this->music($query),
            'book' => $this->books($query),
            // Pas d'API externe pour les logiciels et jeux : la catégorie est
            // posée côté client, la description reste à la main du membre.
            'software', 'game' => [],
            default => [],
        };
    }

    /**
     * Film : TMDB d'abord (pochettes), sinon iTunes — aucune des deux ne
     * demande de compte. TMDB qui ne trouve rien laisse sa place à iTunes.
     *
     * @return list<array<string, mixed>>
     */
    private function movies(string $query, ?int $year): array
    {
        $result = $this->tmdb(self::TMDB_MOVIE, $query, $year, 'movie');

        if ($result !== null) {
            $trouves = $this->mapper->mapTmdb($result, 'movie', $this->maxResults());

            if ($trouves !== []) {
                return $trouves;
            }
        }

        $response = $this->get(self::ITUNES, [
            'term' => $query,
            'media' => 'movie',
            'limit' => $this->maxResults(),
        ]);

        return $this->mapper->mapItunes($response, 'movie', $this->maxResults());
    }

    /**
     * Série : TMDB d'abord, sinon TVMaze (sans clé, images comprises).
     *
     * @return list<array<string, mixed>>
     */
    private function series(string $query, ?int $year): array
    {
        $result = $this->tmdb(self::TMDB_TV, $query, $year, 'tv');

        if ($result !== null) {
            $trouves = $this->mapper->mapTmdb($result, 'tv', $this->maxResults());

            if ($trouves !== []) {
                return $trouves;
            }
        }

        $response = $this->get(self::TVMAZE, ['q' => $query]);

        return $this->mapper->mapTvmaze($response, $this->maxResults());
    }

    /**
     * Musique : MusicBrainz d'abord, qui désigne l'album par un identifiant
     * vérifiable ; quand il ne répond pas (il limite parfois ses appels) ou ne
     * trouve rien, iTunes Search prend le relais, d'abord par album avec sa
     * pochette, puis par morceau. Les deux sont gratuits et sans clé.
     *
     * @return list<array<string, mixed>>
     */
    private function music(string $query): array
    {
        $albums = $this->mapper->mapMusicBrainz($this->get(self::MUSICBRAINZ, [
            'query' => $this->lucene($query),
            'fmt' => 'json',
            'limit' => $this->maxResults(),
        ], $this->musicBrainzHeaders()), $this->maxResults());

        if ($albums !== []) {
            return $albums;
        }

        // Albums d'abord, pochette comprise ; à défaut, la recherche par titre
        // de morceau (un .mp3 seul n'a pas d'album à retrouver).
        $albumsItunes = $this->mapper->mapItunesAlbums($this->get(self::ITUNES, [
            'term' => $query,
            'media' => 'music',
            'entity' => 'album',
            'limit' => $this->maxResults(),
        ]), $this->maxResults());

        if ($albumsItunes !== []) {
            return $albumsItunes;
        }

        $response = $this->get(self::ITUNES, [
            'term' => $query,
            'media' => 'music',
            'limit' => $this->maxResults(),
        ]);

        return $this->mapper->mapItunes($response, 'music', $this->maxResults());
    }

    /**
     * Livre : Open Library — gratuit, sans clé.
     *
     * @return list<array<string, mixed>>
     */
    private function books(string $query): array
    {
        $response = $this->get(self::OPENLIBRARY, [
            'q' => $query,
            'limit' => $this->maxResults(),
            'fields' => 'title,author_name,first_publish_year',
        ]);

        return $this->mapper->mapOpenLibrary($response, $this->maxResults());
    }

    /**
     * Recherche TMDB, ou null si la clé manque ou que l'appel échoue.
     *
     * L'année — retirée de la requête, où elle ne fait que noyer le moteur —
     * est confiée au paramètre dédié de TMDB. Mais l'année extraite d'un nom
     * de release n'est pas toujours fiable (magazine, version logicielle,
     * année de saison plutôt que de série) : on essaie d'abord avec l'année
     * pour la précision, puis sans si elle ne renvoie rien.
     *
     * Les releases nomment souvent leur groupe en queue (« …-SUPPLY ») : si la
     * recherche ne trouve rien, un mot est retiré à chaque essai (4 appels au
     * plus) plutôt que de revenir bredouille sur un simple nom de groupe.
     *
     * @return array<string, mixed>|null
     */
    private function tmdb(string $endpoint, string $query, ?int $year, string $kind): ?array
    {
        $key = (string) $this->config->get('suggestions.tmdb.api_key', '');

        if ($key === '') {
            return null;
        }

        $baseParams = ['api_key' => $key, 'language' => 'fr'];
        $yearKey = $kind === 'tv' ? 'first_air_date_year' : 'primary_release_year';

        // Premier essai : avec l'année (recherche précise)
        if ($year !== null) {
            $reponse = $this->get($endpoint, [...$baseParams, 'query' => $query, $yearKey => (string) $year]);

            if ($reponse !== null && $this->mapper->results($reponse, 'results') !== []) {
                return $reponse;
            }
        }

        // Deuxième essai : sans l'année (recherche large), puis fallback par
        // élagage des mots depuis la fin — sans l'année, qui pourrait fausser.
        $params = [...$baseParams, 'query' => $query];
        $reponse = $this->get($endpoint, $params);

        $mots = preg_split('/\s+/', $query) ?: [];
        $essais = 0;

        while ($reponse !== null && $this->mapper->results($reponse, 'results') === []
            && count($mots) > 1 && $essais < 3
        ) {
            array_pop($mots);
            $essais++;
            $params['query'] = implode(' ', $mots);
            $reponse = $this->get($endpoint, $params);
        }

        return $reponse;
    }

    /**
     * MusicBrainz exige un User-Agent qui dit qui appelle, avec un contact :
     * sans lui, il coupe l'accès. L'adresse du site suffit.
     *
     * @return array<string, string>
     */
    private function musicBrainzHeaders(): array
    {
        $site = (string) $this->config->get('app.url', '');

        return ['User-Agent' => 'Veldra/1.0 ( ' . $site . ' )', 'Accept' => 'application/json'];
    }

    /**
     * Retire les caractères qui ont un sens dans la syntaxe de recherche de
     * MusicBrainz : un tiret ou une parenthèse dans un titre d'album ferait
     * refuser toute la requête.
     */
    private function lucene(string $query): string
    {
        $propre = preg_replace('#[-+&|!(){}\[\]^"~*?:\\\\/]#u', ' ', $query) ?? $query;

        return trim((string) preg_replace('/\s+/u', ' ', $propre));
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>|null
     */
    private function get(string $url, array $params, array $headers = []): ?array
    {
        $result = $this->http->get($url . '?' . http_build_query($params), $headers);

        if (!$result['ok']) {
            // Technique uniquement : domaine et statut, jamais la requête ni
            // son contenu — le titre de l'utilisateur ne doit pas apparaître.
            $this->logger->warning('Appel au service de correspondances échoué', [
                'source' => (string) parse_url($url, PHP_URL_HOST),
                'status' => $result['status'],
            ]);

            return null;
        }

        $decoded = json_decode($result['body'], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Télécharge l'affiche d'une correspondance, pour l'ajouter aux captures.
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    public function image(string $url): ?array
    {
        return $this->images->image($url);
    }

    /**
     * Télécharge la miniature d'une correspondance, pour l'aperçu de la carte.
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    public function thumbnail(string $url): ?array
    {
        return $this->images->thumbnail($url);
    }

    /**
     * Devine le type de contenu à partir des extensions de fichiers du .torrent.
     *
     * @param list<array{path: string, size: int}> $files
     */
    public function detectKindFromFiles(array $files, string $name): ?string
    {
        return $this->parser->detectKindFromFiles($files, $name);
    }

    /**
     * Compte les recherches dans une fenêtre glissante d'une heure.
     *
     * Un compteur technique stocké en session : aucune adresse ni donnée
     * comportementale n'est conservée (Zero Log).
     */
    private function consumeQuota(string $bucket, string $limitKey): bool
    {
        $now = time();
        $window = (int) $this->session->get($bucket . '.window', 0);
        $used = (int) $this->session->get($bucket . '.used', 0);

        if ($now - $window >= self::RATE_WINDOW_SECONDS) {
            $window = $now;
            $used = 0;
        }

        if ($used >= (int) $this->config->get($limitKey, 20)) {
            return false;
        }

        $this->session->put($bucket . '.window', $window);
        $this->session->put($bucket . '.used', $used + 1);

        return true;
    }

    private function enabled(): bool
    {
        return (bool) $this->config->get('suggestions.enabled', true);
    }

    private function maxResults(): int
    {
        return max(1, (int) $this->config->get('suggestions.max_results', 5));
    }

    private function maxQueryChars(): int
    {
        return max(10, (int) $this->config->get('suggestions.max_query_chars', 120));
    }
}