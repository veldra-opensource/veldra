<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Services\HitAndRunSeedProgress;
use AtlasTorrent\Services\TrackerClient;

/**
 * Faux client HTTP qui répond selon l'URL demandée.
 */
final class RoutedFakeHttpClient implements HttpClientInterface
{
    /** @var list<string> */
    public array $urls = [];

    /** @var int Nombre de passages par getMany (lecture de front). */
    public int $batches = 0;

    /**
     * @param array<string, array{ok: bool, status: int, body: string}> $routes
     */
    public function __construct(public array $routes)
    {
    }

    public function get(string $url, array $headers = []): array
    {
        $this->urls[] = $url;

        return $this->routes[$url] ?? ['ok' => false, 'status' => 404, 'body' => ''];
    }

    public function getMany(array $urls, array $headers = []): array
    {
        $this->batches++;

        return array_map(fn (string $url): array => $this->get($url, $headers), $urls);
    }

    public function post(string $url, array $payload, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    public function delete(string $url, array $headers = []): array
    {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }
}

return static function (TestRunner $test): void {
    $test->suite('Hit & Run : seed en direct (staff)');

    $config = new Config(dirname(__DIR__, 2) . '/config');
    $config->load();
    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');
    $logger = new Logger(dirname(__DIR__, 2) . '/storage/logs', 'critical');

    $base = 'https://tracker.test/api/internal';
    $ok = static fn (array $body): array => ['ok' => true, 'status' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)];

    $http = new RoutedFakeHttpClient([
        $base . '/torrents/10/seeded-by/1' => $ok(['seeding' => true]),
        $base . '/torrents/11/seeded-by/1' => $ok(['seeding' => false]),
        $base . '/users/1/torrents' => $ok(['torrents' => [
            '10' => ['seedtime_seconds' => 3600],
            '11' => ['seedtime_seconds' => 600],
        ]]),
        // Membre 2 : le tracker ne répond pas sur le seed.
        $base . '/users/2/torrents' => $ok(['torrents' => []]),
    ]);

    $progress = new HitAndRunSeedProgress(new TrackerClient($config, $http, $logger));
    $requis = 3 * 86400;

    $items = $progress->enrich([
        ['status' => 'pending', 'torrent_id' => 10, 'user_id' => 1, 'seedtime_required_seconds' => $requis],
        ['status' => 'pending', 'torrent_id' => 11, 'user_id' => 1, 'seedtime_required_seconds' => $requis],
        ['status' => 'pending', 'torrent_id' => 12, 'user_id' => 2, 'seedtime_required_seconds' => $requis],
        ['status' => 'cleared', 'torrent_id' => 13, 'user_id' => 1, 'seedtime_required_seconds' => $requis],
        ['status' => 'expired', 'torrent_id' => 11, 'user_id' => 1, 'seedtime_required_seconds' => $requis],
        ['status' => 'expired', 'torrent_id' => 12, 'user_id' => 2, 'seedtime_required_seconds' => $requis],
    ]);

    $test->same('membre en seed', HitAndRunSeedProgress::EN_SEED, $items[0]['seed_state']);
    $test->same('en seed : reste = requis - seed cumulé', $requis - 3600, $items[0]['seedtime_remaining_seconds']);
    $test->same('membre sans seed actif : en attente de seed', HitAndRunSeedProgress::EN_ATTENTE, $items[1]['seed_state']);
    $test->same('en attente : reste calculé aussi', $requis - 600, $items[1]['seedtime_remaining_seconds']);
    $test->same('tracker muet : état inconnu', HitAndRunSeedProgress::INCONNU, $items[2]['seed_state']);
    $test->same('tracker muet : reste inconnu', null, $items[2]['seedtime_remaining_seconds']);
    $test->assert('ligne remplie : non enrichie', !isset($items[3]['seed_state']) && !isset($items[3]['seedtime_done_seconds']));
    $test->same('infraction : seed réellement réalisé', 600, $items[4]['seedtime_done_seconds']);
    $test->assert('infraction : pas d\'état de seed en direct', !isset($items[4]['seed_state']));
    $test->same('infraction, tracker muet : seed réalisé inconnu', null, $items[5]['seedtime_done_seconds']);
    $test->same('tout lu en une seule passe groupée', 1, $http->batches);
    $test->same('un relevé de seed cumulé par membre, pas par ligne', 2, count(array_filter($http->urls, static fn (string $u): bool => str_contains($u, '/users/'))));

    // Aucun relevé pour un membre qui ne seede pas : il lui reste tout.
    $http->routes[$base . '/torrents/14/seeded-by/3'] = $ok(['seeding' => false]);
    $items = $progress->enrich([
        ['status' => 'pending', 'torrent_id' => 14, 'user_id' => 3, 'seedtime_required_seconds' => $requis],
    ]);
    $test->same('jamais annoncé : reste = requis', $requis, $items[0]['seedtime_remaining_seconds']);

    // Seed dépassé : jamais de reste négatif.
    $http->routes[$base . '/torrents/15/seeded-by/4'] = $ok(['seeding' => true]);
    $http->routes[$base . '/users/4/torrents'] = $ok(['torrents' => ['15' => ['seedtime_seconds' => $requis + 50]]]);
    $items = $progress->enrich([
        ['status' => 'pending', 'torrent_id' => 15, 'user_id' => 4, 'seedtime_required_seconds' => $requis],
    ]);
    $test->same('seed dépassé : reste nul', 0, $items[0]['seedtime_remaining_seconds']);

    // Tracker non configuré : aucun appel, tout reste inconnu.
    $config->set('tracker.api.key', '');
    $http->urls = [];
    $items = $progress->enrich([
        ['status' => 'pending', 'torrent_id' => 10, 'user_id' => 1, 'seedtime_required_seconds' => $requis],
    ]);
    $test->same('non configuré : état inconnu', HitAndRunSeedProgress::INCONNU, $items[0]['seed_state']);
    $test->same('non configuré : aucun appel', 0, count($http->urls));
};
