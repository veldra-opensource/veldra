<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserPreferenceRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\RssFeedService;

/**
 * Flux RSS personnel.
 *
 * Ce qui compte n'est pas qu'il produise du XML, mais qu'il n'en produise que
 * pour la bonne personne — et que la clé d'annonce, celle qui vaut ratio, n'y
 * apparaisse jamais. Un flux se colle dans une application tierce ; tout ce
 * qu'il contient doit être considéré comme public.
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
        $test->suite('Flux RSS (ignoré — base injoignable)');

        return;
    }

    $test->suite('Flux RSS');

    $users = new UserRepository($connection);
    $torrents = new TorrentRepository($connection);

    $rssKeys = new \AtlasTorrent\Repositories\UserRssKeyRepository($connection);
    $feed = new RssFeedService(
        $rssKeys,
        $torrents,
        new TorrentCategoryRepository($connection),
        new PreferenceService(new UserPreferenceRepository($connection)),
        $config,
    );

    $roleId = (int) $connection->scalar("SELECT `id` FROM `roles` WHERE `name` = 'member'");
    $username = 'rss_' . bin2hex(random_bytes(4));
    $passkey = bin2hex(random_bytes(32));

    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, :r)',
        [
            'u' => $username,
            'c' => UserRepository::canonicalize($username),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => $passkey,
            'r' => $roleId,
        ],
    );

    $userId = (int) $connection->scalar(
        'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
        ['c' => UserRepository::canonicalize($username)],
    );

    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');
    $titre = 'Flux « test » & compagnie ' . bin2hex(random_bytes(3));

    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
             `description_rendered`, `size_bytes`, `file_count`, `status`)
         VALUES (:cat, :u, :t, :h, :d, :dr, 1048576, 1, \'active\')',
        [
            'cat' => $categorieId,
            'u' => $userId,
            't' => $titre,
            'h' => bin2hex(random_bytes(20)),
            'd' => 'fixture',
            'dr' => '<p>fixture</p>',
        ],
    );

    $torrentId = (int) $connection->scalar(
        'SELECT `id` FROM `torrents` WHERE `uploader_id` = :u ORDER BY `id` DESC LIMIT 1',
        ['u' => $userId],
    );

    // InnoDB ne met pas à jour son index FULLTEXT immédiatement.
    $connection->flushFulltextIndex('torrents');

    try {
        // --- La clé ----------------------------------------------------------
        $cle = $rssKeys->rssKey($userId);

        $test->same('une clé RSS est attribuée', 32, strlen($cle));
        $test->assert('la clé est distincte de la passkey', $cle !== $passkey);
        $test->same('la clé résout le bon compte', $userId, $feed->userIdForKey($cle));
        $test->same('une clé inconnue ne résout rien', null, $feed->userIdForKey(str_repeat('0', 32)));
        $test->same('une clé mal formée ne résout rien', null, $feed->userIdForKey('trop-court'));

        // --- Le flux -----------------------------------------------------------
        $xml = $feed->build($userId, $cle);

        $test->assert('le flux est du RSS 2.0', str_contains($xml, '<rss version="2.0">'));
        $test->assert('le torrent y figure', str_contains($xml, htmlspecialchars($titre, ENT_XML1 | ENT_QUOTES, 'UTF-8')));

        // Le point qui justifie une clé séparée : la clé d'annonce ne doit
        // jamais se retrouver dans un fichier que lit une application tierce.
        $test->assert('la passkey n’apparaît nulle part', !str_contains($xml, $passkey));
        $test->assert(
            'le lien de téléchargement suit la route RSS',
            preg_match('~' . preg_quote('/rss/' . $cle . '/torrents/', '~') . '\d+/telecharger"~', $xml) === 1,
        );

        // Le XML doit rester lisible : un titre mal échappé casse le flux
        // entier, pas seulement sa ligne.
        $test->assert(
            'le flux est du XML bien formé',
            simplexml_load_string($xml) !== false,
        );

        // --- Les filtres --------------------------------------------------------
        $test->assert(
            'un filtre de recherche qui ne correspond à rien vide le flux',
            !str_contains($feed->build($userId, $cle, ['q' => 'motquinexistepas']), '<item>'),
        );

        $test->assert(
            'un filtre de recherche correspondant garde l’entrée',
            str_contains($feed->build($userId, $cle, ['q' => 'compagnie']), '<item>'),
        );

        // --- La révocation ------------------------------------------------------
        $nouvelle = $rssKeys->regenerateRssKey($userId);

        $test->assert('la régénération change la clé', $nouvelle !== $cle);
        $test->same('l’ancienne clé ne résout plus rien', null, $feed->userIdForKey($cle));
        $test->same('la nouvelle clé résout le compte', $userId, $feed->userIdForKey($nouvelle));

        // Révoquer le flux ne doit pas toucher aux torrents en cours.
        $test->same(
            'la passkey survit à la révocation du flux',
            $passkey,
            (string) $connection->scalar('SELECT `passkey` FROM `users` WHERE `id` = :id', ['id' => $userId]),
        );
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $torrentId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }

    $test->same('nettoyage du compte de test', null, $users->findById($userId));
};
