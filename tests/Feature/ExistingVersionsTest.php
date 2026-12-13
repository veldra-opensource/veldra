<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Torrent\ExistingVersionsService;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

/**
 * Versions déjà présentes pour une œuvre et alerte de doublon possible.
 *
 * Le doublon n'empêche rien : il se lit dans la liste côté uploader, et il
 * prévient les détenteurs de `torrent.validate` à chaque dépôt en attente.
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
        $test->suite('Versions existantes (ignoré — base injoignable)');

        return;
    }

    $test->suite('Versions existantes et doublon possible');

    $versions = $container->make(ExistingVersionsService::class);
    $validation = $container->make(TorrentValidationService::class);
    $permissions = $container->make(PermissionService::class);

    $creerCompte = static function (string $role) use ($connection): int {
        $username = 'versions_' . bin2hex(random_bytes(4));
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

    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');

    /** Valeur d'attribut de test : le groupe est repris s'il existe, créé sinon. */
    $valeur = static function (string $groupe, string $slug) use ($connection, $categorie): int {
        $connection->execute(
            'INSERT IGNORE INTO `torrent_attribute_groups` (`category_id`, `slug`, `name`) VALUES (:c, :s, :n)',
            ['c' => $categorie, 's' => $groupe, 'n' => $groupe],
        );
        $groupeId = (int) $connection->scalar(
            'SELECT `id` FROM `torrent_attribute_groups` WHERE `category_id` = :c AND `slug` = :s',
            ['c' => $categorie, 's' => $groupe],
        );
        $connection->execute(
            'INSERT IGNORE INTO `torrent_attribute_values` (`group_id`, `slug`, `name`) VALUES (:g, :s, :n)',
            ['g' => $groupeId, 's' => $slug, 'n' => $slug],
        );

        return (int) $connection->scalar(
            'SELECT `id` FROM `torrent_attribute_values` WHERE `group_id` = :g AND `slug` = :s',
            ['g' => $groupeId, 's' => $slug],
        );
    };

    $tmdb = 90000000 + random_int(0, 999999);
    $poser = static function (
        int $auteur,
        string $titre,
        array $attributs,
        string $statut = 'pending',
        ?int $fiche = null,
        ?string $type = 'movie',
    ) use ($connection, $categorie, $tmdb, $valeur): int {
        $connection->execute(
            "INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`, `tmdb_id`, `tmdb_type`)
             VALUES (:cat, :up, :titre, :hash, 'd', '<p>d</p>', :statut, :tmdb, :type)",
            [
                'cat' => $categorie, 'up' => $auteur, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)),
                'statut' => $statut, 'tmdb' => $fiche ?? $tmdb, 'type' => $type,
            ],
        );
        $id = $connection->lastInsertId();

        foreach ($attributs as $groupe => $slug) {
            $connection->execute(
                'INSERT IGNORE INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)',
                ['t' => $id, 'v' => $valeur($groupe, $slug)],
            );
        }

        return $id;
    };

    $membre = $creerCompte('newcomer');
    $autre = $creerCompte('newcomer');
    $proprietaire = $creerCompte('owner');
    $ids = [];

    $bluray = ['resolution' => 'vtest-1080p', 'source' => 'vtest-bluray', 'langue-audio' => 'vtest-vff'];

    try {
        $test->assert(
            'le type de notification existe et ne se désactive pas',
            array_key_exists('torrent.possible_duplicate', NotificationService::TYPES)
                && NotificationService::TYPES['torrent.possible_duplicate']['preference'] === null,
        );
        $test->assert('le propriétaire reçoit les alertes de validation', $permissions->has($proprietaire, 'torrent.validate'));

        // --- Liste des versions d'une œuvre -------------------------------------
        $enLigne = $poser($autre, 'Film.2019.1080p.BluRay.VFF-A', $bluray, 'active');
        $enAttente = $poser($autre, 'Film.2019.2160p.WEB.VFF-B', ['resolution' => 'vtest-2160p', 'source' => 'vtest-web'], 'pending');
        $retire = $poser($autre, 'Film.2019.720p.HDTV-C', ['resolution' => 'vtest-720p'], 'removed');
        $autreFilm = $poser($autre, 'Autre.Film.1080p', $bluray, 'active', $tmdb + 1);
        $ids = [$enLigne, $enAttente, $retire, $autreFilm];

        $liste = $versions->forWork($tmdb, 'movie');
        $trouves = array_column($liste, 'id');
        $test->assert('liste : le torrent en ligne y est', in_array($enLigne, $trouves, true));
        $test->assert('liste : le dépôt en attente y est aussi', in_array($enAttente, $trouves, true));
        $test->assert('liste : un torrent retiré n\'y est pas', !in_array($retire, $trouves, true));
        $test->assert('liste : une autre œuvre n\'y est pas', !in_array($autreFilm, $trouves, true));
        $test->same('liste : les attributs accompagnent la version', ['vtest-1080p'], $liste[array_search($enLigne, $trouves, true)]['attributes']['resolution'] ?? []);
        $test->same('liste : les libellés lisibles accompagnent la version', ['vtest-1080p'], $liste[array_search($enLigne, $trouves, true)]['labels']['resolution'] ?? []);
        $test->assert('liste : l\'auteur n\'est jamais exposé', !array_key_exists('uploader_id', $liste[0]));
        $test->same('liste : l\'exclusion retire le torrent demandé', false, in_array($enLigne, array_column($versions->forWork($tmdb, 'movie', $enLigne), 'id'), true));

        // --- Ressemblance --------------------------------------------------------
        $titre = 'Film.2019.1080p.BluRay.VFF-D';
        $attributsBluray = ['resolution' => ['vtest-1080p'], 'source' => ['vtest-bluray'], 'langue-audio' => ['vtest-vff']];
        $test->same('même résolution, source et langue : doublon possible', [$enLigne], array_column($versions->similar($tmdb, 'movie', $titre, $attributsBluray), 'id'));
        $test->same(
            'autre résolution : pas de doublon',
            [],
            $versions->similar($tmdb, 'movie', $titre, ['resolution' => ['vtest-720p'], 'source' => ['vtest-bluray'], 'langue-audio' => ['vtest-vff']]),
        );
        $test->same(
            'autre langue : pas de doublon',
            [],
            $versions->similar($tmdb, 'movie', $titre, ['resolution' => ['vtest-1080p'], 'source' => ['vtest-bluray'], 'langue-audio' => ['vtest-vo']]),
        );
        $test->same('sans résolution : rien à comparer', [], $versions->similar($tmdb, 'movie', $titre, ['source' => ['vtest-bluray']]));

        // --- Séries : la saison fait partie de l'identité -----------------------
        $serie = $tmdb + 10;
        $s01 = $poser($autre, 'Serie.S01.1080p.BluRay.VFF-A', $bluray, 'active', $serie, 'tv');
        $ids[] = $s01;
        $attributsSerie = $attributsBluray;
        $test->same('série : même saison = doublon possible', [$s01], array_column($versions->similar($serie, 'tv', 'Serie.S01.1080p.BluRay.VFF-Z', $attributsSerie), 'id'));
        $test->same('série : autre saison = pas de doublon', [], $versions->similar($serie, 'tv', 'Serie.S02.1080p.BluRay.VFF-Z', $attributsSerie));
        $test->same('série : épisode d\'une saison complète = pas de doublon', [], $versions->similar($serie, 'tv', 'Serie.S01E03.1080p.BluRay.VFF-Z', $attributsSerie));

        // --- Alerte du staff -----------------------------------------------------
        $compter = static fn (int $torrent): int => (int) $connection->scalar(
            "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'torrent.possible_duplicate' AND `subject_id` = :t",
            ['u' => $proprietaire, 't' => $torrent],
        );

        $doublon = $poser($membre, 'Film.2019.1080p.BluRay.VFF-E', $bluray, 'pending');
        $unique = $poser($membre, 'Film.2019.480p.DVD-F', ['resolution' => 'vtest-480p', 'source' => 'vtest-dvd'], 'pending');
        $ids[] = $doublon;
        $ids[] = $unique;

        $validation->notifyPossibleDuplicate($membre, $doublon);
        $validation->notifyPossibleDuplicate($membre, $unique);

        $test->same('doublon possible : le staff est prévenu', 1, $compter($doublon));
        $test->same('version inédite : aucune alerte', 0, $compter($unique));
        $test->same('l\'auteur n\'est jamais prévenu de sa propre alerte', 0, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'torrent.possible_duplicate'",
            ['u' => $membre],
        ));
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }
        $connection->execute("DELETE FROM `torrent_attribute_values` WHERE `slug` LIKE 'vtest-%'");
        foreach ([$membre, $autre, $proprietaire] as $compte) {
            $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $compte]);
        }
    }
};
