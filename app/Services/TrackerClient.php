<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Services\Tracker\TrackerApiTransport;
use AtlasTorrent\Services\Tracker\TrackerResponseParser;

/**
 * Client de l'API interne du tracker (Veldra Tracker).
 *
 * Serveur-à-serveur, authentifié par clé partagée en en-tête X-API-Key.
 * Le tracker possède sa propre base (atlas_tracker) : ce client est la seule
 * passerelle, jamais d'accès croisé aux bases (TRACKER_ENGINE.md).
 *
 * Tous les appels sont « best effort » : une panne du tracker ne doit jamais
 * faire échouer une inscription ni une action web. Les erreurs sont techniques
 * et journalisées sans aucune donnée utilisateur (Zero Log).
 *
 * Le transport HTTP (TrackerApiTransport) et le décodage des réponses
 * (TrackerResponseParser) sont délégués ; ce client porte le vocabulaire
 * des appels.
 */
final class TrackerClient
{
    /** Comptes demandés par appel : au-delà, l'URL et le calcul deviennent trop longs. */
    private const STATS_BATCH = 200;

    /** L'essaim a été lu. */
    public const SWARM_OK = 'ok';

    /** Tracker injoignable, en panne ou non configuré. */
    public const SWARM_INJOIGNABLE = 'injoignable';

    /** Tracker joignable, mais ce torrent n'y est pas enregistré. */
    public const SWARM_INCONNU = 'inconnu';

    /** L'auteur a un pair en seed frais sur ce torrent. */
    public const SEED_ACTIF = 'seed';

    /** Le tracker répond : pas de seed frais de l'auteur sur ce torrent. */
    public const SEED_ABSENT = 'no_seed';

    /** Tracker muet ou non configuré : aucune preuve ne peut être lue. */
    public const SEED_INCONNU = 'unknown';

    private readonly TrackerApiTransport $transport;
    private readonly TrackerResponseParser $parser;

    /**
     * Construit lui-même ses collaborateurs : la signature historique
     * (Config, client HTTP, journal) reste celle que câblent bootstrap et tests.
     */
    public function __construct(Config $config, HttpClientInterface $http, Logger $logger)
    {
        $this->transport = new TrackerApiTransport($config, $http, $logger);
        $this->parser = new TrackerResponseParser();
    }

    /**
     * URL de base de l'API interne, sans slash final.
     */
    public function baseUrl(): string
    {
        return $this->transport->baseUrl();
    }

    /**
     * Le tracker est-il configuré ? Sans URL ni clé, aucun appel n'est tenté.
     */
    public function isConfigured(): bool
    {
        return $this->transport->isConfigured();
    }

    /**
     * Synchronise une liste de comptes auprès du tracker.
     *
     * @param array<int, array{user_id: int, passkey: string, is_active: bool, can_download: bool}> $users
     */
    public function syncUsers(array $users): bool
    {
        return $this->transport->post('/api/internal/users/sync', ['users' => $users]);
    }

    /**
     * Enregistre ou met à jour un torrent auprès du tracker.
     *
     * @param string $infoHash Hash du torrent en hexadécimal (40 caractères).
     * @param bool|null $isFreeleech Marquage posé à l'upload ; absent = ne pas
     *                                modifier l'état côté tracker.
     */
    public function upsertTorrent(
        string $infoHash,
        ?int $torrentId = null,
        ?bool $isFreeleech = null,
        ?bool $isPublic = null,
    ): bool {
        $payload = [
            'info_hash' => $infoHash,
            'torrent_id' => $torrentId,
        ];

        if ($isFreeleech !== null) {
            $payload['is_freeleech'] = $isFreeleech;
        }

        if ($isPublic !== null) {
            $payload['is_public'] = $isPublic;
        }

        return $this->transport->post('/api/internal/torrents', $payload);
    }

    /**
     * Pousse l'état de l'événement freeleech global au tracker, qui l'applique
     * à chaque annonce (décision locale au tracker, sans dépendre du web).
     */
    public function syncFreeleechEvent(bool $active, ?string $untilAt, int $weekday): bool
    {
        return $this->transport->post('/api/internal/freeleech/event', [
            'active' => $active,
            'until_at' => $untilAt,
            'weekday' => $weekday,
        ]);
    }

    public function deleteTorrent(int $torrentId): bool
    {
        return $this->transport->delete('/api/internal/torrents/' . $torrentId);
    }

    public function deleteUser(int $userId): bool
    {
        return $this->transport->delete('/api/internal/users/' . $userId);
    }

    /**
     * Restreint le téléchargement d'un compte (can_download = false).
     */
    public function restrictUser(int $userId, bool $canDownload): bool
    {
        return $this->transport->post('/api/internal/users/' . $userId . '/restrict', [
            'can_download' => $canDownload,
        ]);
    }

