<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;
use AtlasTorrent\Services\Torrent\TmdbLookupService;

/**
 * Fiche TMDB interrogée par le serveur pour la publication API.
 *
 * Ce qui compte : la bonne fiche est trouvée à partir d'un nom de release, la
 * clé du site ne sort jamais dans le résultat, le cache évite de rappeler TMDB
 * pour la même œuvre, et le quota par compte tient.
 */
return static function (TestRunner $test): void {
    $test->suite('Fiche TMDB pour la publication API');

    $test->same(
        'le codec audio stéréo ne pollue pas la recherche de la série',
        ['Dragon Ball Super Beerus', null],
        (new ReleaseNameParser())->normalize(
            'Dragon.Ball.Super.Beerus.S01E10.VOSTFR.1080p.CR.WEB-DL.8bits.AAC2.0.H264',
            120,
        ),
    );

    // Le numéro de suite qui précède l'année fait partie du titre.
    $parseur = new ReleaseNameParser();
    $test->same(
        'suite : le 3 de Child\'s Play 3 est conservé',
        ["Child's Play 3", 1991],
        $parseur->normalize('Child\'s.Play.3.1991.MULTi.VFF.1080p.BluRay.REMUX.DTS.H264', 120),
    );
    $test->same('suite en x.0 : Ralph 2.0', ['Ralph 2.0', 2018], $parseur->normalize('Ralph.2.0.2018.MULTi.VFF.1080p.10bit.HDLight.BluRay.x265.HE-AAC.5.1.-.QTZ.Ralph.Breaks.the.Internet', 120));
    $test->same('codec H.264 avec point : Chicago Fire', ['Chicago Fire', null], $parseur->normalize('Chicago.Fire.S15E05.VOSTFR.1080p.AMZN.WEB-DL.DDP5.1.H.264-NOTAG', 120));
    $test->same('codec H.265 avec point : film', ['Cliffhanger', 1993], $parseur->normalize('Cliffhanger.1993.MULTi.VFF.2160p.WEB-DL.DDP5.1.H.265-GRP', 120));
    $test->same('canaux après l’année : jamais dans le titre', ['Despicable Me 4', 2024], $parseur->normalize('Despicable.Me.4.2024.MULTi.VFQ.1080p.WEB.DDP5.1.H265-FW', 120));
    $test->same('titre numérique : 9-1-1', ['9 1 1', null], $parseur->normalize('9.1.1.S10E01.FASTSUB.VOSTFR.1080p.AMZN.WEB-DL.DDP5.1.H.264-NOTAG', 120));
    $test->same('titre numérique : 24 saison', ['24', null], $parseur->normalize('24.S01E01.MULTi.1080p.WEB.H264-GRP', 120));
    $test->same('suite : Rocky 4', ['Rocky 4', 1985], $parseur->normalize('Rocky.4.1985.MULTi.1080p.BluRay.x264-GRP', 120));
    $test->same('un nombre isolé ailleurs reste retiré', ['Green Room', 2016], $parseur->normalize('Green.07.Room.2016.MULTi.1080p-GRP', 120));
    $test->same('« Final » dans le titre est conservé', ['Final Destination Bloodlines', 2025], $parseur->normalize('Final.Destination.Bloodlines.2025.MULTi.VF2.1080p.WEBRip.EAC3.5.1.x265-TyHD', 120));
    $test->same('« The Final Countdown » aussi', ['The Final Countdown', 1980], $parseur->normalize('The.Final.Countdown.1980.MULTi.1080p.BluRay.x264-GRP', 120));
    $test->same('titre d\'épisode retiré, année conservée', ['Chicago Fire', 2012], $parseur->normalize('Chicago.Fire.S15E01.NewBlood.2012.VOSTFR.1080p.WEBRIP.EAC3.x264-CAKES', 120));
    $test->same('« FiNAL » d\'épisode retiré', ['South Park', null], $parseur->normalize('South.Park.S29E06.FiNAL.VOSTFR.2160p.SDR.ATV.WEB-DL.DDP5.1.H265-GRP', 120));
    $test->same('titre d\'épisode long retiré', ['Percy Jackson and the Olympians', null], $parseur->normalize('Percy.Jackson.and.the.Olympians.S03E07.FiNAL.I.Put.on.a.Show.MULTi.1080p.WEB.H264-GRP', 120));
    $test->same('saison complète : le titre seul', ['Marshals', null], $parseur->normalize('Marshals.S02E05.MULTi.VFF.2160p.DV.HDR10p.WEB.EAC3.5.1.x265-GRP', 120));
    $test->same('nombre en tête conservé : 28 Days Later', ['28 Days Later', 2002], $parseur->normalize('28.Days.Later.2002.MULTi.1080p.WEB.H265-SUPPLY', 120));
    $test->same('nombre en tête conservé : 12 Years a Slave', ['12 Years a Slave', 2013], $parseur->normalize('12.Years.a.Slave.2013.MULTi.1080p.BluRay.x264-GRP', 120));
    $test->same('le titre sans suite ne change pas', ['The Matrix', 1999], $parseur->normalize('The.Matrix.1999.MULTi.1080p.BluRay.x264-GRP', 120));

    $basePath = dirname(__DIR__, 2);
    $config = new Config($basePath . '/config');
    $config->load();
    $config->set('suggestions.tmdb.api_key', 'cle-secrete-du-site');
    $config->set('suggestions.api.lookups_per_hour', 3);

    $http = new class implements HttpClientInterface {
        /** @var array<string, array{ok: bool, status: int, body: string}> */
        public array $routes = [];

        /** @var list<string> */
        public array $urls = [];

        public function get(string $url, array $headers = []): array
        {
            $this->urls[] = $url;

            foreach ($this->routes as $needle => $reponse) {
                if (str_contains($url, $needle)) {
                    return $reponse;
                }
            }

            return ['ok' => false, 'status' => 404, 'body' => ''];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return array_map(fn (string $url): array => $this->get($url, $headers), $urls);
        }

        public function post(string $url, array $payload, array $headers = []): array
        {
            return ['ok' => false, 'status' => 405, 'body' => ''];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => false, 'status' => 405, 'body' => ''];
        }
    };

    $ok = static fn (string $body): array => ['ok' => true, 'status' => 200, 'body' => $body];

    $http->routes['search/movie'] = $ok('{"results":[{"id":603,"title":"Matrix"}]}');
    $http->routes['movie/603'] = $ok(json_encode([
        'id' => 603,
        'title' => 'Matrix',
        'original_title' => 'The Matrix',
        'release_date' => '1999-03-30',
        'overview' => 'Un pirate informatique découvre la vraie nature de son monde.',
        'genres' => [['id' => 28, 'name' => 'Action'], ['id' => 878, 'name' => 'Science-Fiction']],
        'imdb_id' => 'tt0133093',
        'poster_path' => '/affiche.jpg',
        'backdrop_path' => '/fond.jpg',
        'credits' => [
            'cast' => [['name' => 'Keanu Reeves'], ['name' => 'Laurence Fishburne']],
            'crew' => [['name' => 'Lana Wachowski', 'job' => 'Director'], ['name' => 'Quelqu’un', 'job' => 'Producer']],
        ],
    ]));

    $limiter = new RateLimiter(new ArrayCache());
    $service = new TmdbLookupService(
        $config,
        $http,
        new ArrayCache(),
        $limiter,
        new ReleaseNameParser(),
        new SuggestionFactory(),
        new Logger($basePath . '/storage/logs', 'critical'),
    );

    $fiche = $service->lookup(1, 'The.Matrix.1999.MULTi.1080p.BluRay.x264-GRP', 'movie');

    $test->same('film trouvé', TmdbLookupService::APPLIED, $fiche['status']);
    $test->same('id TMDB', 603, $fiche['id'] ?? null);
    $test->same('id IMDb', 'tt0133093', $fiche['imdb_id'] ?? null);
    $test->same('année', 1999, $fiche['year'] ?? null);
    $test->same('genres traduits pour le site', ['Action', 'Science-fiction'], $fiche['genres'] ?? null);
    $test->same('réalisation', ['Lana Wachowski'], $fiche['crew'] ?? null);
    $test->same('affiche', 'https://image.tmdb.org/t/p/w500/affiche.jpg', $fiche['poster'] ?? null);
    $test->assert('balises de release retirées de la recherche', !str_contains($http->urls[0], '1080p'));
    $test->assert('la clé part bien vers TMDB', str_contains($http->urls[0], 'api_key=cle-secrete-du-site'));
    $test->assert(
        'la clé n’apparaît nulle part dans le résultat',
        !str_contains((string) json_encode($fiche), 'cle-secrete'),
    );

    $description = $service->description($fiche);
    $test->assert('description : titre et année', str_contains($description, '**Matrix** (1999)'));
    $test->assert('description : titre original', str_contains($description, 'The Matrix'));
    $test->assert('description : synopsis', str_contains($description, 'vraie nature'));
    $test->assert('description : casting', str_contains($description, 'Keanu Reeves, Laurence Fishburne'));
    $test->assert('description : assez longue pour être acceptée', mb_strlen($description) >= 20);

    // --- Cache ---------------------------------------------------------------
    $appels = count($http->urls);
    $service->lookup(1, 'The.Matrix.1999.MULTi.1080p.BluRay.x264-GRP', 'movie');
    $test->same('même œuvre : réponse du cache, aucun appel', $appels, count($http->urls));

    // --- Identifiant fourni : pas de recherche ---------------------------------
    $http->urls = [];
    $service->lookup(2, 'peu importe', 'movie', 603);
    $test->assert('id fourni : aucune recherche', array_filter($http->urls, static fn (string $u): bool => str_contains($u, 'search/')) === []);

    // --- Introuvable, hors champ, quota, sans clé ------------------------------
    $http->routes['search/movie'] = $ok('{"results":[]}');
    $test->same('rien trouvé', TmdbLookupService::NOT_FOUND, $service->lookup(1, 'Titre.Inexistant.2020', 'movie')['status']);
    $test->same('musique : hors champ', TmdbLookupService::NOT_APPLICABLE, $service->lookup(2, 'Album', 'music')['status']);
    $test->same('quota par compte atteint', TmdbLookupService::QUOTA, $service->lookup(1, 'Autre.Film.2021', 'movie')['status']);
    $test->same('quota propre à chaque compte', TmdbLookupService::NOT_FOUND, $service->lookup(3, 'Autre.Film.2021', 'movie')['status']);

    $http->routes['search/movie'] = ['ok' => false, 'status' => 503, 'body' => ''];
    $test->same('TMDB en panne : indisponible', TmdbLookupService::UNAVAILABLE, $service->lookup(4, 'Encore.Un.Film', 'movie')['status']);

    // --- Mauvaise œuvre retenue (Green Room → Soleil vert) ---------------------
    // Le nom portait « E-AC3 » et « Dread-Team » : la requête devenait
    // « Green Room E Dread », et l'essai « Green Room E » sans année renvoyait
    // d'abord Soleil vert (1973), publié tel quel.
    $http->routes = [];
    $http->urls = [];
    $http->routes['primary_release_year'] = $ok('{"results":[]}');
    $http->routes['search/movie'] = $ok('{"results":['
        . '{"id":12101,"title":"Soleil vert","release_date":"1973-04-19"},'
        . '{"id":313922,"title":"Green Room","release_date":"2016-04-27"}]}');
    $http->routes['movie/313922'] = $ok('{"id":313922,"title":"Green Room","release_date":"2016-04-27"}');
    $http->routes['movie/12101'] = $ok('{"id":12101,"title":"Soleil vert","release_date":"1973-04-19"}');

    $green = $service->lookup(20, 'Green.Room.2016.MULTi.VFF.1080p.BluRay.E-AC3-5.1.x265-Dread-Team', 'movie');

    $test->same('balises et groupe après l\'année hors de la requête', true, str_contains($http->urls[0] ?? '', 'query=Green+Room&'));
    $test->same('sans année côté TMDB : l\'œuvre de la bonne année est retenue', 313922, $green['id'] ?? null);

    // Autre titre : le cache garde la réponse de la recherche précédente.
    $http->routes['search/movie'] = $ok('{"results":[{"id":12101,"title":"Soleil vert","release_date":"1973-04-19"}]}');
    $test->same(
        'aucune œuvre de la bonne année : rien plutôt qu\'une fiche fausse',
        TmdbLookupService::NOT_FOUND,
        $service->lookup(21, 'Green.Hall.2016.MULTi.1080p-GRP', 'movie')['status'],
    );

    // Dernier mot faux dans le nom (« De » pour « To ») : accepté seulement si
    // la bonne année et un seul candidat.
    $http->routes['search/movie'] = $ok('{"results":[{"id":77777,"title":"Dumb and Dumber To","release_date":"2014-11-12"}]}');
    $http->routes['movie/77777'] = $ok('{"id":77777,"title":"Dumb and Dumber To","release_date":"2014-11-12"}');
    $test->same(
        'dernier mot faux : le film de la même année est retenu',
        77777,
        $service->lookup(40, 'Dumb.and.Dumber.De.2014.MULTi.1080p.BluRay.x264-GRP', 'movie')['id'] ?? null,
    );
    $test->same(
        'dernier mot faux, autre année : rien',
        TmdbLookupService::NOT_FOUND,
        $service->lookup(41, 'Dumb.and.Dumber.De.2010.MULTi.1080p.BluRay.x264-GRP', 'movie')['status'],
    );
    $http->routes['search/movie'] = $ok('{"results":[{"id":77777,"title":"Big Fish Tale","release_date":"2003-12-25"},{"id":77778,"title":"Big Fish Tail","release_date":"2003-12-25"}]}');
    $test->same(
        'dernier mot faux, deux candidats : rien plutôt qu\'un choix au hasard',
        TmdbLookupService::NOT_FOUND,
        $service->lookup(42, 'Big.Fish.Tall.2003.MULTi.1080p.BluRay.x264-GRP', 'movie')['status'],
    );
    $http->routes['search/movie'] = $ok('{"results":[{"id":77779,"title":"Dumb Movie","release_date":"2014-01-01"}]}');
    $test->same(
        'titre de deux mots : jamais de rapprochement',
        TmdbLookupService::NOT_FOUND,
        $service->lookup(43, 'Dumb.Test.2014.MULTi.1080p.BluRay.x264-GRP', 'movie')['status'],
    );

    // Un nom de release s'ecrit sans accent la ou TMDB repond avec : sans
    // neutralisation, le bon resultat etait rejete et tous les titres
    // francais accentues finissaient en « aucune fiche ».
    $http->routes['search/movie'] = $ok('{"results":[{"id":1351046,"title":"L\'offre ind\u00e9cente","release_date":"2025-09-05"}]}');
    $http->routes['movie/1351046'] = $ok('{"id":1351046,"title":"L\'offre ind\u00e9cente","release_date":"2025-09-05"}');
    $test->same(
        'titre accentue trouve depuis un nom sans accent',
        1351046,
        $service->lookup(31, 'L.offre.indecente.2025.VFF.1080p.WEB-DL.H265-GRP', 'movie')['id'] ?? null,
    );

    // « & » chez TMDB, « and » dans la release ; « Spider-Man » chez TMDB,
    // « SpiderMan » dans la release.
    $http->routes = [
        'search/movie' => $ok('{"results":[{"id":533535,"title":"Deadpool & Wolverine","release_date":"2024-07-24"}]}'),
        'movie/533535' => $ok('{"id":533535,"title":"Deadpool & Wolverine","release_date":"2024-07-24"}'),
    ];
    $test->same('« & » reconnu comme « and »', 533535, $service->lookup(41, 'Deadpool.and.Wolverine.2024.MULTi.VF2.1080p.10bit.WEBRip-GRP', 'movie')['id'] ?? null);
    $http->routes = [
        'search/movie' => $ok('{"results":[{"id":558,"title":"Spider-Man 2","release_date":"2004-06-25"}]}'),
        'movie/558' => $ok('{"id":558,"title":"Spider-Man 2","release_date":"2004-06-25"}'),
    ];
    $test->same('« Spider-Man » reconnu depuis « SpiderMan »', 558, $service->lookup(42, 'SpiderMan.2.2004.MULTi.BluRay.1080p.H265.AAC.NoTag', 'movie')['id'] ?? null);

    // Child's Play 3 : le titre français de TMDB est « Chucky 3 », le titre
    // original « Child's Play 3 » porte la correspondance.
    $http->routes = [
        'search/movie' => $ok('{"results":[{"id":10223,"title":"Chucky 3","original_title":"Child\'s Play 3","release_date":"1991-08-30","vote_count":900},{"id":9987,"title":"Chucky","original_title":"Child\'s Play","release_date":"1988-11-09","vote_count":3000}]}'),
        'movie/10223' => $ok('{"id":10223,"title":"Chucky 3","original_title":"Child\'s Play 3","release_date":"1991-08-30"}'),
    ];
    $chucky = $service->lookup(34, 'Child\'s.Play.3.1991.MULTi.VFF.1080p.BluRay.REMUX.DTS.H264', 'movie');
    $test->same('Child\'s Play 3 : fiche retrouvée avec le titre complet', 10223, $chucky['id'] ?? null);

    // Apostrophe perdue dans le nom de release, apostrophe typographique chez TMDB.
    $http->routes = [
        'search/movie' => $ok('{"results":[{"id":77,"title":"Child\u2019s Play 2","release_date":"1990-11-09"}]}'),
        'movie/77' => $ok('{"id":77,"title":"Child\u2019s Play 2","release_date":"1990-11-09"}'),
    ];
    $test->same(
        'apostrophe perdue : même œuvre',
        77,
        $service->lookup(35, 'Childs.Play.2.1990.MULTi.1080p.BluRay.x264-GRP', 'movie')['id'] ?? null,
    );

    // Rien en français : l'anglais est tenté en dernier.
    $http->urls = [];
    $http->routes = [
        'language=en-US' => $ok('{"results":[{"id":55,"title":"Hocus Pocus","release_date":"1993-07-16"}]}'),
        'movie/55' => $ok('{"id":55,"title":"Hocus Pocus","release_date":"1993-07-16"}'),
        'search/movie' => $ok('{"results":[]}'),
    ];
    $test->same(
        'repli en anglais quand le français ne trouve rien',
        55,
        $service->lookup(36, 'Hocus.Pocus.1993.MULTi.1080p.BluRay.x264-GRP', 'movie')['id'] ?? null,
    );

    $http->routes = [
        'language=fr-FR&primary_release_year=2017&query=Coco' => $ok('{"results":[]}'),
        'language=fr-FR&query=Coco' => $ok('{"results":[]}'),
        'search/movie' => $ok('{"results":[{"id":999999,"title":"Coco","release_date":"2017-06-01","vote_count":4},{"id":354912,"title":"Coco","release_date":"2017-11-22","vote_count":12000}]}'),
        'movie/354912' => $ok('{"id":354912,"title":"Coco","release_date":"2017-11-22","genres":[{"id":16,"name":"Animation"}],"poster_path":"/coco.jpg"}'),
    ];
    $coco = $service->lookup(32, 'Coco.2017.MULTI.2160p.BluRay.HDR.REMUX.HEVC.TRUEHD.Atmos-M4eg.mkv', 'movie');
    $test->same('repli sur la langue du formulaire et homonyme marginal', 354912, $coco['id'] ?? null);
    $test->same('genres récupérés avec la fiche', ['Animation'], $coco['genres'] ?? []);
    $test->same('affiche récupérée avec la fiche', 'https://image.tmdb.org/t/p/w500/coco.jpg', $coco['poster'] ?? null);

    $http->routes['search/movie'] = $ok('{"results":[{"id":1,"title":"Homonyme","release_date":"2017-06-01","vote_count":800},{"id":2,"title":"Homonyme","release_date":"2017-11-22","vote_count":900}]}');
    $test->same('deux homonymes crédibles restent ambigus', TmdbLookupService::NOT_FOUND,
        $service->lookup(33, 'Homonyme.2017.1080p', 'movie')['status']);

    $http->routes['search/tv'] = $ok('{"results":[{"id":12971,"name":"Dragon Ball Z","first_air_date":"1989-04-26"},{"id":12609,"name":"Dragon Ball","first_air_date":"1986-02-26"}]}');
    $http->routes['tv/12609'] = $ok('{"id":12609,"name":"Dragon Ball","first_air_date":"1986-02-26"}');
    $test->same('Dragon Ball exact', 12609, $service->lookup(22, 'Dragon.Ball.INTEGRALE.MULTi.1080p.BDRip.x264-LILAS', 'tv')['id'] ?? null);
    $http->routes['search/tv'] = $ok('{"results":[{"id":12971,"name":"Dragon Ball Z","first_air_date":"1989-04-26"}]}');
    $test->same('pas de suite incorrecte', TmdbLookupService::NOT_FOUND, $service->lookup(23, 'Dragon.Ball.1989.MULTi.1080p', 'tv')['status']);
    $episodes = array_map(static fn ($n) => ['path' => sprintf('Season 01/Dragon.Ball.E%03d.mkv', $n)], range(1, 153));
    $pack = \AtlasTorrent\Services\Api\TmdbEnrichment::verifiedPack($episodes, [1 => 31, 2 => 50, 3 => 72], true);
    $test->same('intégrale à numérotation absolue', 'serie-complete', $pack);
    $test->same('épisode manquant : aucune intégrale', null, \AtlasTorrent\Services\Api\TmdbEnrichment::verifiedPack(array_slice($episodes, 1), [1 => 31, 2 => 50, 3 => 72], true));
    $season = array_map(static fn ($n) => ['path' => sprintf('Show.S01E%02d.mkv', $n)], range(1, 13));
    $test->same('saison de 13 épisodes', 'saison-complete', \AtlasTorrent\Services\Api\TmdbEnrichment::verifiedPack($season, [1 => 13], false));
    $test->same(
        'images à rapporter : affiche puis fond, sans trou',
        ['https://image.tmdb.org/t/p/w500/a.jpg', 'https://image.tmdb.org/t/p/w780/b.jpg'],
        TmdbLookupService::imageUrls(['poster' => 'https://image.tmdb.org/t/p/w500/a.jpg', 'backdrop' => 'https://image.tmdb.org/t/p/w780/b.jpg']),
    );
    $test->same('images à rapporter : fond seul', ['https://image.tmdb.org/t/p/w780/b.jpg'], TmdbLookupService::imageUrls(['poster' => null, 'backdrop' => 'https://image.tmdb.org/t/p/w780/b.jpg']));
    $test->same('images à rapporter : aucune', [], TmdbLookupService::imageUrls(['poster' => null, 'backdrop' => null]));
    $config->set('suggestions.tmdb.api_key', '');
    $test->same('sans clé : indisponible', TmdbLookupService::UNAVAILABLE, $service->lookup(5, 'Matrix', 'movie')['status']);
};

