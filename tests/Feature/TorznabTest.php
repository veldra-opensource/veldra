<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\FileCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Middleware\AuthenticateApiToken;
use AtlasTorrent\Repositories\ApiTokenRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorznabSearchRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\FreeleechService;
use AtlasTorrent\Services\Torznab\TorznabFeed;
use AtlasTorrent\Services\Torznab\TorznabQuery;
use AtlasTorrent\Services\Torznab\TorznabService;

/**
 * API Torznab : Radarr et Sonarr doivent toujours trouver le site.
 *
 * Le service cherche d'abord par ID externe (TMDB, IMDB, TVDB), puis par
 * titre en repli : un torrent sans ID reste trouvable. Le middleware accepte
 * la clé dans le paramètre `apikey` de l'URL — c'est ainsi que Radarr et
 * Sonarr l'envoient.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Torznab (ignoré — base injoignable)');

        return;
    }

    $test->suite('Torznab');

    // --- Préparation : un membre, un jeton, un torrent avec IDs externes ----
    $roleId = (int) $connection->scalar(
        'SELECT `id` FROM `roles` WHERE `name` = :n',
        ['n' => 'member'],
    );

    $username = 'torznab_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, :r)',
        [
            'u' => $username,
            'c' => UserRepository::canonicalize($username),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
            'r' => $roleId,
        ],
    );
    $userId = (int) $connection->scalar(
        'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
        ['c' => UserRepository::canonicalize($username)],
    );

    $tokens = new ApiTokenService(new ApiTokenRepository($connection));
    $jeton = $tokens->create($userId, 'Torznab')['token'];

    $categorieId = (int) $connection->scalar(
        "SELECT `id` FROM `torrent_categories` WHERE `slug` = 'films' LIMIT 1",
    );

    $hash = bin2hex(random_bytes(20));
    $titre = 'Torznab Test Movie ' . bin2hex(random_bytes(2));
    $connection->execute(
        'INSERT INTO `torrents` (
            `category_id`, `uploader_id`, `title`, `info_hash`,
            `tmdb_id`, `imdb_id`, `tvdb_id`,
            `description`, `description_rendered`, `size_bytes`, `file_count`, `status`
         ) VALUES (
            :cat, :user, :titre, :hash,
            :tmdb, :imdb, :tvdb,
            :desc, :descr, 1073741824, 1, \'active\'
         )',
        [
            'cat' => $categorieId,
            'user' => $userId,
            'titre' => $titre,
            'hash' => $hash,
            'tmdb' => 555555,
            'imdb' => 'tt5555555',
            'tvdb' => null,
            'desc' => 'Test Torznab',
            'descr' => '<p>Test Torznab</p>',
        ],
    );
    $torrentId = (int) $connection->lastInsertId();

    // Un second torrent sans IDs externes (recherche par titre uniquement).
    $hash2 = bin2hex(random_bytes(20));
    $titre2 = 'Torznab No ID Movie ' . bin2hex(random_bytes(2));
    $connection->execute(
        'INSERT INTO `torrents` (
            `category_id`, `uploader_id`, `title`, `info_hash`,
            `description`, `description_rendered`, `size_bytes`, `file_count`, `status`
         ) VALUES (
            :cat, :user, :titre, :hash,
            :desc, :descr, 536870912, 1, \'active\'
         )',
        [
            'cat' => $categorieId,
            'user' => $userId,
            'titre' => $titre2,
            'hash' => $hash2,
            'desc' => 'No ID',
            'descr' => '<p>No ID</p>',
        ],
    );
    $torrentId2 = (int) $connection->lastInsertId();

    // InnoDB ne met pas à jour son index FULLTEXT immédiatement.
    $connection->flushFulltextIndex('torrents');

    $repo = new TorznabSearchRepository($connection);
    $cacheService = new FileCache($basePath . '/storage/cache', 'tznb' . bin2hex(random_bytes(3)));
    // Le freeleech hebdomadaire (mercredi par défaut) rendrait tout torrent
    // gratuit ce jour-là : le test « torrent payant » échouait une fois par
    // semaine. Il est coupé le temps de la suite, puis rétabli.
    $hebdo = $connection->selectOne("SELECT `value` FROM `settings` WHERE `key` = 'torrent.freeleech_weekly'");
    $connection->execute("UPDATE `settings` SET `value` = '0' WHERE `key` = 'torrent.freeleech_weekly'");

    $settings = new SettingRepository($connection);
    $service = new TorznabService(
        $repo,
        new TorznabFeed(),
        new FreeleechService($settings),
        $settings,
        $cacheService,
        $config,
    );

    // --- Caps ----------------------------------------------------------------
    $caps = $service->caps();

    $test->assert('caps : XML bien formé', str_contains($caps, '<caps>') && str_contains($caps, '</caps>'));
    $test->assert('caps : movie-search disponible', str_contains($caps, 'movie-search available="yes"'));
    $test->assert('caps : tv-search disponible', str_contains($caps, 'tv-search available="yes"'));
    $test->assert('caps : music-search disponible', str_contains($caps, 'music-search available="yes"'));
    $test->assert('caps : book-search disponible', str_contains($caps, 'book-search available="yes"'));
    $test->assert('caps : tv-search annonce season', str_contains($caps, 'supportedParams="q,cat,season,ep'));
    $test->assert('caps : offset annoncé', str_contains($caps, 'offset'));
    $test->assert('caps : catégories déclarées', str_contains($caps, 'id="2000"') && str_contains($caps, 'id="5000"'));
    $test->assert('caps : sous-catégories déclarées', str_contains($caps, '<subcat id="2040"'));

    // --- Synchronisation RSS : aucun critère → les nouveautés ----------------
    // C'est l'appel que Radarr et Sonarr passent toutes les 15 minutes.
    $rss = $service->search(new TorznabQuery(), $jeton);

    $test->assert('rss sync : le flux contient des items', str_contains($rss, '<item>'));
    $test->assert('rss sync : le torrent récent est présent', str_contains($rss, $titre));
    $test->assert('rss sync : total annoncé', str_contains($rss, '<torznab:response offset="0" total="'));

    // --- Recherche par TMDB ID ----------------------------------------------
    $xml = $service->search(new TorznabQuery(tmdbId: 555555), $jeton);

    $test->assert('tmdb : RSS bien formé', str_contains($xml, '<rss') && str_contains($xml, 'xmlns:torznab'));
    $test->assert('tmdb : le torrent est trouvé', str_contains($xml, $titre));
    $test->assert('tmdb : l\'attribut tmdbid est présent', str_contains($xml, 'name="tmdbid" value="555555"'));
    $test->assert('tmdb : l\'attribut imdbid est présent', str_contains($xml, 'name="imdbid" value="tt5555555"'));
    $test->assert('tmdb : l\'enclosure est un .torrent', str_contains($xml, 'type="application/x-bittorrent"'));
    $test->assert('tmdb : le lien de téléchargement porte la clé', str_contains($xml, 'apikey='));

    // --- Facteurs de volume (le cœur de l'intégration tracker privé) --------
    $test->assert('volume : downloadvolumefactor émis', str_contains($xml, 'name="downloadvolumefactor"'));
    $test->assert('volume : uploadvolumefactor émis', str_contains($xml, 'name="uploadvolumefactor" value="1"'));
    $test->assert('volume : minimumratio émis', str_contains($xml, 'name="minimumratio"'));
    $test->assert('volume : minimumseedtime émis', str_contains($xml, 'name="minimumseedtime" value="259200"'));
    $test->assert('volume : torrent payant → facteur 1', str_contains($xml, 'name="downloadvolumefactor" value="1"'));

    // Le même torrent passé en freeleech doit basculer à 0.
    $connection->execute('UPDATE `torrents` SET `is_freeleech` = 1 WHERE `id` = :id', ['id' => $torrentId]);
    $xmlFl = $service->search(new TorznabQuery(tmdbId: 555555), $jeton);

    $test->assert('freeleech : downloadvolumefactor passe à 0', str_contains($xmlFl, 'name="downloadvolumefactor" value="0"'));
    $connection->execute('UPDATE `torrents` SET `is_freeleech` = 0 WHERE `id` = :id', ['id' => $torrentId]);

    // --- Recherche par IMDB ID ----------------------------------------------
    $xmlImdb = $service->search(new TorznabQuery(imdbId: 'tt5555555'), $jeton);

    $test->assert('imdb : le torrent est trouvé', str_contains($xmlImdb, $titre));

    // --- Recherche par titre (repli) ----------------------------------------
    $xmlTitle = $service->search(new TorznabQuery(search: $titre2), $jeton);

    $test->assert('titre : le torrent sans ID est trouvé', str_contains($xmlTitle, $titre2));

    // --- Recherche avec catégorie Newznab (2000 = Films) --------------------
    $xmlCat = $service->search(
        new TorznabQuery(search: $titre, tmdbId: 555555, categorySlugs: ['films']),
        $jeton,
    );

    $test->assert('cat 2000 : le torrent Films est trouvé', str_contains($xmlCat, $titre));

    // --- Saison et épisode ---------------------------------------------------
    $titreSerie = 'Torznab Serie S02E05 ' . bin2hex(random_bytes(2));
    $hash3 = bin2hex(random_bytes(20));
    $connection->execute(
        'INSERT INTO `torrents` (
            `category_id`, `uploader_id`, `title`, `info_hash`,
            `description`, `description_rendered`, `size_bytes`, `file_count`, `status`
         ) VALUES (:cat, :user, :titre, :hash, :desc, :descr, 1048576, 1, \'active\')',
        [
            'cat' => $categorieId, 'user' => $userId, 'titre' => $titreSerie,
            'hash' => $hash3, 'desc' => 'Serie', 'descr' => '<p>Serie</p>',
        ],
    );
    $torrentId3 = (int) $connection->lastInsertId();

    $xmlEp = $service->search(new TorznabQuery(search: 'Torznab Serie', season: 2, episode: 5), $jeton);
    $test->assert('season+ep : l\'épisode S02E05 est trouvé', str_contains($xmlEp, $titreSerie));

    $xmlEpAutre = $service->search(new TorznabQuery(search: 'Torznab Serie', season: 3, episode: 9), $jeton);
    $test->assert('season+ep : une autre saison ne remonte pas', !str_contains($xmlEpAutre, $titreSerie));

    $xmlSaison = $service->search(new TorznabQuery(search: 'Torznab Serie', season: 2), $jeton);
    $test->assert('season seule : la saison 2 est trouvée', str_contains($xmlSaison, $titreSerie));

    // --- Pagination ----------------------------------------------------------
    $page1 = $service->search(new TorznabQuery(limit: 1, offset: 0), $jeton);
    $page2 = $service->search(new TorznabQuery(limit: 1, offset: 1), $jeton);

    $test->same('pagination : une seule release par page', 1, substr_count($page1, '<item>'));
    $test->assert('pagination : offset annoncé', str_contains($page2, 'offset="1"'));
    $test->assert('pagination : la page 2 diffère de la page 1', $page1 !== $page2);

    // --- Filtre adulte -------------------------------------------------------
    // La préférence du porteur du jeton vaut dans l'API comme sur le site.
    $catAdulte = (int) $connection->scalar(
        'SELECT `id` FROM `torrent_categories` WHERE `is_adult` = 1 LIMIT 1'
    );

    if ($catAdulte > 0) {
        $titreAdulte = 'Torznab Adulte ' . bin2hex(random_bytes(3));
        $connection->execute(
            'INSERT INTO `torrents` (
                `category_id`, `uploader_id`, `title`, `info_hash`,
                `description`, `description_rendered`, `size_bytes`, `file_count`, `status`
             ) VALUES (:cat, :user, :titre, :hash, :desc, :descr, 2048, 1, \'active\')',
            [
                'cat' => $catAdulte, 'user' => $userId, 'titre' => $titreAdulte,
                'hash' => bin2hex(random_bytes(20)), 'desc' => 'Adulte',
                'descr' => '<p>Adulte</p>',
            ],
        );
        $torrentId4 = (int) $connection->lastInsertId();

        $visible = $service->search(new TorznabQuery(search: 'Torznab Adulte'), $jeton);
        $test->assert('adulte : visible sans la préférence', str_contains($visible, $titreAdulte));

        $masque = $service->search(
            new TorznabQuery(search: 'Torznab Adulte', hideAdult: true),
            $jeton,
        );
        $test->assert('adulte : masqué quand la préférence est active', !str_contains($masque, $titreAdulte));

        // Le total doit suivre le filtre, sinon la pagination annoncerait des
        // résultats que le membre ne recevra jamais.
        $test->assert('adulte : le total exclut aussi la release', str_contains($masque, 'total="0"'));

        // Le cache de la synchronisation RSS ne doit pas servir à un membre le
        // flux d'un autre : les deux préférences donnent deux entrées.
        // Vidé d'abord — une entrée posée plus haut dans ce test daterait
        // d'avant l'insertion, et on mesurerait sa péremption, pas la
        // séparation des clés.
        $cacheService->flush();

        $syncTout = $service->search(new TorznabQuery(), $jeton);
        $syncFiltre = $service->search(new TorznabQuery(hideAdult: true), $jeton);

        $test->assert('cache : la sync non filtrée contient la release', str_contains($syncTout, $titreAdulte));
        $test->assert('cache : la sync filtrée ne la contient pas', !str_contains($syncFiltre, $titreAdulte));

        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $torrentId4]);
    }

    // --- Recherche sans aucun match -----------------------------------------
    $xmlVide = $service->search(new TorznabQuery(search: 'zzz_inexistant_zzz'), $jeton);

    $test->assert('vide : RSS retourné même sans résultat', str_contains($xmlVide, '<rss'));
    $test->assert('vide : aucun item', !str_contains($xmlVide, '<item>'));
    $test->assert('vide : total à zéro', str_contains($xmlVide, 'total="0"'));

    // --- Middleware : apikey en query param ---------------------------------
    $cache = new FileCache($basePath . '/storage/cache', 'torznabtest' . bin2hex(random_bytes(3)));
    $contexte = new ApiContext();
    $middleware = new AuthenticateApiToken($tokens, new RateLimiter($cache), $contexte);

    $suivant = static fn (Request $r): Response => new Response('passé', 200);

    // Radarr/Sonarr envoient la clé dans ?apikey=
    $req = Request::create('GET', '/api/v1/torznab', ['apikey' => $jeton, 't' => 'caps'], [], []);

    $rep = $middleware->handle($req, $suivant);

    $test->same('apikey query : la requête passe', 200, $rep->status());
    $test->same('apikey query : le compte est lié', $userId, $contexte->userId());

    // Sans clé → 401
    $contexteVide = new ApiContext();
    $middlewareVide = new AuthenticateApiToken($tokens, new RateLimiter($cache), $contexteVide);
    $reqVide = Request::create('GET', '/api/v1/torznab', [], [], []);
    $repVide = $middlewareVide->handle($reqVide, $suivant);

    $test->same('sans apikey : 401', 401, $repVide->status());

    // Prowlarr (Generic Torznab) ajoute `/api` à l'adresse saisie : les deux chemins doivent répondre.
    $routesApi = (string) file_get_contents($basePath . '/routes/api.php');
    $test->assert('route /torznab', str_contains($routesApi, "get('/torznab', [TorznabController::class, 'index'])"));
    $test->assert('route /torznab/api (Prowlarr)', str_contains($routesApi, "get('/torznab/api', [TorznabController::class, 'index'])"));

    // --- Nettoyage -----------------------------------------------------------
    $connection->execute(
        'DELETE FROM `torrents` WHERE `id` IN (:a, :b, :c)',
        ['a' => $torrentId, 'b' => $torrentId2, 'c' => $torrentId3],
    );
    $connection->execute('DELETE FROM `api_tokens` WHERE `user_id` = :id', ['id' => $userId]);
    $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    if ($hebdo !== null) {
        $connection->execute(
            "UPDATE `settings` SET `value` = :value WHERE `key` = 'torrent.freeleech_weekly'",
            ['value' => $hebdo['value']],
        );
    }
};