    /**
     * Active ou désactive un compte.
     */
    public function activateUser(int $userId, bool $isActive): bool
    {
        return $this->transport->post('/api/internal/users/' . $userId . '/activate', [
            'is_active' => $isActive,
        ]);
    }

    /**
     * Sessions en cours d'un membre : ce qu'il seede, ce qu'il télécharge.
     *
     * Best effort : un tracker muet rend deux zéros, comme un membre qui ne
     * partage rien. L'appelant ne peut pas les distinguer, et n'a pas à le
     * faire — dans les deux cas il n'y a rien à montrer.
     *
     * @return array{seeding: int, leeching: int}
     */
    public function userActivity(int $userId): array
    {
        $vide = ['seeding' => 0, 'leeching' => 0];

        if ($userId <= 0) {
            return $vide;
        }

        $result = $this->transport->request('GET', '/api/internal/users/' . $userId . '/peers', null);

        if (!$result['ok']) {
            return $vide;
        }

        $decoded = $this->parser->object($result['body']);

        return [
            'seeding' => max(0, (int) ($decoded['seeding'] ?? 0)),
            'leeching' => max(0, (int) ($decoded['leeching'] ?? 0)),
        ];
    }


    /**
     * Pousse les règles de comptabilisation décidées par le site.
     *
     * Le tracker ne peut pas interroger le web au moment d'une annonce — il
     * doit rester debout quand le web est à terre. Les règles lui sont donc
     * données à l'avance, et il les applique seul.
     */
    public function syncPolicy(
        int $publicUploadPercent,
        bool $maintenance = false,
        int $uploadMultiplier = 100,
        ?string $multiplierUntil = null,
    ): bool {
        return $this->transport->post('/api/internal/policy', [
            'public_upload_percent' => max(0, min(100, $publicUploadPercent)),
            'maintenance' => $maintenance,
            'upload_multiplier' => max(100, min(1000, $uploadMultiplier)),
            'upload_multiplier_until' => $multiplierUntil ?? '',
        ]);
    }

    /**
     * Pose ou lève le freeleech personnel d'un compte.
     *
     * `null` lève l'avantage. Le tracker décide seul à chaque annonce à partir
     * de cette date : il n'interroge jamais le site pendant une annonce.
     */
    public function setUserFreeleech(int $userId, ?string $untilAt): bool
    {
        return $this->transport->post('/api/internal/users/' . $userId . '/freeleech', [
            'until' => $untilAt,
        ]);
    }


    /**
     * Compteurs agrégés du tracker.
     *
     * @return array<string, int>
     */
    public function stats(): array
    {
        $result = $this->transport->request('GET', '/api/internal/stats', null);

        return $result['ok'] ? $this->parser->object($result['body']) : [];
    }

    /**
     * Compteurs agrégés (seeders/leechers/completed) pour une liste de torrents.
     *
     * Best effort : si le tracker est injoignable ou mal configuré, retourne
     * un tableau vide — l'appelant fera le repli sur ses valeurs stockées.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{seeders: int, leechers: int, completed: int}>
     */
    public function torrentStats(array $ids): array
    {
        $ids = $this->positiveIds($ids);

        if ($ids === []) {
            return [];
        }

        $query = http_build_query(['ids' => implode(',', $ids)]);
        $result = $this->transport->request('GET', '/api/internal/torrents/stats?' . $query, null);

        return $result['ok'] ? $this->parser->torrentStats($result['body']) : [];
    }

    /**
     * Parmi ces torrents, lesquels le tracker connaît-il ?
     *
     * Le tracker omet de sa réponse les torrents qu'il ne connaît pas : la
     * différence avec la liste demandée donne ceux à réenregistrer. Contrairement
     * à `torrentStats()`, un tracker muet se distingue ici d'un tracker qui ne
     * connaît personne : sans cela, une panne passerait pour « tout est perdu ».
     *
     * @param list<int> $ids
     *
     * @return list<int>|null null si le tracker n'a pas répondu correctement.
     */
    public function knownTorrentIds(array $ids): ?array
    {
        $ids = $this->positiveIds($ids);

        if ($ids === []) {
            return [];
        }

        $query = http_build_query(['ids' => implode(',', $ids)]);
        $result = $this->transport->request('GET', '/api/internal/torrents/stats?' . $query, null);

        if (!$result['ok']) {
            return null;
        }

        // Un corps illisible n'est pas une réponse « aucun torrent connu ».
        if (!is_array(json_decode($result['body'], true))) {
            return null;
        }

        return array_keys($this->parser->torrentStats($result['body']));
    }

