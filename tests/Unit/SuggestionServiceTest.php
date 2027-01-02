<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionResultMapper;
use AtlasTorrent\Services\Torrent\TorrentSuggestionService;

/**
 * Faux client HTTP : répond par correspondance de sous-chaîne dans l'URL,
 * sans jamais sortir sur le réseau.
 */
final class SuggestionFakeHttpClient implements HttpClientInterface
{
    /** @var array<string, array{ok: bool, status: int, body: string}> */
    private array $routes = [];

    /** @var list<string> */
    public array $urls = [];

    public function respond(string $needle, string $body, int $status = 200): void
    {
        $this->routes[$needle] = [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
        ];
    }

    public function clear(): void
    {
        $this->routes = [];
    }

    private function answer(string $url): array
    {
        $this->urls[] = $url;

        // La sous-chaîne la plus longue d'abord : « media=movie » et
        // « media=music » coexistent dans le même domaine, il faut distinguer.
        $needles = array_keys($this->routes);
        usort($needles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($needles as $needle) {
            if (str_contains($url, $needle)) {
                return $this->routes[$needle];
            }
        }

        return ['ok' => false, 'status' => 404, 'body' => ''];
    }

    public function get(string $url, array $headers = []): array
    {
        return $this->answer($url);
    }

    /**
     * Les requêtes groupées repassent par `get()` : le double n'a pas à
     * simuler le parallélisme pour que le service se comporte pareil.
     */
    public function getMany(array $urls, array $headers = []): array
    {
        $reponses = [];

        foreach ($urls as $clef => $url) {
            $reponses[$clef] = $this->get($url, $headers);
        }

        return $reponses;
    }

    public function post(string $url, array $payload, array $headers = []): array
    {
        return $this->answer($url);
    }

    public function delete(string $url, array $headers = []): array
    {
        return $this->answer($url);
    }
}

/**
 * Session en mémoire : la recherche de correspondances compte ses appels par
 * session, il faut pouvoir l'exercer sans $_SESSION.
 */
final class SuggestionTestSession implements SessionStore
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function start(): void
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($this->data[$key]);
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    public function flash(string $key, mixed $value): void
    {
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function hasFlash(string $key): bool
    {
        return false;
    }

    public function regenerate(): void
    {
    }

    public function destroy(): void
    {
    }

    public function flush(): void
    {
    }

    public function id(): string
    {
        return 'test';
    }
}

return static function (TestRunner $test): void {
    $test->suite('Suggestions de correspondances');

    $basePath = dirname(__DIR__, 2);
    $http = new SuggestionFakeHttpClient();
    $config = new Config($basePath . '/config');
    $config->load();
    $config->set('suggestions.tmdb.api_key', 'cle-de-test');
    $config->set('suggestions.rate_limit_per_hour', 20);

    $session = new SuggestionTestSession();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $service = new TorrentSuggestionService(
        $config,
        $http,
        $logger,
        $session,
        new ReleaseNameParser(),
        new SuggestionResultMapper(new SuggestionFactory()),
        new SuggestionImageFetcher($config, $http, $logger, $session),
    );

    // 1. Film via TMDB : balises de release retirées, année en paramètre dédié,
    // genres traduits vers le classement du site, affiche présente.
    $http->respond(
        'api.themoviedb.org/3/search/movie',
        '{"results":[{"id":19995,"title":"Avatar","release_date":"2009-12-18",'
            . '"overview":"Un marine paraplégique est envoyé sur Pandora.","poster_path":"/abc123.jpg",'
            . '"backdrop_path":"/def456.jpg","genre_ids":[28,12,10402]}]}',
    );

    $films = $service->suggest('Avatar.2009.1080p.BluRay.x264');

    $test->same('film : TMDB interrogé', true, str_contains($http->urls[0], 'search/movie'));
    $test->same('film : balises retirées de la requête', false, str_contains($http->urls[0], '1080p'));
    $test->same('film : année en paramètre dédié', true, str_contains($http->urls[0], 'primary_release_year=2009'));
    $test->same('film : année retirée de la requête', false, str_contains($http->urls[0], 'Avatar+2009'));
    $test->same('film : un résultat', 1, count($films));
    $test->same('film : titre', 'Avatar', $films[0]['title']);
    $test->same('film : année', 2009, $films[0]['year']);
    $test->same('film : type', 'movie', $films[0]['kind']);
    $test->same('film : libellé', 'Film', $films[0]['kind_label']);
    $test->same('film : catégorie', 'films', $films[0]['category_slug']);
    $test->same('film : source', 'tmdb', $films[0]['source']);
    $test->same('film : sous-titre', '2009', $films[0]['subtitle']);
    $test->same('film : genres traduits', ['Action', 'Aventure', 'Musical'], $films[0]['genres']);
    $test->same('film : affiche sur le CDN TMDB', 'https://image.tmdb.org/t/p/w500/abc123.jpg', $films[0]['poster']);
    $test->same('film : fond sur le CDN TMDB', 'https://image.tmdb.org/t/p/w780/def456.jpg', $films[0]['backdrop']);

    // 2. Série détectée par S01E01 → TMDB TV.
    $http->respond(
        'api.themoviedb.org/3/search/tv',
        '{"results":[{"id":1396,"name":"Breaking Bad","first_air_date":"2008-01-20",'
            . '"overview":"Un professeur de chimie devient fabricant de méthamphétamine."}]}',
    );

    $series = $service->suggest('Breaking.Bad.S01E01.720p.WEB-DL');

    $test->same('série : TMDB TV interrogé', true, str_contains($http->urls[1], 'search/tv'));
    $test->same('série : marqueur d\'épisode retiré', false, str_contains($http->urls[1], 'S01E01'));
    $test->same('série : type', 'tv', $series[0]['kind']);
    $test->same('série : catégorie', 'series', $series[0]['category_slug']);
    $test->same('série : année', 2008, $series[0]['year']);

    // 3. Sans clé TMDB, la série retombe sur TVMaze.
    $config->set('suggestions.tmdb.api_key', '');
    $http->respond(
        'api.tvmaze.com/search/shows',
        '[{"score":1,"show":{"id":1396,"name":"Breaking Bad","premiered":"2008-01-20",'
            . '"summary":"<p>Un professeur de chimie.</p>"}}]',
    );

    $repli = $service->suggest('Breaking.Bad.S01E01');

    $test->same('repli série : TVMaze interrogé', true, str_contains($http->urls[2], 'api.tvmaze.com'));
    $test->same('repli série : balises HTML retirées', 'Un professeur de chimie.', $repli[0]['summary']);
    $test->same('repli série : source', 'tvmaze', $repli[0]['source']);

    // 4. Sans clé TMDB, le film retombe sur iTunes.
    $http->respond(
        'media=movie',
        '{"results":[{"trackId":1,"trackName":"Avatar","artistName":"James Cameron",'
            . '"collectionName":"Avatar","releaseDate":"2009-12-18","longDescription":"Un long synopsis."}]}',
    );

    $filmRepli = $service->suggest('Avatar', null);

    $test->same('repli film : iTunes interrogé en media=movie', true, str_contains($http->urls[3], 'media=movie'));
    $test->same('repli film : source', 'itunes', $filmRepli[0]['source']);
    $test->same('repli film : artiste dans le sous-titre', true, str_contains($filmRepli[0]['subtitle'], 'James Cameron'));
    $test->same('repli film : année dans le sous-titre', true, str_contains($filmRepli[0]['subtitle'], '2009'));

    // 5. Musique détectée par extension → iTunes media=music.
    $http->respond(
        'media=music',
        '{"results":[{"trackId":1,"trackName":"Hey Jude","artistName":"The Beatles",'
            . '"collectionName":"Abbey Road","releaseDate":"1970-01-01"}]}',
    );

    // MusicBrainz d'abord : sans réponse (ici aucune route), iTunes prend le relais,
    // d'abord par album (rien ici), puis par morceau.
    $http->respond('entity=album', '{"results":[]}');
    $musique = $service->suggest('The Beatles - Hey Jude.mp3');

    $test->same('musique : MusicBrainz interrogé en premier', true, str_contains($http->urls[4], 'musicbrainz.org'));
    $test->same('musique : albums iTunes interrogés ensuite', true, str_contains($http->urls[5], 'entity=album'));
    $test->same('musique : puis morceaux iTunes media=music', true, str_contains($http->urls[6], 'media=music'));
    $test->same('musique : type', 'music', $musique[0]['kind']);
    $test->same('musique : catégorie', 'musique', $musique[0]['category_slug']);
    $test->same('musique : artiste — album · année', 'The Beatles — Abbey Road · 1970', $musique[0]['subtitle']);
    $test->same('musique : pas de synopsis', '', $musique[0]['summary']);

    // MusicBrainz répond : l'album porte son identifiant, iTunes n'est pas appelé.
    $http->respond(
        'musicbrainz.org',
        '{"release-groups":[{"id":"5b11f4ce-a62d-471e-81fc-a69a8278c7da","title":"Abbey Road",'
            . '"first-release-date":"1969-09-26","artist-credit":[{"name":"The Beatles"}]},'
            . '{"id":"pas-un-uuid","title":"Faux","artist-credit":[]}]}',
    );
    $avant = count($http->urls);
    $albums = $service->suggest('The Beatles - Abbey Road (1969) [FLAC].flac');

    $test->same('album : un seul appel', $avant + 1, count($http->urls));
    $test->same('album : requête sans caractères de syntaxe', false, str_contains($http->urls[$avant], '%28'));
    $test->same('album : résultat invalide écarté', 1, count($albums));
    $test->same('album : type', 'music', $albums[0]['kind']);
    $test->same('album : source', 'musicbrainz', $albums[0]['source']);
    $test->same('album : identifiant', '5b11f4ce-a62d-471e-81fc-a69a8278c7da', $albums[0]['musicbrainz_id']);
    $test->same('album : artiste · année', 'The Beatles · 1969', $albums[0]['subtitle']);
    $test->same('album : catégorie', 'musique', $albums[0]['category_slug']);
    // MusicBrainz occupé (503) : iTunes répond par album, avec sa pochette.
    $http->respond('musicbrainz.org', '{"error":"busy"}', 503);
    $http->respond(
        'entity=album',
        '{"results":[{"collectionName":"Weezer (White Album)","artistName":"Weezer","releaseDate":"2016-04-01T07:00:00Z",'
            . '"artworkUrl100":"https://is1-ssl.mzstatic.com/image/thumb/Music124/v4/aa/bb/cc/uuid/source/100x100bb.jpg"},'
            . '{"collectionName":"Piège","artistName":"X","releaseDate":"2016-01-01T00:00:00Z",'
            . '"artworkUrl100":"https://evil.example/image/thumb/a/100x100bb.jpg"}]}',
    );
    $weezer = $service->suggest('Weezer.Weezer.(White.Album).2016.FLAC[16bit.44.1kHz]-NOTAG', 'musique');

    $test->same('album iTunes : titre', 'Weezer (White Album)', $weezer[0]['title']);
    $test->same('album iTunes : artiste · année', 'Weezer · 2016', $weezer[0]['subtitle']);
    $test->same('album iTunes : source', 'itunes', $weezer[0]['source']);
    $test->same(
        'album iTunes : pochette en grand format',
        'https://is1-ssl.mzstatic.com/image/thumb/Music124/v4/aa/bb/cc/uuid/source/600x600bb.jpg',
        $weezer[0]['poster'],
    );
    $test->same('album iTunes : pochette d\'un autre hôte écartée', null, $weezer[1]['poster']);
    $http->respond('entity=album', '{"results":[]}');
    $count = count($http->urls);

    // 6. Livre forcé par la catégorie → Open Library.
    $http->respond(
        'openlibrary.org/search.json',
        '{"docs":[{"title":"Dune","author_name":["Frank Herbert"],"first_publish_year":1965},'
            . '{"title":"Dune Messiah","author_name":["Frank Herbert"],"first_publish_year":1969}]}',
    );

    $livres = $service->suggest('Dune', 'livres-bd');

    $test->same('livre : Open Library interrogé', true, str_contains($http->urls[$count], 'openlibrary.org'));
    $test->same('livre : deux résultats', 2, count($livres));
    $test->same('livre : auteur dans le sous-titre', 'Frank Herbert · 1965', $livres[0]['subtitle']);
    $test->same('livre : catégorie', 'livres-bd', $livres[0]['category_slug']);
    $test->same('livre : source', 'openlibrary', $livres[0]['source']);

    // 7. La catégorie choisie fait foi sur le nom de la release.
    $http->respond(
        'media=music',
        '{"results":[{"trackId":1,"trackName":"Avatar","artistName":"Un groupe",'
            . '"collectionName":"Un album","releaseDate":"2010-05-01"}]}',
    );

    $force = $service->suggest('Avatar.1080p.BluRay', 'musique');
    $test->same('catégorie fait foi : musique malgré le nom de film', 'music', $force[0]['kind']);

    // 8. API injoignable → aucune exception, résultat vide.
    $http->clear();
    $test->same('API en échec → liste vide', [], $service->suggest('Tout Est Coupé', null));

    // 9. Quota par session atteint → la recherche s'arrête, sans appel inutile.
    $session->forget('suggestions.window');
    $session->forget('suggestions.used');
    $config->set('suggestions.rate_limit_per_hour', 2);
    $config->set('suggestions.tmdb.api_key', 'cle-de-test');
    $http->respond(
        'search/movie',
        '{"results":[{"id":1,"title":"Un","release_date":"2001-01-01","overview":""}]}',
    );

    $premier = $service->suggest('Un film quelconque', null);
    $second = $service->suggest('Un autre film', null);
    $avantQuota = count($http->urls);
    $quota = $service->suggest('Encore un film', null);

    $test->same('quota : deux recherches autorisées', 1, count($premier));
    $test->same('quota : deuxième recherche autorisée', 1, count($second));
    $test->same('quota : troisième refusée', [], $quota);
    $test->same('quota : aucun appel pour la recherche refusée', $avantQuota, count($http->urls));

    // 10. Service désactivé → aucune recherche, aucun appel.
    $config->set('suggestions.enabled', false);
    $avant = count($http->urls);
    $desactive = $service->suggest('Avatar', null);
    $test->same('désactivé → liste vide', [], $desactive);
    $test->same('désactivé → aucun appel HTTP', $avant, count($http->urls));
    $config->set('suggestions.enabled', true);

    // 11. Année absente → null, et synopsis long tronqué.
    $config->set('suggestions.rate_limit_per_hour', 20);
    $http->respond(
        'search/movie',
        '{"results":[{"id":2,"title":"Sans date","release_date":"",'
            . '"overview":"' . str_repeat('Synopsis long ', 80) . '"}]}',
    );

    $edition = $service->suggest('Sans date', null);
    $test->same('année absente → null', null, $edition[0]['year']);
    $test->same('synopsis long tronqué', 600, mb_strlen($edition[0]['summary']));
    $test->same('synopsis tronqué signé', true, str_ends_with($edition[0]['summary'], '…'));

    // 12. Tout ce qui suit l'année est technique (balises, groupe) : la
    // requête s'arrête à l'année, qui part en paramètre dédié.
    $http->clear();
    $http->respond('Coup%C3%A9+SUPPLY', '{"results":[]}');
    $http->respond('Coup%C3%A9', '{"results":[{"id":3,"title":"Tout est coupé",'
        . '"release_date":"2024-05-01","overview":"Synopsis."}]}');

    $avant = count($http->urls);
    $reduit = $service->suggest('Tout.Est.Coupé.2024.1080p.SUPPLY.mkv', null);
    $appels = array_slice($http->urls, $avant);

    $test->same('après l\'année : rien dans la requête', true, str_contains($appels[0] ?? '', 'query=Tout+Est+Coup%C3%A9&'));
    $test->same('après l\'année : année en paramètre dédié', true, str_contains($appels[0] ?? '', 'primary_release_year=2024'));
    $test->same('après l\'année : trouvé du premier coup', 1, count($appels));
    $test->same('après l\'année : titre trouvé', 'Tout est coupé', $reduit[0]['title']);
    $test->same('après l\'année : année du résultat', 2024, $reduit[0]['year']);

    // 12 bis. Sans année, TMDB ne trouve rien à cause du groupe en queue →
    // la requête est raccourcie d'un mot à la fois.
    $avant = count($http->urls);
    $sansAnnee = $service->suggest('Tout.Est.Coupé.1080p.SUPPLY.mkv', null);
    $appels = array_slice($http->urls, $avant);

    $test->same('TMDB vide : requête d\'abord entière', true, str_contains($appels[0] ?? '', 'query=Tout+Est+Coup%C3%A9+SUPPLY'));
    $test->same('TMDB vide : titre trouvé après raccourci', 'Tout est coupé', $sansAnnee[0]['title'] ?? null);

    // 13. Préfixe « [ site ] » en tête de release → retiré de la requête.
    $http->clear();
    $http->respond(
        'search/movie',
        '{"results":[{"id":4,"title":"Invincible","release_date":"2014-05-01","overview":""}]}',
    );

    $prefixe = $service->suggest('[ Torrent911.my ] Invincible.2014.1080p.BluRay.x264-PopHD.mkv', null);
    $dernier = end($http->urls);

    $test->same('préfixe site : site retiré de la requête', false, str_contains($dernier, 'Torrent911'));
    $test->same('préfixe site : titre trouvé', 'Invincible', $prefixe[0]['title']);
    $test->same('préfixe site : année en paramètre', true, str_contains($dernier, 'primary_release_year=2014'));

    // 14. Affiche : téléchargée depuis le CDN TMDB, type reconnu sur les octets.
    $session->forget('suggestions.images.window');
    $session->forget('suggestions.images.used');
    $http->clear();
    $http->respond(
        'image.tmdb.org/t/p/w500/abc123.jpg',
        "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 64),
    );

    $image = $service->image('https://image.tmdb.org/t/p/w500/abc123.jpg');

    $test->same('affiche : téléchargée', true, $image !== null);
    $test->same('affiche : type reconnu sur les octets', 'image/jpeg', $image['mime']);
    $test->same('affiche : nom de fichier', 'abc123.jpg', $image['filename']);
    $test->same('affiche : octets préservés', 68, strlen($image['bytes']));

    // 15. Affiche : URL hors CDN TMDB refusée sans appel réseau.
    $avant = count($http->urls);
    $test->same('affiche : URL étrangère refusée', null, $service->image('https://evil.example.com/x.jpg'));
    $test->same('affiche : aucun appel pour URL étrangère', $avant, count($http->urls));

    // 16. Affiche : des octets qui ne sont pas une image → rien.
    $http->respond('image.tmdb.org/t/p/w500/nope.jpg', 'page HTML');
    $test->same('affiche : octets non image refusés', null, $service->image('https://image.tmdb.org/t/p/w500/nope.jpg'));

    // 17. Affiche : quota par session atteint → rien.
    $session->forget('suggestions.images.window');
    $session->forget('suggestions.images.used');
    $config->set('suggestions.max_images_per_hour', 2);
    $test->same('affiche : première autorisée', true, $service->image('https://image.tmdb.org/t/p/w500/abc123.jpg') !== null);
    $test->same('affiche : deuxième autorisée', true, $service->image('https://image.tmdb.org/t/p/w500/abc123.jpg') !== null);
    $test->same('affiche : troisième refusée', null, $service->image('https://image.tmdb.org/t/p/w500/abc123.jpg'));

    // 18. Miniature : quota propre, distinct de celui des affiches.
    $session->forget('suggestions.thumbs.window');
    $session->forget('suggestions.thumbs.used');
    $config->set('suggestions.max_thumbnails_per_hour', 1);
    $http->respond(
        'image.tmdb.org/t/p/w92/abc123.jpg',
        "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 64),
    );
    $test->same('miniature : autorisée malgré les affiches épuisées', true, $service->thumbnail('https://image.tmdb.org/t/p/w92/abc123.jpg') !== null);
    $test->same('miniature : deuxième refusée (quota propre)', null, $service->thumbnail('https://image.tmdb.org/t/p/w92/abc123.jpg'));
    $config->set('suggestions.max_thumbnails_per_hour', 60);
    $config->set('suggestions.max_images_per_hour', 12);
};
