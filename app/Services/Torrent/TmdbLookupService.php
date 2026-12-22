<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;

/**
 * Fiche TMDB d'une œuvre, interrogée par le serveur avec la clé du site.
 *
 * Sert la publication par API : un outil d'envoi en masse n'a pas de clé
 * TMDB, et la clé du site ne doit jamais lui être remise. Le serveur fait donc
 * l'appel à sa place et ne renvoie que le résultat.
 *
 * Trois garde-fous, parce que chaque envoi peut coûter plusieurs appels :
 * - un quota par compte et par heure, et un plafond global par minute pour
 *   ne pas épuiser la clé du site ;
 * - un cache des recherches et des fiches : une saison envoyée épisode par
 *   épisode ne fait qu'une recherche ;
 * - aucun contenu de requête journalisé (Zero Log), seulement l'hôte et le
 *   statut d'un appel échoué. L'URL, qui porte la clé, n'est jamais écrite.
 *
 * Seuls les films et les séries sont couverts : ce sont les seuls types que
 * TMDB décrit.
 */
final class TmdbLookupService
{
    private const API = 'https://api.themoviedb.org/3/';

    /** Statuts du résultat, repris tels quels dans la réponse de l'API. */
    public const APPLIED = 'applied';
    public const NOT_FOUND = 'not_found';
    public const NOT_APPLICABLE = 'not_applicable';
    public const UNAVAILABLE = 'unavailable';
    public const QUOTA = 'quota';

    /** Acteurs retenus dans la description. */
    private const CAST = 6;