    /**
     * Compteurs cumulés (upload, download, temps de seed) pour une liste de
     * comptes. Alimente les classements (RankingsService) et le profil.
     *
     * Best effort : si le tracker est injoignable ou mal configuré, retourne
     * un tableau vide — l'appelant garde les valeurs déjà stockées côté web.
     *
     * @param list<int> $ids
     * @param int $rareThreshold Nombre de seedeurs en dessous duquel un torrent
     *                           est rare ; 0 pour ne pas mesurer la prime.
     *
     * @return array<int, array{uploaded: int, downloaded: int, seedtime_seconds: int, rare_seedtime_seconds: int}>
     */
    public function userStats(array $ids, int $rareThreshold = 0): array
    {
        $ids = $this->positiveIds($ids);

        if ($ids === []) {
            return [];
        }

        // Par lots : la liste complète des membres tenait dans l'URL tant
        // qu'ils étaient peu nombreux. Passé quelques centaines, elle dépasse
        // la taille d'en-tête acceptée par le serveur, et le calcul demandé au
        // tracker dépasse le délai d'attente — dans les deux cas la réponse
        // n'arrive pas, et plus personne n'est crédité.
        $stats = [];

        foreach (array_chunk($ids, self::STATS_BATCH) as $lot) {
            $query = http_build_query([
                'ids' => implode(',', $lot),
                'rare_threshold' => max(0, $rareThreshold),
            ]);
            $result = $this->transport->request('GET', '/api/internal/users/stats?' . $query, null);

            if (!$result['ok']) {
                continue;
            }

            foreach ($this->parser->userStats($result['body']) as $uid => $row) {
                $stats[$uid] = $row;
            }
        }

        return $stats;
    }

    /**
     * Contributions d'un compte, par torrent.
     *
     * Alimente la page « détail du ratio » : le web montre ce que chaque
     * torrent a rapporté au membre et quand. Les dates arrivent du tracker en
     * époque « jour/heure » de sa base.
     *
     * Best effort : si le tracker est injoignable ou mal configuré, retourne
     * un tableau vide.
     *
     * @return array<int, array{uploaded: int, downloaded: int, seedtime_seconds: int, first_seen_at: string, last_seen_at: string}>
     */
    public function userTorrentStats(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $result = $this->transport->request('GET', '/api/internal/users/' . $userId . '/torrents', null);

        return $result['ok'] ? $this->parser->userTorrentStats($result['body']) : [];
    }

    /**
     * Comme userTorrentStats(), mais distingue un tracker muet (null) d'un
     * compte que le tracker n'a jamais vu (tableau vide).
     *
     * Le H&R en a besoin : « jamais annoncé » annule une obligation, alors
     * qu'un tracker injoignable ne doit rien trancher.
     *
     * @return array<int, array{uploaded: int, downloaded: int, seedtime_seconds: int, first_seen_at: string, last_seen_at: string}>|null
     */
    public function userTorrentStatsOrNull(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $result = $this->transport->request('GET', '/api/internal/users/' . $userId . '/torrents', null);

        if (!$result['ok']) {
            return null;
        }

        $decoded = json_decode($result['body'], true);

        if (!is_array($decoded) || !is_array($decoded['torrents'] ?? null)) {
            return null;
        }

        return $this->parser->userTorrentStats($result['body']);
    }

    /**
     * Pairs d'un torrent pour le diagnostic d'essaim, anonymisés par le tracker.
     *
     * Aucune identité ne circule (ni IP, ni port, ni peer_id, ni compte) : le
     * web ne reçoit que la forme de l'essaim (rôles, volumes, fraîcheur).
     * C'est le seul appel qui expose l'état interne du tracker ; il alimente
     * une page réservée au staff, jamais une vue de membre.
     *
     * Trois issues distinctes, et il faut vraiment les distinguer : un tracker
     * muet, un tracker qui répond mais ne connaît pas ce torrent, et un essaim
     * lu correctement. Les confondre envoie relancer un service qui tourne très
     * bien alors qu'il manque seulement un enregistrement — c'est arrivé, sur
     * la page de diagnostic elle-même.
     *
     * `statut` vaut donc 'ok', 'injoignable' ou 'inconnu'.
     *
     * @return array{statut: string, disponible: bool, torrent: array{seeders: int, leechers: int, peers: int}, peers: list<array{is_seeder: bool, uploaded: int, downloaded: int, left: int, active: bool, last_seen_at: string}>}
     */
    public function torrentPeers(int $torrentId): array
    {
        $muet = static fn (string $statut): array => [
            'statut' => $statut,
            'disponible' => false,
            'torrent' => ['seeders' => 0, 'leechers' => 0, 'peers' => 0],
            'peers' => [],
        ];

        if ($torrentId <= 0) {
            return $muet(self::SWARM_INCONNU);
        }

        $result = $this->transport->request('GET', '/api/internal/torrents/' . $torrentId . '/peers', null);

        if (!$result['ok']) {
            // Le tracker a répondu « pas connu chez moi » : il va bien, c'est
            // l'enregistrement du torrent qui manque.
            return $muet((int) $result['status'] === 404
                ? self::SWARM_INCONNU
                : self::SWARM_INJOIGNABLE);
        }

        $essaim = $this->parser->torrentPeers($result['body']);

        if ($essaim === null) {
            return $muet(self::SWARM_INJOIGNABLE);
        }

        return ['statut' => self::SWARM_OK, 'disponible' => true, ...$essaim];
    }

