<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\Api\TorrentSubmissionController;
use AtlasTorrent\Controllers\Api\V1Controller;
use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Middleware\AuthenticateApiToken;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\Api\TmdbEnrichment;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\Torrent\UploadEligibilityService;

/**
 * API de publication : ce qu'un outil d'envoi doit pouvoir lire, et ce qui
 * l'arrête.
 *
 * - `/api/v1/categories` donne l'identifiant de chaque catégorie et ses
 *   groupes d'attributs, obligatoires ou non, avec les identifiants d'options ;
 * - seul un jeton créé avec la portée `upload` publie ;
 * - les envois sont plafonnés par minute et par compte.
 *
 * Les contrôleurs sont construits par le conteneur réel : un défaut de câblage
 * casserait ici, pas en production.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('API de publication (ignoré — base injoignable)');

        return;
    }

    $test->suite('API de publication');

    $config = $container->make(Config::class);
    $tokens = $container->make(ApiTokenService::class);

    // Compteurs en mémoire : la suite ne doit ni lire ni laisser de traces
    // dans le cache de l'instance.
    $container->instance(CacheInterface::class, new ArrayCache());
    $container->instance(RateLimiter::class, new RateLimiter(new ArrayCache()));

    // TMDB simulé : aucun appel ne sort sur le réseau.
    $container->instance(HttpClientInterface::class, new class implements HttpClientInterface {
        public function get(string $url, array $headers = []): array
        {
            $corps = match (true) {
                str_contains($url, 'search/movie') => ['results' => [['id' => 603, 'title' => 'Matrix']]],
                str_contains($url, 'movie/603') => [
                    'id' => 603, 'title' => 'Matrix', 'release_date' => '1999-03-30',
                    'overview' => 'Un pirate informatique découvre la vraie nature de son monde.',
                    'genres' => [['id' => 28], ['id' => 878]], 'imdb_id' => 'tt0133093',
                ],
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
    $config->set('suggestions.tmdb.api_key', 'cle-de-test');

    $creerCompte = static function (string $role) use ($connection): int {
        $username = 'apipub_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $role,
            ],
        );

        return (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );
    };

    $membre = $creerCompte('member');
    $nouveau = $creerCompte('newcomer');
    $proprietaire = $creerCompte('owner');

    try {
        // --- Portées à la création ------------------------------------------
        $lecture = $tokens->create($membre, 'Lecture seule');
        $envoi = $tokens->create($membre, 'Outil d’envoi', ['upload', 'admin', 'upload']);

        $test->same('jeton sans case cochée : aucune portée', [], $lecture['scopes']);
        $test->same('portée inconnue ignorée, doublon fusionné', ['upload'], $envoi['scopes']);
        $test->same('la portée est relue à l’authentification', ['upload'], $tokens->resolve($envoi['token'])['scopes'] ?? null);
        $test->same('jeton de lecture : aucune portée relue', [], $tokens->resolve($lecture['token'])['scopes'] ?? null);

        $parNom = [];
        foreach ($tokens->activeFor($membre) as $actif) {
            $parNom[$actif['name']] = $actif['scopes'];
        }
        $test->same('la liste des jetons affiche la portée', ['upload'], $parNom['Outil d’envoi'] ?? null);

        // Un jeton antérieur à la migration a une colonne vide : il perd le droit de publier.
        $connection->execute(
            'UPDATE `api_tokens` SET `scopes` = \'\' WHERE `user_id` = :id AND `name` = :n',
            ['id' => $membre, 'n' => 'Lecture seule'],
        );
        $test->same('ancien jeton : aucune portée', [], $tokens->resolve($lecture['token'])['scopes'] ?? null);

        // Un jeton existant reçoit le droit de publier sans être recréé.
        $idLecture = (int) $connection->scalar(
            'SELECT `id` FROM `api_tokens` WHERE `user_id` = :id AND `name` = :n',
            ['id' => $membre, 'n' => 'Lecture seule'],
        );
        $tokens->setScope($idLecture, $membre, 'upload', true);
        $test->same('portée accordée à un jeton existant', ['upload'], $tokens->resolve($lecture['token'])['scopes'] ?? null);
        $tokens->setScope($idLecture, $membre, 'upload', false);
        $test->same('portée retirée', [], $tokens->resolve($lecture['token'])['scopes'] ?? null);
        $test->throws(
            'le jeton d’un autre compte ne se modifie pas',
            AtlasTorrent\Core\Exceptions\ForbiddenException::class,
            static fn () => $tokens->setScope($idLecture, $nouveau, 'upload', true),
        );

        // --- Le middleware transmet la portée -------------------------------
        $authentifier = static function (string $jeton) use ($tokens): ApiContext {
            $contexte = new ApiContext();
            (new AuthenticateApiToken($tokens, new RateLimiter(new ArrayCache()), $contexte))->handle(
                Request::create('GET', '/api/v1/moi', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $jeton]),
                static fn (Request $r): Response => new Response('ok', 200),
            );

            return $contexte;
        };

        $test->assert('jeton d’envoi : portée upload dans le contexte', $authentifier($envoi['token'])->hasScope('upload'));
        $test->assert('jeton de lecture : pas de portée upload', !$authentifier($lecture['token'])->hasScope('upload'));
        $test->assert('contexte vide : aucune portée', !(new ApiContext())->hasScope('upload'));

        // --- Catégories ------------------------------------------------------
        $categoriesPour = static function (int $userId) use ($container): array {
            $container->make(ApiContext::class)->bind($userId);
            $reponse = $container->make(V1Controller::class)->categories();

            return json_decode($reponse->content(), true)['items'] ?? [];
        };

        $items = $categoriesPour($membre);
        $test->assert('des catégories sont listées', $items !== []);
        $test->assert('chaque catégorie porte un id entier', array_filter(
            $items,
            static fn (array $c): bool => !is_int($c['id'] ?? null),
        ) === []);

        $attendus = array_map('intval', array_column($connection->select(
            'SELECT `id` FROM `torrent_categories` WHERE `is_active` = 1 ORDER BY `id`',
        ), 'id'));
        $listes = array_column($items, 'id');
        sort($listes);
        $test->same('les ids sont ceux de la base', $attendus, $listes);

        $avecObligatoire = (int) $connection->scalar(
            'SELECT g.`category_id` FROM `torrent_attribute_groups` g
             JOIN `torrent_categories` c ON c.`id` = g.`category_id`
             WHERE g.`is_required` = 1 AND c.`is_active` = 1 AND (c.`upload_permission` IS NULL OR c.`upload_permission` = \'\')
             ORDER BY g.`category_id` LIMIT 1',
        );

        if ($avecObligatoire > 0) {
            $categorie = array_values(array_filter($items, static fn (array $c): bool => $c['id'] === $avecObligatoire))[0];
            $obligatoires = array_values(array_filter($categorie['attributes'], static fn (array $g): bool => $g['required']));
            $groupeId = (int) $connection->scalar(
                'SELECT `id` FROM `torrent_attribute_groups`
                 WHERE `category_id` = :c AND `is_required` = 1 ORDER BY `position`, `id` LIMIT 1',
                ['c' => $avecObligatoire],
            );
            $test->assert('les groupes obligatoires sont marqués', $obligatoires !== []);
            $test->same('le groupe porte son id', $groupeId, $obligatoires[0]['id']);
            $test->same(
                'le champ multipart est indiqué',
                'attributes[' . $obligatoires[0]['slug'] . '][]',
                $obligatoires[0]['field'],
            );
            $optionId = (int) $connection->scalar(
                'SELECT `id` FROM `torrent_attribute_values` WHERE `group_id` = :g ORDER BY `position`, `id` LIMIT 1',
                ['g' => $groupeId],
            );
            $test->same('les options portent leur id', $optionId, $obligatoires[0]['options'][0]['id'] ?? null);
            $test->assert('un membre peut publier dans une catégorie ouverte', $categorie['can_upload']);
        }

        $reservee = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_categories` WHERE `is_active` = 1 AND `upload_permission` = \'admin.access\' LIMIT 1',
        );

        if ($reservee > 0) {
            $categorie = array_values(array_filter($items, static fn (array $c): bool => $c['id'] === $reservee))[0];
            $test->assert('une catégorie réservée est marquée non publiable', !$categorie['can_upload']);
        }

        $test->assert(
            'un compte sans droit de publier ne peut publier nulle part',
            array_filter($categoriesPour($nouveau), static fn (array $c): bool => $c['can_upload']) === [],
        );

        // --- Publication ------------------------------------------------------
        $publier = static function (int $userId, array $scopes) use ($container): Response {
            $container->make(ApiContext::class)->bind($userId, $scopes);

            return $container->make(TorrentSubmissionController::class)
                ->store(Request::create('POST', '/api/v1/torrents'));
        };
        $corps = static fn (Response $r): array => json_decode($r->content(), true) ?? [];

        $config->set('app.api_torrent_submission', false);
        $test->same('fonction désactivée : 404', 404, $publier($membre, ['upload'])->status());

        $config->set('app.api_torrent_submission', true);
        $config->set('app.api_upload_per_minute', 2);

        $refus = $publier($membre, []);
        $test->same('jeton sans portée upload : 403', 403, $refus->status());
        $test->same('jeton sans portée upload : code explicite', 'portee_insuffisante', $corps($refus)['error'] ?? null);

        // La portée vaut aussi pour le staff : un jeton du propriétaire sans
        // la portée ne publie pas.
        $test->same('staff sans portée : refusé aussi', 'portee_insuffisante', $corps($publier($proprietaire, []))['error'] ?? null);

        // La migration 0122 rend la portée aux jetons existants du staff, et à eux seuls.
        $ancienStaff = $tokens->create($proprietaire, 'Ancien jeton staff');
        $ancienMembre = $tokens->create($nouveau, 'Ancien jeton membre');
        (require dirname(__DIR__, 2) . '/database/migrations/0122_grant_upload_scope_to_staff_tokens.php')->up($connection);
        $test->same('migration : jeton staff existant autorisé', ['upload'], $tokens->resolve($ancienStaff['token'])['scopes'] ?? null);
        $test->same('migration : jeton non staff inchangé', [], $tokens->resolve($ancienMembre['token'])['scopes'] ?? null);

        $vide = $publier($membre, ['upload']);
        $test->same('jeton avec portée : la demande est examinée (422 sans fichier)', 422, $vide->status());
        $test->same('les champs manquants sont détaillés', 'champs_invalides', $corps($vide)['error'] ?? null);

        $publier($membre, ['upload']);
        $trop = $publier($membre, ['upload']);
        $test->same('au-delà de la limite par minute : 429', 429, $trop->status());
        $test->same('la limite a un code explicite', 'trop_de_publications', $corps($trop)['error'] ?? null);
        $test->same('Retry-After indique l’attente', '60', $trop->headers()['retry-after'] ?? null);

        $test->same(
            'la limite est propre à chaque compte',
            403,
            $publier($nouveau, ['upload'])->status(),
        );

        // --- Nouveau membre : délai avant de pouvoir publier --------------------
        $refusNouveau = $publier($nouveau, ['upload']);
        $test->same('nouveau membre : code explicite', 'nouveau_membre', $corps($refusNouveau)['error'] ?? null);
        $attente = (int) ($corps($refusNouveau)['wait_seconds'] ?? 0);
        $test->assert('nouveau membre : environ 48 h à attendre', $attente > 47 * 3600 && $attente <= 49 * 3600);
        $test->assert('nouveau membre : date de passage donnée', is_string($corps($refusNouveau)['available_at'] ?? null));
        $test->assert('nouveau membre : message avec le temps restant', preg_match('/publier dans \d+ j/u', (string) ($corps($refusNouveau)['message'] ?? '')) === 1);
        $test->same('nouveau membre : grade renvoyé', 'newcomer', $corps($refusNouveau)['role']['name'] ?? null);

        $eligibilite = $container->make(UploadEligibilityService::class);
        $test->assert('membre : publication permise', $eligibilite->check($membre)['allowed']);

        $container->make(ApiContext::class)->bind($membre, ['upload']);
        $moi = $corps($container->make(V1Controller::class)->me());
        $test->same('/moi : grade', 'member', $moi['role']['name'] ?? null);
        $test->same('/moi : peut publier', true, $moi['upload']['allowed'] ?? null);
        $test->same('/moi : portées du jeton', ['upload'], $moi['token_scopes'] ?? null);
        $test->same('/moi : ce jeton peut publier', true, $moi['token_can_upload'] ?? null);

        // Veldra Upload construit ses .torrent avec ces adresses : un jeton
        // limité à la publication doit les recevoir, clé du compte comprise.
        $passkeyMembre = (string) $container->make(UserCredentialRepository::class)->passkey($membre);
        $annonces = $moi['announce_urls'] ?? [];
        $test->assert('/moi : adresses d’annonce fournies au jeton de publication', is_array($annonces) && $annonces !== []);
        $test->assert(
            '/moi : chaque adresse porte la clé du compte',
            $passkeyMembre !== '' && array_filter(
                (array) $annonces,
                static fn (mixed $url): bool => !is_string($url) || !str_ends_with($url, '/' . $passkeyMembre),
            ) === [],
        );

        $container->make(ApiContext::class)->bind($membre, []);
        $test->same('/moi : jeton sans portée signalé', false, $corps($container->make(V1Controller::class)->me())['token_can_upload'] ?? null);

        $container->make(ApiContext::class)->bind($proprietaire, []);
        $test->same('/moi staff : grade staff', true, $corps($container->make(V1Controller::class)->me())['role']['staff'] ?? null);

        $container->make(ApiContext::class)->bind($nouveau, []);
        $moiNouveau = $corps($container->make(V1Controller::class)->me());
        $test->same('/moi nouveau : ne peut pas publier', false, $moiNouveau['upload']['allowed'] ?? null);
        $test->same('/moi nouveau : raison', 'nouveau_membre', $moiNouveau['upload']['reason'] ?? null);
        $test->assert('/moi nouveau : secondes restantes', ($moiNouveau['upload']['wait_seconds'] ?? 0) > 0);

        // Délai écoulé : la promotion s'applique dès la consultation, sans
        // attendre la tâche planifiée.
        $connection->execute(
            'UPDATE `users` SET `created_at` = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE `id` = :id',
            ['id' => $nouveau],
        );
        $apres = $eligibilite->check($nouveau);
        $test->assert('après 48 h : publication permise', $apres['allowed']);
        $test->same('après 48 h : passé membre', 'member', $apres['role']['name']);
        $test->same('durée lisible', '1 h 05 min', UploadEligibilityService::duration(3900));
        $test->same('durée lisible en jours', '2 j', UploadEligibilityService::duration(172800));

        // --- Fiche TMDB demandée par le client -------------------------------
        $config->set('app.api_upload_per_minute', 100);
        $films = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` WHERE `slug` = \'films\'');
        $genres = array_map('intval', array_column($connection->select(
            'SELECT v.`id` FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE g.`category_id` = :c AND g.`slug` = \'genre\' AND v.`name` IN (\'Action\', \'Science-fiction\')
             ORDER BY v.`id`',
            ['c' => $films],
        ), 'id'));

        $enrichissement = $container->make(TmdbEnrichment::class);
        $demande = static fn (array $champs): Request => Request::create('POST', '/api/v1/torrents', [], $champs);

        $test->assert('sans tmdb_lookup : rien n’est demandé', !$enrichissement->requested($demande(['category_id' => $films])));

        $prepare = $enrichissement->prepare($demande([
            'tmdb_lookup' => '1', 'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
        ]), $membre);
        $test->same('fiche trouvée', 'applied', $prepare['report']['status']);
        $test->same('id TMDB complété', '603', $prepare['overrides']['tmdb_id'] ?? null);
        $test->same('id IMDb complété', 'tt0133093', $prepare['overrides']['imdb_id'] ?? null);
        $test->assert('description vide remplie', str_contains($prepare['overrides']['description'] ?? '', 'vraie nature'));
        $attribues = $prepare['overrides']['attributes']['genre'] ?? [];
        sort($attribues);
        $test->same('genres cochés d’après TMDB', $genres, $attribues);

        $garde = $enrichissement->prepare($demande([
            'tmdb_lookup' => '1', 'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
            'description' => 'Ma propre description, assez longue.', 'imdb_id' => 'tt0000001',
            'attributes' => [$genres[0]],
        ]), $membre);
        $test->assert('description du client conservée', !isset($garde['overrides']['description']));

        // Avec tmdb_description=prepend, une description deja remplie (gabarit
        // de l'uploader, rapport technique) recoit la fiche au-dessus au lieu
        // de faire perdre le synopsis.
        $complete = $enrichissement->prepare($demande([
            'tmdb_lookup' => '1', 'tmdb_description' => 'prepend',
            'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
            'description' => 'Donnees techniques : H.265, 1080p.',
        ]), $membre);
        $fusion = $complete['overrides']['description'] ?? '';
        $test->assert('la fiche est ajoutee au-dessus', str_contains($fusion, 'vraie nature'));
        $test->assert('la description recue est conservee', str_contains($fusion, 'Donnees techniques'));
        $test->assert('la fiche precede la description', strpos($fusion, 'vraie nature') < strpos($fusion, 'Donnees techniques'));

        // Deux envois de suite ne doivent pas empiler deux fois la fiche.
        $deuxieme = $enrichissement->prepare($demande([
            'tmdb_lookup' => '1', 'tmdb_description' => 'prepend',
            'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
            'description' => $fusion,
        ]), $membre);
        $test->assert('fiche deja presente : rien n\'est rajoute', !isset($deuxieme['overrides']['description']));

        // Une description trop longue ferait refuser la publication entiere.
        $trop_longue = $enrichissement->prepare($demande([
            'tmdb_lookup' => '1', 'tmdb_description' => 'prepend',
            'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
            'description' => str_repeat('a', 19990),
        ]), $membre);
        $test->assert('description trop longue : laissee intacte', !isset($trop_longue['overrides']['description']));

        // L'etat de la liaison TMDB, lisible par le staff : sans lui, une
        // publication sans resume ni affiche reste inexplicable.
        $etat = $container->make(\AtlasTorrent\Services\Torrent\TmdbLookupService::class)->check();
        $test->same('cle configuree detectee', true, $etat['configured']);
        $test->assert('un message est toujours donne', $etat['message'] !== '');

        $config->set('suggestions.tmdb.api_key', '');
        $sansCle = $container->make(\AtlasTorrent\Services\Torrent\TmdbLookupService::class)->check();
        $test->same('cle absente detectee', false, $sansCle['configured']);
        $test->assert('le message nomme le reglage', str_contains($sansCle['message'], 'TMDB_API_KEY'));
        $config->set('suggestions.tmdb.api_key', 'cle-de-test');

        // Rattrapage : les publications parties sans fiche sont reprises, mais
        // une description ecrite par quelqu'un n'est jamais touchee.
        $films2 = $films;
        $poserTorrent = static function (string $titre, string $description) use ($connection, $films2, $membre): int {
            $connection->execute(
                "INSERT INTO `torrents`
                    (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
                 VALUES (:cat, :up, :titre, :hash, :d, :r, 'active')",
                ['cat' => $films2, 'up' => $membre, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)),
                 'd' => $description, 'r' => '<p>x</p>'],
            );

            return $connection->lastInsertId();
        };

        $auto = $poserTorrent('The.Matrix.1999.MULTi.1080p.BluRay-RATTRAP', 'Publication importée automatiquement.' . "\n\n" . 'Titre : Matrix');
        $ecrite = $poserTorrent('The.Matrix.1999.MULTi.720p.BluRay-RATTRAP2', 'Ma chronique personnelle, que personne ne doit ecraser.');

        $container->make(\AtlasTorrent\Services\Torrent\TmdbBackfillService::class)->run(20);

        $relire = static fn (int $id): array => (array) $connection->selectOne(
            'SELECT `tmdb_id`, `description` FROM `torrents` WHERE `id` = :id',
            ['id' => $id],
        );
        $apresAuto = $relire($auto);
        $apresEcrite = $relire($ecrite);

        $test->same('rattrapage : fiche posee', 603, (int) $apresAuto['tmdb_id']);
        $test->assert('rattrapage : resume ajoute a la description automatique', str_contains((string) $apresAuto['description'], 'vraie nature'));
        $test->assert('rattrapage : le gabarit est conserve', str_contains((string) $apresAuto['description'], 'Publication importée automatiquement'));
        $test->same('rattrapage : fiche posee aussi la', 603, (int) $apresEcrite['tmdb_id']);
        $test->same('rattrapage : une description ecrite reste intacte', 'Ma chronique personnelle, que personne ne doit ecraser.', (string) $apresEcrite['description']);

        // A l'envoi : la fiche est posee tout de suite, sans attendre le
        // rattrapage, y compris pour une publication encore en attente.
        $connection->execute(
            "INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
             VALUES (:cat, :up, 'The.Matrix.1999.MULTi.1080p.BluRay-TOUTDESUITE', :hash, 'Peu importe.', '<p>x</p>', 'pending')",
            ['cat' => $films, 'up' => $membre, 'hash' => bin2hex(random_bytes(20))],
        );
        $neuf = $connection->lastInsertId();
        $backfill = $container->make(\AtlasTorrent\Services\Torrent\TmdbBackfillService::class);
        $backfill->completeNew($neuf);
        $test->same('envoi : fiche posee tout de suite', 603, (int) $relire($neuf)['tmdb_id']);

        $connection->execute('UPDATE `torrents` SET `tmdb_id` = 999 WHERE `id` = :id', ['id' => $neuf]);
        $backfill->completeNew($neuf);
        $test->same('envoi : une fiche deja la n\'est pas remplacee', 999, (int) $relire($neuf)['tmdb_id']);
        $backfill->completeNew(987654321);
        $test->assert('envoi : un identifiant inconnu ne leve rien', true);

        // Mise a la convention des titres : automatique, mais seulement quand
        // la correction ne change rien au sens du titre.
        $aRanger = $poserTorrent('Le Grand Bleu 1988 MULTi 1080p BluRay x264-NORM', 'Peu importe.');
        $ambigu = $poserTorrent('Kaamelott (2005) 1x07 FRENCH 720p WEB-DL h 264 NORM', 'Peu importe.');
        $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.title_cursor'");

        $titres = $container->make(\AtlasTorrent\Services\Torrent\TitleNormalizationService::class);
        for ($passe = 0; $passe < 40; $passe++) {
            $titres->run(50);
        }

        $titreDe = static fn (int $id): string => (string) $connection->scalar(
            'SELECT `title` FROM `torrents` WHERE `id` = :id',
            ['id' => $id],
        );
        $test->same('titre range a la convention', 'Le.Grand.Bleu.1988.MULTi.1080p.BluRay.x264-NORM', $titreDe($aRanger));
        $test->same('titre ambigu laisse intact', 'Kaamelott (2005) 1x07 FRENCH 720p WEB-DL h 264 NORM', $titreDe($ambigu));

        // L'interrupteur arrete tout, sans deploiement.
        $connection->execute(
            "INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES ('torrent.title_normalization', '0', 'boolean', 'torrent', 0, 'test')
             ON DUPLICATE KEY UPDATE `value` = '0'",
        );
        $aLaisser = $poserTorrent('Autre Film 1999 MULTi 720p BluRay x264-STOP', 'Peu importe.');
        $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.title_cursor'");
        $titres->run(50);
        $test->same('interrupteur ferme : aucun titre touche', 'Autre Film 1999 MULTi 720p BluRay x264-STOP', $titreDe($aLaisser));
        $connection->execute("UPDATE `settings` SET `value` = '1' WHERE `key` = 'torrent.title_normalization'");

        $test->assert('id IMDb du client conservé', !isset($garde['overrides']['imdb_id']));
        $test->assert('genre choisi par le client conservé', !isset($garde['overrides']['attributes']));

        $container->make(ApiContext::class)->bind($membre, ['upload']);
        $reponse = $container->make(TorrentSubmissionController::class)->store($demande([
            'tmdb_lookup' => '1', 'title' => 'The.Matrix.1999.1080p.BluRay-GRP', 'category_id' => (string) $films,
        ]));
        $test->same(
            'sans .torrent : la description fournie par TMDB passe la validation, le fichier manque',
            'envoi_invalide',
            $corps($reponse)['error'] ?? null,
        );
        $test->same('la réponse rend compte de la fiche TMDB', 603, $corps($reponse)['tmdb']['id'] ?? null);
        $test->assert('la clé TMDB n’est jamais renvoyée', !str_contains($reponse->content(), 'cle-de-test'));

        // --- Affiches ajoutées aux captures, dans la limite par torrent --------
        $captures = $container->make(\AtlasTorrent\Services\Torrent\TorrentScreenshotService::class);
        $torrentId = (int) $connection->scalar('SELECT `id` FROM `torrents` ORDER BY `id` LIMIT 1');

        if ($torrentId > 0 && function_exists('imagewebp')) {
            $avant = array_column($captures->listFor($torrentId), 'filename');
            $image = imagecreatetruecolor(40, 60);
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();

            $places = $captures->maxPerTorrent() - count($avant);
            $ajoutees = $captures->appendImages($torrentId, array_fill(0, $places + 2, $png));
            $apres = array_column($captures->listFor($torrentId), 'filename');

            $test->same('affiches : ajoutées jusqu’à la limite, sans erreur', $places, $ajoutees);
            $test->same('affiches : le plafond par torrent tient', $captures->maxPerTorrent(), count($apres));
            $captures->remove($torrentId, array_values(array_diff($apres, $avant)));

            // L'affiche du film passe en dernier et hors plafond, et sort le
            // torrent de la liste de ceux qui n'ont pas d'affiche.
            $depotsRepo = $container->make(\AtlasTorrent\Repositories\TorrentScreenshotRepository::class);
            $connection->execute('UPDATE `torrents` SET `tmdb_id` = 603, `status` = \'active\' WHERE `id` = :id', ['id' => $torrentId]);
            $lesIds = static fn (): array => array_map('intval', array_column($depotsRepo->withoutPoster(500), 'id'));

            $en = imagecreatetruecolor(60, 40);
            ob_start();
            imagepng($en);
            $large = (string) ob_get_clean();
            $captures->appendImages($torrentId, array_fill(0, $captures->maxPerTorrent(), $large));
            $test->assert('affiche : une capture en largeur ne compte pas', in_array($torrentId, $lesIds(), true));

            $captures->appendPoster($torrentId, $png);
            $test->same('affiche : posée au-delà du plafond', $captures->maxPerTorrent() + 1, count($captures->listFor($torrentId)));
            $test->assert('affiche : le torrent n’est plus à compléter', !in_array($torrentId, $lesIds(), true));

            $depotsRepo->markPosterChecked($torrentId);
            $captures->remove($torrentId, array_column($captures->listFor($torrentId), 'filename'));
            $test->assert('affiche : essai récent, pas de reprise immédiate', !in_array($torrentId, $lesIds(), true));
            $connection->execute('UPDATE `torrents` SET `tmdb_id` = NULL, `tmdb_poster_checked_at` = NULL WHERE `id` = :id', ['id' => $torrentId]);
        }
    } finally {
        $config->set('app.api_torrent_submission', false);
        foreach ([$membre, $nouveau, $proprietaire] as $compte) {
            $connection->execute('DELETE FROM `api_tokens` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $compte]);
        }
    }
};