    public function __construct(
        private readonly Config $config,
        private readonly HttpClientInterface $http,
        private readonly CacheInterface $cache,
        private readonly RateLimiter $limiter,
        private readonly ReleaseNameParser $parser,
        private readonly SuggestionFactory $factory,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Cherche l'œuvre et retourne sa fiche.
     *
     * @param string $release Nom de la release (titre envoyé ou nom du .torrent).
     * @param ?string $kind `movie`, `tv`, ou null pour deviner.
     * @param ?int $tmdbId Identifiant déjà connu : la recherche est sautée.
     * @return array<string, mixed> `status`, et la fiche quand il vaut `applied`.
     */
    public function lookup(int $userId, string $release, ?string $kind, ?int $tmdbId = null): array
    {
        if ($this->key() === '') {
            return ['status' => self::UNAVAILABLE];
        }

        if ($kind !== null && $kind !== 'movie' && $kind !== 'tv') {
            return ['status' => self::NOT_APPLICABLE];
        }

        if (!$this->consumeQuota($userId)) {
            return ['status' => self::QUOTA];
        }

        $kinds = $kind !== null ? [$kind] : ['movie', 'tv'];

        foreach ($kinds as $type) {
            $id = $tmdbId ?? $this->search($type, $release);

            if ($id === false) {
                return ['status' => self::UNAVAILABLE];
            }

            if ($id === null) {
                continue;
            }

            $details = $this->details($type, $id);

            if ($details === false) {
                return ['status' => self::UNAVAILABLE];
            }

            if ($details !== null) {
                return ['status' => self::APPLIED, ...$this->describe($type, $details)];
            }
        }

        return ['status' => self::NOT_FOUND];
    }

    /**
     * Identifiant du résultat retenu, null si rien, false si TMDB ne répond pas.
     *
     * Même stratégie que les suggestions du formulaire : la requête entière,
     * puis en retirant un mot de la fin à chaque essai (nom de groupe resté
     * collé au titre). Ici, personne ne choisit dans une liste : la fiche
     * retenue est publiée telle quelle. Quand le nom porte une année, chaque
     * essai la passe donc en paramètre dédié, et les essais sans année
     * n'acceptent qu'une œuvre sortie à un an près. Sans cela, « Green Room
     * E » sans année renvoyait d'abord Soleil vert (1973), plus populaire,
     * pour Green.Room.2016.
     */
    private function search(string $kind, string $release): int|false|null
    {
        [$query, $year] = $this->parser->normalize($release, 120);

        if ($query === '') {
            return null;
        }

        // Apostrophes typographiques ramenées à l'apostrophe droite, que TMDB
        // et le reste du site écrivent.
        $query = str_replace(["\u{2019}", "\u{2018}", '`', "\u{00B4}"], "'", $query);

        $yearKey = $kind === 'tv' ? 'first_air_date_year' : 'primary_release_year';
        $annees = $year !== null ? [$year, null] : [null];
        $essais = [];
        // L'anglais en dernier recours : un titre français de TMDB (« Chucky 3 »)
        // ne ressemble pas toujours au nom de la release (« Child's Play 3 »).
        foreach (['fr-FR', 'fr', 'en-US'] as $langue) {
            foreach ($annees as $annee) {
                $essais[] = [$langue, $annee];
            }
        }
        $proches = [];
        foreach ($essais as [$langue, $annee]) {
            $params = ['query' => $query, 'language' => $langue];
            if ($annee !== null) {
                $params[$yearKey] = (string) $annee;
            }
            $reponse = $this->get('search/' . $kind, $params);
            if ($reponse === null) {
                return false;
            }
            $exact = [];
            $article = [];
            $exactYear = [];
            $cible = self::titleKey($query);
            $cibleJointe = self::titleKey($query, true);
            $cibleCompacte = self::titleKey($query, true, true);
            foreach ($this->factory->results($reponse, 'results') as $resultat) {
                if (!is_numeric($resultat['id'] ?? null)) {
                    continue;
                }
                $sortie = $this->factory->yearOf((string) ($resultat['release_date'] ?? $resultat['first_air_date'] ?? ''));
                if ($year !== null && ($sortie === null ? $annee === null : abs($sortie - $year) > ($annee === null ? 1 : 0))) {
                    continue;
                }
                $id = (int) $resultat['id'];
                foreach (['title', 'original_title', 'name', 'original_name'] as $champ) {
                    $nom = self::titleKey((string) ($resultat[$champ] ?? ''));
                    if ($nom === '') {
                        continue;
                    }
                    // « Child's Play » et « Childs Play » désignent la même œuvre.
                    $nomJoint = self::titleKey((string) ($resultat[$champ] ?? ''), true);
                    if ($year !== null && $sortie === $year && self::onlyLastWordDiffers($nom, $cible)) {
                        $proches[$id] = true;
                    }
                    if ($nom === $cible || $nomJoint === $cibleJointe
                        || self::titleKey((string) ($resultat[$champ] ?? ''), true, true) === $cibleCompacte) {
                        $exact[$id] = true;
                        if ($year !== null && $sortie === $year) {
                            $exactYear[$id] = max(0, (int) ($resultat['vote_count'] ?? 0));
                        }
                    } elseif (self::withoutArticle($nom) === self::withoutArticle($cible)
                        || self::withoutArticle($nomJoint) === self::withoutArticle($cibleJointe)) {
                        $article[$id] = true;
                    }
                }
            }
            $retenus = $exactYear !== [] ? $exactYear : ($exact !== [] ? $exact : $article);
            if (count($retenus) === 1) {
                return (int) array_key_first($retenus);
            }
            if (count($retenus) > 1) {
                if ($kind === 'movie' && count($exactYear) > 1) {
                    // Un homonyme de la même année ne doit pas masquer un film
                    // clairement identifié, mais une concurrence crédible reste ambiguë.
                    arsort($exactYear, SORT_NUMERIC);
                    [$first, $second] = array_values($exactYear);
                    if ($first >= 500 && $first >= 20 * max(1, $second)) {
                        return (int) array_key_first($exactYear);
                    }
                }
                return null;
            }
        }

        // Dernier recours : un nom de release dont le dernier mot est faux
        // (« Dumb and Dumber De » pour « Dumb and Dumber To »). La fiche est
        // publiée sans validation : seul un film de la bonne année, au titre
        // identique à un mot près, et seul de son espèce, est accepté.
        return count($proches) === 1 ? (int) array_key_first($proches) : null;
    }

    /**
     * Même nombre de mots (au moins trois) et seul le dernier diffère.
     */
    private static function onlyLastWordDiffers(string $nom, string $cible): bool
    {
        $a = explode(' ', $nom);
        $b = explode(' ', $cible);

        return count($a) === count($b)
            && count($a) >= 3
            && array_slice($a, 0, -1) === array_slice($b, 0, -1)
            && end($a) !== end($b);
    }

    /**
     * Forme comparable d'un titre.
     *
     * Les accents sont neutralisés : un nom de release s'écrit « indecente »
     * là où TMDB répond « indécente ». Sans cette étape, le bon résultat était
     * rejeté et la recherche concluait qu'elle n'avait rien trouvé — tous les
     * titres français accentués échouaient.
     */
    private static function titleKey(string $title, bool $joinApostrophes = false, bool $compact = false): string
    {
        $title = mb_strtolower(trim($title), 'UTF-8');

        if ($joinApostrophes) {
            // « Child's » devient « childs » : un nom de release perd souvent l'apostrophe.
            $title = str_replace(["'", "\u{2019}", "\u{2018}", '`', "\u{00B4}"], '', $title);
        }
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);

        if ($ascii !== false && $ascii !== '') {
            // TRANSLIT peut rendre « é » sous la forme « 'e » selon la locale :
            // la ponctuation ajoutée disparaît avec le nettoyage ci-dessous.
            $title = mb_strtolower($ascii, 'UTF-8');
        }

        // « Deadpool & Wolverine » et « Deadpool and Wolverine » : même titre.
        $title = str_replace('&', ' and ', $title);
        $title = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title) ?? '';
        $title = trim($title);