    /**
     * Un membre seede-t-il ce torrent, en ce moment ?
     *
     * Alimente la preuve de seed des publications en attente : la validation
     * exige que l'auteur annonce en seed. Trois issues, à distinguer — un
     * tracker muet ne doit pas passer pour un auteur qui ne seede pas.
     *
     * @return self::SEED_ACTIF|self::SEED_ABSENT|self::SEED_INCONNU
     */
    public function seedStatus(int $torrentId, int $userId): string
    {
        if ($torrentId <= 0 || $userId <= 0 || !$this->isConfigured()) {
            return self::SEED_INCONNU;
        }

        $result = $this->transport->request(
            'GET',
            '/api/internal/torrents/' . $torrentId . '/seeded-by/' . $userId,
            null,
        );

        return $this->seedStatusFrom($result);
    }

    /**
     * État de seed de plusieurs couples (torrent, membre), lus de front.
     *
     * @param array<string, array{torrent_id: int, user_id: int}> $pairs
     * @return array<string, string> Sous les mêmes clés : SEED_ACTIF, SEED_ABSENT ou SEED_INCONNU.
     */
    public function seedStatuses(array $pairs): array
    {
        return array_map(
            static fn (array $etat): string => $etat['seed'],
            $this->seedSnapshot($pairs, false),
        );
    }

    /**
     * État de seed et seed cumulé de plusieurs couples (torrent, membre),
     * lus de front : une page de modération entière ne coûte que l'appel le
     * plus lent.
     *
     * Le seed cumulé vaut null quand le tracker ne l'a pas fourni (muet, ou
     * aucune annonce de ce membre sur ce torrent).
     *
     * @param array<string, array{torrent_id: int, user_id: int}> $pairs
     * @param bool $withSeedtime Lire aussi le seed cumulé de chaque membre.
     * @return array<string, array{seed: string, seedtime_seconds: int|null}>
     */
    public function seedSnapshot(array $pairs, bool $withSeedtime = true): array
    {
        $paths = [];
        $userIds = [];

        foreach ($pairs as $key => $pair) {
            if ($pair['torrent_id'] > 0 && $pair['user_id'] > 0) {
                $paths['seed:' . $key] = '/api/internal/torrents/' . $pair['torrent_id'] . '/seeded-by/' . $pair['user_id'];
                $userIds[$pair['user_id']] = true;
            }
        }

        foreach ($withSeedtime ? array_keys($userIds) : [] as $userId) {
            $paths['user:' . $userId] = '/api/internal/users/' . $userId . '/torrents';
        }

        $results = $this->transport->getMany($paths);
        $snapshot = [];

        foreach ($pairs as $key => $pair) {
            $user = $results['user:' . $pair['user_id']] ?? null;
            $stats = $user !== null && $user['ok'] ? $this->parser->userTorrentStats($user['body']) : [];

            $snapshot[$key] = [
                'seed' => isset($results['seed:' . $key]) ? $this->seedStatusFrom($results['seed:' . $key]) : self::SEED_INCONNU,
                'seedtime_seconds' => isset($stats[$pair['torrent_id']]) ? $stats[$pair['torrent_id']]['seedtime_seconds'] : null,
            ];
        }

        return $snapshot;
    }

    /**
     * @param array{ok: bool, status: int, body: string} $result
     * @return self::SEED_ACTIF|self::SEED_ABSENT|self::SEED_INCONNU
     */
    private function seedStatusFrom(array $result): string
    {
        if (!$result['ok']) {
            return self::SEED_INCONNU;
        }

        $decoded = json_decode($result['body'], true);

        if (!is_array($decoded)) {
            return self::SEED_INCONNU;
        }

        return (bool) ($decoded['seeding'] ?? false) ? self::SEED_ACTIF : self::SEED_ABSENT;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn ($id): bool => is_int($id) && $id > 0)));
    }
}
