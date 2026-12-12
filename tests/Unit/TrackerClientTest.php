<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Services\TrackerClient;

/**
 * Faux client HTTP : enregistre les appels sans sortir sur le réseau.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, payload: mixed, headers: array<string, string>}> */
    public array $calls = [];

    /** @var array{ok: bool, status: int, body: string} */
    public array $next = ['ok' => true, 'status' => 200, 'body' => '{}'];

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
        $this->calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload, 'headers' => $headers];

        return $this->next;
    }

    public function get(string $url, array $headers = []): array
    {
        $this->calls[] = ['method' => 'GET', 'url' => $url, 'payload' => null, 'headers' => $headers];

        return $this->next;
    }

    public function delete(string $url, array $headers = []): array
    {
        $this->calls[] = ['method' => 'DELETE', 'url' => $url, 'payload' => null, 'headers' => $headers];

        return $this->next;
    }
}

return static function (TestRunner $test): void {
    $test->suite('Client du tracker');

    $http = new FakeHttpClient();
    $config = new Config(dirname(__DIR__, 2) . '/config');
    $config->load();
    $config->set('tracker.api.url', 'https://tracker.veldra.cc');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    $client = new TrackerClient($config, $http, new Logger(dirname(__DIR__, 2) . '/storage/logs', 'critical'));

    // 1. Synchronisation de comptes : URL, charge utile et clé d'API.
    $ok = $client->syncUsers([
        ['user_id' => 1, 'passkey' => 'a' . str_repeat('1', 63), 'is_active' => true, 'can_download' => true],
    ]);

    $test->assert('syncUsers accepté', $ok);
    $test->same('URL du sync', 'https://tracker.veldra.cc/api/internal/users/sync', $http->calls[0]['url']);
    $test->same('méthode POST', 'POST', $http->calls[0]['method']);
    $test->same('clé d\'API en en-tête', 'une-cle-de-test-assez-longue', $http->calls[0]['headers']['X-API-Key']);
    $test->same('passkey transmise', 'a' . str_repeat('1', 63), $http->calls[0]['payload']['users'][0]['passkey']);

    // 2. Enregistrement d'un torrent.
    $client->upsertTorrent('ab' . str_repeat('0', 38), 42);
    $test->same('URL du torrent', 'https://tracker.veldra.cc/api/internal/torrents', $http->calls[1]['url']);
    $test->same('info_hash transmis', 'ab' . str_repeat('0', 38), $http->calls[1]['payload']['info_hash']);
    $test->same('torrent_id transmis', 42, $http->calls[1]['payload']['torrent_id']);
    $test->same('sans marquage, is_freeleech absent', isset($http->calls[1]['payload']['is_freeleech']), false);

    // 2bis. Torrent freeleech : le marquage voyage vers le tracker.
    $client->upsertTorrent('cd' . str_repeat('0', 38), 43, true);
    $test->same('is_freeleech transmis', true, $http->calls[2]['payload']['is_freeleech']);

    // 2ter. Événement freeleech global : état poussé au tracker.
    $ok = $client->syncFreeleechEvent(true, '2026-12-31 23:59:59', 3);
    $test->assert('événement freeleech accepté', $ok);
    $test->same('URL de l\'événement', 'https://tracker.veldra.cc/api/internal/freeleech/event', $http->calls[3]['url']);
    $test->same('événement : actif', true, $http->calls[3]['payload']['active']);
    $test->same('événement : fin', '2026-12-31 23:59:59', $http->calls[3]['payload']['until_at']);
    $test->same('événement : jour', 3, $http->calls[3]['payload']['weekday']);

    // 3. Restriction de téléchargement.
    $client->restrictUser(7, false);
    $test->same(
        'URL de restriction',
        'https://tracker.veldra.cc/api/internal/users/7/restrict',
        $http->calls[4]['url'],
    );
    $test->same('can_download = false', false, $http->calls[4]['payload']['can_download']);

    // 4. Statistiques : lecture du corps JSON.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"users":3,"torrents":2,"peers":5}'];
    $stats = $client->stats();
    $test->same('stats : utilisateurs', 3, $stats['users']);
    $test->same('stats : torrents', 2, $stats['torrents']);

    // 4bis. Stats par torrent : URL avec ids, compteurs normalisés.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":{"42":{"seeders":3,"leechers":2,"completed":5},"43":{"seeders":1,"leechers":0,"completed":9}}}'];
    $torrentStats = $client->torrentStats([42, 43, 0]);
    $test->same('URL des stats par torrent', 'https://tracker.veldra.cc/api/internal/torrents/stats?ids=42%2C43', $http->calls[6]['url']);
    $test->same('stats : 42 seeders', 3, $torrentStats[42]['seeders']);
    $test->same('stats : 42 leechers', 2, $torrentStats[42]['leechers']);
    $test->same('stats : 43 completed', 9, $torrentStats[43]['completed']);
    $test->same('stats : ids invalides écartés', 2, count($torrentStats));

    // 4ter. Stats par torrent injoignable → repli vide.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $test->same('stats par torrent : échec → vide', [], $client->torrentStats([42]));

    // 4quater. Stats par utilisateur : URL avec ids, compteurs normalisés.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"users":{"1":{"uploaded":5000,"downloaded":2000,"seedtime_seconds":3600},"2":{"uploaded":0,"downloaded":0,"seedtime_seconds":0}}}'];
    $userStats = $client->userStats([1, 2, 0]);
    $test->same('URL des stats par utilisateur', 'https://tracker.veldra.cc/api/internal/users/stats?ids=1%2C2&rare_threshold=0', $http->calls[8]['url']);
    $test->same('stats utilisateur : seed rare absent → zéro', 0, $userStats[1]['rare_seedtime_seconds']);

    $test->same('stats utilisateur : 1 uploaded', 5000, $userStats[1]['uploaded']);
    $test->same('stats utilisateur : 1 downloaded', 2000, $userStats[1]['downloaded']);
    $test->same('stats utilisateur : 1 seedtime', 3600, $userStats[1]['seedtime_seconds']);
    $test->same('stats utilisateur : ids invalides écartés', 2, count($userStats));

    // 4quinquies. Stats par utilisateur injoignable → repli vide.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $test->same('stats utilisateur : échec → vide', [], $client->userStats([1]));

    // 4sexies. Contributions d'un compte par torrent.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":{"42":{"uploaded":2048,"downloaded":1024,"seedtime_seconds":7200,"first_seen_at":"2026-01-01 10:00:00","last_seen_at":"2026-01-05 12:00:00"}}}'];
    $perTorrent = $client->userTorrentStats(42);
    $test->same('URL par torrent', 'https://tracker.veldra.cc/api/internal/users/42/torrents', $http->calls[10]['url']);
    $test->same('par torrent : uploaded', 2048, $perTorrent[42]['uploaded']);
    $test->same('par torrent : downloaded', 1024, $perTorrent[42]['downloaded']);
    $test->same('par torrent : seedtime', 7200, $perTorrent[42]['seedtime_seconds']);
    $test->same('par torrent : première activité', '2026-01-01 10:00:00', $perTorrent[42]['first_seen_at']);

    // 4septies. Identifiant invalide → vide sans appel réseau.
    $test->same('par torrent : id invalide → vide', [], $client->userTorrentStats(0));

    // 4octies. Pairs d'un torrent (diagnostic d'essaim), anonymisés.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrent":{"id":42,"seeders":1,"leechers":1,"peers":2},"peers":[{"is_seeder":true,"uploaded":4096,"downloaded":0,"left":0,"active":true,"last_seen_at":"2026-01-05 12:00:00"},{"is_seeder":false,"uploaded":100,"downloaded":512,"left":2048,"active":false,"last_seen_at":"2026-01-04 10:00:00"}]}'];
    $swarm = $client->torrentPeers(42);
    $test->same('URL des pairs', 'https://tracker.veldra.cc/api/internal/torrents/42/peers', $http->calls[11]['url']);
    $test->same('pairs : disponible', true, $swarm['disponible']);
    $test->same('pairs : seeders', 1, $swarm['torrent']['seeders']);
    $test->same('pairs : leechers', 1, $swarm['torrent']['leechers']);
    $test->same('pairs : le seedeur est repéré', true, $swarm['peers'][0]['is_seeder']);
    $test->same('pairs : le leecher est repéré', false, $swarm['peers'][1]['is_seeder']);
    $test->same('pairs : uploaded', 4096, $swarm['peers'][0]['uploaded']);
    $test->same('pairs : left', 2048, $swarm['peers'][1]['left']);
    $test->same('pairs : actif', true, $swarm['peers'][0]['active']);
    $test->same('pairs : fraîcheur datée', '2026-01-05 12:00:00', $swarm['peers'][0]['last_seen_at']);

    // 4novies. Tracker injoignable → repli « muet », aucune exception.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $silencieux = $client->torrentPeers(42);
    $test->same('pairs : échec → muet', false, $silencieux['disponible']);
    $test->same('pairs : échec → compteurs nuls', 0, $silencieux['torrent']['peers']);
    $test->same('pairs : échec → liste vide', [], $silencieux['peers']);

    // 4decies. Identifiant invalide → muet sans appel réseau.
    $test->same('pairs : id invalide → muet', false, $client->torrentPeers(0)['disponible']);

    // 5. Tracker injoignable : aucune exception, résultat false.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $test->assert('échec réseau → false', !$client->syncUsers([]));

    // 6. Non configuré : aucun appel n'est tenté.
    $config->set('tracker.api.url', '');
    $test->assert('non configuré → aucune requête', !$client->isConfigured());
    $test->same('aucun appel sans config', 14, count($http->calls));
    // Le seuil de rareté part dans l'URL : c'est le site qui fixe la règle, le
    // tracker se contente de la mesurer. Placé en dernier — insérer un appel
    // plus haut décalerait les indices $http->calls[N] de toutes les
    // assertions suivantes.
    // Le bloc précédent a vidé l'URL pour vérifier le repli : la remettre,
    // sans quoi aucune requête ne partirait.
    $config->set('tracker.api.url', 'https://tracker.veldra.cc');
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"users":{"1":{"uploaded":0,"downloaded":0,"seedtime_seconds":7200,"rare_seedtime_seconds":3600}}}'];
    $rares = $client->userStats([1], 3);
    $test->assert(
        'URL des stats : seuil de rareté transmis',
        str_contains((string) $http->calls[count($http->calls) - 1]['url'], 'rare_threshold=3'),
    );
    $test->same('stats utilisateur : seed rare remonté', 3600, $rares[1]['rare_seedtime_seconds']);

    // 7. Preuve de seed (publications en attente) : l'auteur seede.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"seeding":true}'];
    $test->same('preuve : auteur en seed', TrackerClient::SEED_ACTIF, $client->seedStatus(42, 7));

    // 8. Le tracker répond, mais personne ne seede.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"seeding":false}'];
    $test->same('preuve : aucun seed', TrackerClient::SEED_ABSENT, $client->seedStatus(42, 7));

    // 9. Torrent inconnu du tracker (404) → « pas de seed » : le tracker est
    //    joignable mais ne connaît pas le torrent, donc l'auteur ne peut pas
    //    l'y seede — pas de preuve, pas de validation. Jamais « indéterminé »,
    //    qui signifierait que le tracker lui-même est en cause.
    $http->next = ['ok' => true, 'status' => 404, 'body' => '{"error":"torrent inconnu"}'];
    $test->same('preuve : torrent inconnu → absent', TrackerClient::SEED_ABSENT, $client->seedStatus(42, 7));

    // 10. Tracker muet → indéterminé : « on ne sait pas », donc rien à valider.
    $http->next = ['ok' => false, 'status' => 0, 'body' => ''];
    $test->same('preuve : tracker muet → indéterminé', TrackerClient::SEED_INCONNU, $client->seedStatus(42, 7));

    // 11. Identifiants invalides : aucun appel réseau.
    $avant = count($http->calls);
    $test->same('preuve : id torrent invalide → indéterminé', TrackerClient::SEED_INCONNU, $client->seedStatus(0, 7));
    $test->same('preuve : id compte invalide → indéterminé', TrackerClient::SEED_INCONNU, $client->seedStatus(42, 0));
    $test->same('preuve : aucun appel pour des ids invalides', $avant, count($http->calls));

    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"ok":true}'];
    $test->assert('révocation tracker confirmée', $client->deleteUser(7));
    $last = $http->calls[array_key_last($http->calls)];
    $test->same('révocation par DELETE authentifié', 'DELETE', $last['method']);
    $test->same('URL de révocation du compte', 'https://tracker.veldra.cc/api/internal/users/7', $last['url']);
    $test->same('clé API pour la révocation', 'une-cle-de-test-assez-longue', $last['headers']['X-API-Key']);
    $http->next = ['ok' => false, 'status' => 503, 'body' => ''];
    $test->assert('révocation échouée signalée', !$client->deleteUser(7));

    // 4quater-bis. Au-delà du lot, plusieurs appels, résultats fusionnés.
    // Toute la liste dans une seule URL dépassait la taille d'en-tête acceptée
    // et le délai d'attente : plus aucun membre n'était crédité.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"users":{"1":{"uploaded":1,"downloaded":0,"seedtime_seconds":60}}}'];
    $avant = count($http->calls);
    $lots = $client->userStats(range(1, 450));
    $appels = array_slice($http->calls, $avant);
    $test->same('stats utilisateur : 450 comptes → 3 appels', 3, count($appels));
    $test->assert('stats utilisateur : URL d\'un lot sous 2 ko', strlen($appels[0]['url']) < 2048);
    $test->same('stats utilisateur : lots fusionnés', 60, $lots[1]['seedtime_seconds']);

    // Contributions par torrent, tracker muet distingué du compte inconnu :
    // le H&R annule une obligation jamais annoncée, mais ne tranche rien
    // quand le tracker ne répond pas.
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":{"42":{"downloaded":1024,"seedtime_seconds":60}}}'];
    $test->same('par torrent (strict) : lu', 1024, $client->userTorrentStatsOrNull(42)[42]['downloaded'] ?? null);
    $http->next = ['ok' => true, 'status' => 200, 'body' => '{"torrents":[]}'];
    $test->same('par torrent (strict) : compte inconnu → vide', [], $client->userTorrentStatsOrNull(42));
    $http->next = ['ok' => false, 'status' => 503, 'body' => ''];
    $test->same('par torrent (strict) : tracker muet → null', null, $client->userTorrentStatsOrNull(42));
    $http->next = ['ok' => true, 'status' => 200, 'body' => '<html>502</html>'];
    $test->same('par torrent (strict) : réponse illisible → null', null, $client->userTorrentStatsOrNull(42));
    $test->same('par torrent (strict) : id invalide → null', null, $client->userTorrentStatsOrNull(0));

};