        // « Spider-Man 2 » s'écrit « SpiderMan.2 » dans une release : les
        // espaces ne comptent pas pour la comparaison.
        return $compact ? str_replace(' ', '', $title) : $title;
    }

    private static function withoutArticle(string $title): string
    {
        return preg_replace('/^(?:the|a|an|le|la|les|un|une|l)\s+/u', '', $title) ?? $title;
    }

    /**
     * Fiche complète : synopsis, genres, équipe, identifiants externes.
     *
     * @return array<string, mixed>|false|null null si l'identifiant est inconnu.
     */
    private function details(string $kind, int $id): array|false|null
    {
        $reponse = $this->get($kind . '/' . $id, [
            'language' => 'fr-FR',
            'append_to_response' => 'credits,external_ids',
        ], allowNotFound: true);

        if ($reponse === null) {
            return false;
        }

        return isset($reponse['id']) ? $reponse : null;
    }

    /**
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    private function describe(string $kind, array $d): array
    {
        $titre = trim((string) ($d['title'] ?? $d['name'] ?? ''));
        $original = trim((string) ($d['original_title'] ?? $d['original_name'] ?? ''));
        $date = (string) ($d['release_date'] ?? $d['first_air_date'] ?? '');
        $externes = is_array($d['external_ids'] ?? null) ? $d['external_ids'] : [];
        $credits = is_array($d['credits'] ?? null) ? $d['credits'] : [];

        $imdb = (string) ($d['imdb_id'] ?? $externes['imdb_id'] ?? '');
        $tvdb = $externes['tvdb_id'] ?? null;

        $equipe = $kind === 'tv'
            ? $this->names(is_array($d['created_by'] ?? null) ? $d['created_by'] : [], 3)
            : $this->names(array_filter(
                is_array($credits['crew'] ?? null) ? $credits['crew'] : [],
                static fn (mixed $p): bool => is_array($p) && ($p['job'] ?? '') === 'Director',
            ), 3);

        return [
            'id' => (int) $d['id'],
            'type' => $kind,
            'title' => $titre,
            'original_title' => $original !== $titre ? $original : null,
            'year' => $this->factory->yearOf($date),
            'overview' => trim((string) ($d['overview'] ?? '')),
            'genres' => $this->factory->genresOf(array_column(
                array_filter(is_array($d['genres'] ?? null) ? $d['genres'] : [], 'is_array'),
                'id',
            )),
            'crew_label' => $kind === 'tv' ? 'Création' : 'Réalisation',
            'crew' => $equipe,
            'cast' => $this->names(is_array($credits['cast'] ?? null) ? $credits['cast'] : [], self::CAST),
            'imdb_id' => preg_match('/^tt\d{5,10}$/', $imdb) === 1 ? $imdb : null,
            'tvdb_id' => is_numeric($tvdb) && (int) $tvdb > 0 ? (int) $tvdb : null,
            'poster' => $this->factory->imagePath($d['poster_path'] ?? null, 'w500'),
            'season_counts' => $kind === 'tv' ? self::seasonCounts($d['seasons'] ?? []) : [],
            'series_ended' => $kind === 'tv' && ($d['status'] ?? '') === 'Ended',
            'backdrop' => $this->factory->imagePath($d['backdrop_path'] ?? null, 'w780'),
        ];
    }

    /**
     * Adresses des images à rapporter pour une fiche : l'affiche, puis le fond.
     *
     * @param array<string, mixed> $fiche Résultat `applied` de lookup().
     * @return array<int, string>
     */
    public static function imageUrls(array $fiche): array
    {
        return array_values(array_filter(
            [$fiche['poster'] ?? null, $fiche['backdrop'] ?? null],
            static fn (mixed $url): bool => is_string($url) && $url !== '',
        ));
    }

    /**
     * Description Markdown prête à publier, construite sur la fiche.
     *
     * @param array<string, mixed> $fiche Résultat `applied` de lookup().
     */
    public function description(array $fiche): string
    {
        $lignes = ['**' . $fiche['title'] . '**' . ($fiche['year'] !== null ? ' (' . $fiche['year'] . ')' : '')];

        if ($fiche['original_title'] !== null && $fiche['original_title'] !== '') {
            $lignes[] = '*Titre original : ' . $fiche['original_title'] . '*';
        }

        if ($fiche['overview'] !== '') {
            $lignes[] = $fiche['overview'];
        }

        $details = array_filter([
            'Genres' => implode(', ', $fiche['genres']),
            $fiche['crew_label'] => implode(', ', $fiche['crew']),
            'Avec' => implode(', ', $fiche['cast']),
        ], static fn (string $valeur): bool => $valeur !== '');

        if ($details !== []) {
            $lignes[] = implode("\n", array_map(
                static fn (string $libelle, string $valeur): string => '- **' . $libelle . ' :** ' . $valeur,
                array_keys($details),
                $details,
            ));
        }

        $lignes[] = '*Fiche ' . ($fiche['type'] === 'tv' ? 'série' : 'film') . ' renseignée automatiquement depuis TMDB.*';

        return implode("\n\n", $lignes);
    }

    /**
     * @param iterable<mixed> $people
     * @return list<string>
     */
    private function names(iterable $people, int $max): array
    {
        $noms = [];

        foreach ($people as $personne) {
            $nom = is_array($personne) ? trim((string) ($personne['name'] ?? '')) : '';

            if ($nom !== '' && !in_array($nom, $noms, true)) {
                $noms[] = $nom;
            }

            if (count($noms) >= $max) {
                break;
            }
        }

        return $noms;
    }

    /**
     * Nature et identifiant TMDB d'une œuvre, à partir de son identifiant IMDb.
     *
     * Plus sûr qu'une recherche par titre : IMDb désigne une œuvre et une
     * seule, là où un nom de release peut ne correspondre à rien ou à
     * plusieurs. Sert au rattrapage des publications dont on connaît déjà
     * l'identifiant IMDb mais pas la nature de la fiche TMDB.
     *
     * @return array{type: string, id: int}|null null si TMDB ne connaît pas
     *                                           cet identifiant, ou n'a pas
     *                                           répondu.
     */
    public function byImdb(string $imdbId): ?array
    {
        if (preg_match('/^tt\d{7,10}$/', $imdbId) !== 1) {
            return null;
        }

        $reponse = $this->get(
            'find/' . $imdbId,
            ['external_source' => 'imdb_id', 'language' => 'fr-FR'],
            allowNotFound: true,
        );

        if ($reponse === null) {
            return null;
        }

        foreach (['movie' => 'movie_results', 'tv' => 'tv_results'] as $type => $cle) {
            $resultats = is_array($reponse[$cle] ?? null) ? $reponse[$cle] : [];

            // Un identifiant IMDb peut théoriquement ressortir des deux côtés
            // (un film et sa série homonyme) : dans ce cas, rien n'est sûr,
            // donc rien n'est renvoyé.
            if (count($resultats) !== 1 || !is_numeric($resultats[0]['id'] ?? null)) {
                continue;
            }

            $autre = $type === 'movie' ? 'tv_results' : 'movie_results';

            if (is_array($reponse[$autre] ?? null) && $reponse[$autre] !== []) {
                return null;
            }

            return ['type' => $type, 'id' => (int) $resultats[0]['id']];
        }

        return null;
    }

    /**
     * État de la liaison avec TMDB, pour le diagnostic du staff.
     *
     * Une fiche manquante sur une publication ne dit pas pourquoi : clé
     * absente, clé refusée, panne de TMDB. Sans cet écran, la réponse n'est
     * lisible que dans le journal du serveur, hors de portée du staff.
     *
     * @return array{configured: bool, ok: bool, http: int, message: string}
     */
    public function check(): array
    {
        if ($this->key() === '') {
            return [
                'configured' => false,
                'ok' => false,
                'http' => 0,
                'message' => 'Aucune clé TMDB n’est configurée (TMDB_API_KEY dans le .env du serveur). '
                    . 'Les publications ne recevront ni résumé ni affiche.',
            ];
        }

        $result = $this->http->get(self::API . 'configuration?' . http_build_query(['api_key' => $this->key()]));
        $http = (int) ($result['status'] ?? 0);

        return [
            'configured' => true,
            'ok' => (bool) ($result['ok'] ?? false),
            'http' => $http,
            'message' => match (true) {
                (bool) ($result['ok'] ?? false) => 'TMDB répond : les publications reçoivent résumé et affiches.',
                $http === 401 => 'TMDB refuse la clé (401). Vérifiez TMDB_API_KEY dans le .env du serveur.',
                $http === 429 => 'TMDB limite les appels (429). Réessayez dans quelques minutes.',
                $http >= 500 => 'TMDB est en panne (' . $http . '). Rien à corriger de notre côté.',
                default => 'TMDB ne répond pas (' . ($http > 0 ? (string) $http : 'aucune réponse') . ').',
            },
        ];
    }

    /**
     * Appel GET mis en cache. Null si TMDB ne répond pas correctement.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function get(string $path, array $params, bool $allowNotFound = false): ?array
    {
        ksort($params);
        $cle = 'tmdb-api:' . hash('sha256', $path . '?' . http_build_query($params));
        $enCache = $this->cache->get($cle);

        if (is_array($enCache)) {
            return $enCache;
        }

        if (!$this->consumeGlobal()) {
            return null;
        }

        $result = $this->http->get(self::API . $path . '?' . http_build_query([...$params, 'api_key' => $this->key()]));

        if (!$result['ok'] && !($allowNotFound && $result['status'] === 404)) {
            $this->logger->warning('Appel TMDB échoué', ['source' => 'api.themoviedb.org', 'status' => $result['status']]);

            return null;
        }

        $decoded = $result['ok'] ? json_decode($result['body'], true) : [];

        if (!is_array($decoded)) {
            return null;
        }

        $this->cache->put($cle, $decoded, max(60, (int) $this->config->get('suggestions.api.cache_ttl', 86400)));

        return $decoded;
    }

    /**
     * Une recherche par compte et par envoi, dans la limite horaire.
     */
    private function consumeQuota(int $userId): bool
    {
        $cle = 'tmdb-lookup:' . $userId;
        $limite = max(1, (int) $this->config->get('suggestions.api.lookups_per_hour', 300));

        if ($this->limiter->tooManyAttempts($cle, $limite)) {
            return false;
        }

        $this->limiter->hit($cle, 3600);

        return true;
    }

    /**
     * Plafond global d'appels réels à TMDB par minute, tous comptes confondus :
     * la clé du site est partagée, son quota aussi.
     */
    private function consumeGlobal(): bool
    {
        $limite = max(1, (int) $this->config->get('suggestions.api.calls_per_minute', 120));

        if ($this->limiter->tooManyAttempts('tmdb-calls', $limite)) {
            return false;
        }

        $this->limiter->hit('tmdb-calls', 60);

        return true;
    }

    /** @return array<int,int> */
    private static function seasonCounts(mixed $seasons): array
    {
        $counts = [];
        foreach (is_array($seasons) ? $seasons : [] as $season) {
            $number = (int) ($season['season_number'] ?? 0);
            $count = (int) ($season['episode_count'] ?? 0);
            if ($number > 0 && $count > 0 && $count <= 2000) {
                $counts[$number] = $count;
            }
        }
        return $counts;
    }

    private function key(): string
    {
        return (string) $this->config->get('suggestions.tmdb.api_key', '');
    }
}
