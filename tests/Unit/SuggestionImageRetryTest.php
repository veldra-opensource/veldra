<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Session\MemorySession;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;

/**
 * Téléchargement d'une affiche TMDB : un raté passager se retente une fois.
 */
final class QueuedHttpClient implements HttpClientInterface
{
    /** @var list<array{ok: bool, status: int, body: string}> */
    public array $queue = [];

    public int $calls = 0;

    public function get(string $url, array $headers = []): array
    {
        ++$this->calls;

        return array_shift($this->queue) ?? ['ok' => false, 'status' => 0, 'body' => ''];
    }

    public function post(string $url, array $payload, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    public function delete(string $url, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    public function getMany(array $urls, array $headers = []): array
    {
        return [];
    }
}

return static function (TestRunner $test): void {
    $test->suite('Affiche TMDB : nouvel essai après un raté passager');

    $basePath = dirname(__DIR__, 2);
    $config = new Config($basePath . '/config');
    $config->load();
    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $http = new QueuedHttpClient();
    $fetcher = new SuggestionImageFetcher($config, $http, $logger, new MemorySession());

    $url = 'https://image.tmdb.org/t/p/w500/abcDEF123.jpg';
    $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 32);
    $echec = ['ok' => false, 'status' => 0, 'body' => ''];
    $bon = ['ok' => true, 'status' => 200, 'body' => $jpeg];

    $http->queue = [$echec, $bon];
    $image = $fetcher->download($url);
    $test->same('raté puis réponse : image récupérée', 'image/jpeg', $image['mime'] ?? null);
    $test->same('raté puis réponse : deux appels', 2, $http->calls);

    $http->calls = 0;
    $http->queue = [['ok' => false, 'status' => 503, 'body' => ''], ['ok' => false, 'status' => 503, 'body' => '']];
    $test->same('deux ratés : abandon', null, $fetcher->download($url));
    $test->same('deux ratés : pas de troisième essai', 2, $http->calls);

    $http->calls = 0;
    $http->queue = [['ok' => false, 'status' => 404, 'body' => '']];
    $test->same('404 : définitif', null, $fetcher->download($url));
    $test->same('404 : un seul appel', 1, $http->calls);

    $http->calls = 0;
    $http->queue = [$bon];
    $fetcher->download($url);
    $test->same('succès direct : un seul appel', 1, $http->calls);

    // Pochettes d'albums : le CDN d'Apple est accepté, aucun autre hôte.
    $http->queue = [$bon];
    $pochette = $fetcher->download('https://is1-ssl.mzstatic.com/image/thumb/Music124/v4/aa/bb/uuid/source/600x600bb.jpg');
    $test->same('pochette Apple : téléchargée', 'image/jpeg', $pochette['mime'] ?? null);

    $appels = $http->calls;
    $test->same('autre hôte : refusé', null, $fetcher->download('https://evil.example/image/thumb/a/600x600bb.jpg'));
    $test->same('hôte imité : refusé', null, $fetcher->download('https://is1-ssl.mzstatic.com.evil.example/image/thumb/a/600x600bb.jpg'));
    $test->same('HTTP simple : refusé', null, $fetcher->download('http://is1-ssl.mzstatic.com/image/thumb/a/600x600bb.jpg'));
    $test->same('refus : aucun appel réseau', $appels, $http->calls);
};
