<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\Api\TmdbSearchController;
use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Api\ApiContext;

/**
 * `GET /api/v1/tmdb/recherche` : la recherche de fiche de Veldra Upload passe
 * par le site, sans clé TMDB côté membre. Elle exige la portée `upload`,
 * valide ses paramètres et plafonne les recherches par compte.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $test->suite('API — recherche TMDB');

    $container->instance(RateLimiter::class, new RateLimiter(new ArrayCache()));
    $container->instance(HttpClientInterface::class, new class implements HttpClientInterface {
        public function get(string $url, array $headers = []): array
        {
            $corps = match (true) {
                str_contains($url, 'search/movie') => ['results' => [
                    ['id' => 603, 'title' => 'Matrix', 'release_date' => '1999-03-30'],
                    ['id' => 604, 'title' => 'Matrix Reloaded', 'release_date' => '2003-05-15'],
                ]],
                str_contains($url, 'search/tv') => ['results' => [
                    ['id' => 1396, 'name' => 'Breaking Bad', 'first_air_date' => '2008-01-20'],
                ]],
                default => null,
            };

            return $corps === null
                ? ['ok' => false, 'status' => 404, 'body' => '']
                : ['ok' => true, 'status' => 200, 'body' => (string) json_encode($corps)];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return array_map(fn (string $url): array => $this->get($url), $urls);
        }

        public function post(string $url, array $payload, array $headers = []): array
        {
            return ['ok' => false, 'status' => 405, 'body' => ''];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => false, 'status' => 405, 'body' => ''];
        }
    });
    $container->make(Config::class)->set('suggestions.tmdb.api_key', 'cle-de-test');

    $chercher = static function (array $portees, array $query, int $userId = 987001) use ($container): array {
        $container->make(ApiContext::class)->bind($userId, $portees);
        $reponse = $container->make(TmdbSearchController::class)
            ->index(Request::create('GET', '/api/v1/tmdb/recherche', $query));

        return [$reponse->status(), json_decode($reponse->content(), true)];
    };

    [$statut, $corps] = $chercher(['upload'], ['q' => 'Matrix', 'tmdb_type' => 'movie']);
    $test->same('recherche film : 200', 200, $statut);
    $test->same('identifiants TMDB renvoyés', [603, 604], array_column($corps['results'] ?? [], 'id'));
    $test->same('titre et année renvoyés', ['Matrix', 1999], [$corps['results'][0]['title'] ?? null, $corps['results'][0]['year'] ?? null]);

    [$statut, $corps] = $chercher(['upload'], ['q' => 'Breaking Bad', 'tmdb_type' => 'tv']);
    $test->same('recherche série : 200', 200, $statut);
    $test->same('série renvoyée', [1396], array_column($corps['results'] ?? [], 'id'));

    [$statut] = $chercher([], ['q' => 'Matrix', 'tmdb_type' => 'movie']);
    $test->same('jeton sans portée upload : 403', 403, $statut);

    [$statut] = $chercher(['upload'], ['q' => '', 'tmdb_type' => 'movie']);
    $test->same('titre vide : 422', 422, $statut);

    [$statut] = $chercher(['upload'], ['q' => 'Matrix', 'tmdb_type' => 'music']);
    $test->same('type inconnu : 422', 422, $statut);

    $dernier = 200;
    for ($i = 0; $i < 20; $i++) {
        [$dernier] = $chercher(['upload'], ['q' => 'Matrix', 'tmdb_type' => 'movie'], 987002);
    }
    $test->same('au-delà de 15 recherches par minute : 429', 429, $dernier);
};
