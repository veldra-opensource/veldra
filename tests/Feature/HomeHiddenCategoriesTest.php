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

/**
 * Catégories masquées sur l'accueil : réglage du membre et filtre des vitrines.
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
        $test->suite('Catégories masquées sur l’accueil (ignoré — base injoignable)');

        return;
    }

    $test->suite('Catégories masquées sur l’accueil');

    $name = 'hc_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, \'x\', \'x\', :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        ['u' => $name, 'c' => UserRepository::canonicalize($name), 'k' => bin2hex(random_bytes(32))],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
             `size_bytes`, `file_count`, `status`, `is_exclusive`, `published_at`)
         VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'active\', 1, NOW() + INTERVAL 1 DAY)',
        ['cat' => $categorie, 'user' => $userId, 'titre' => $name, 'hash' => bin2hex(random_bytes(20))],
    );
    $id = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $name]);
    $torrents = new TorrentRepository($connection);
    $categories = new TorrentCategoryRepository($connection);
    $preferences = new PreferenceService(new UserPreferenceRepository($connection));
    $voit = static fn (array $items): bool => in_array($id, array_map('intval', array_column($items, 'id')), true);

    try {
        // --- Réglage du membre ---
        $test->same('par défaut, rien n’est masqué', [], $preferences->hiddenHomeCategories($userId));
        $test->same('visiteur : rien n’est masqué', [], $preferences->hiddenHomeCategories(0));
        $test->assert('liste valide acceptée', $preferences->set($userId, 'display.home_hidden_categories', '3,7,3,12'));
        $test->same('doublons retirés', [3, 7, 12], $preferences->hiddenHomeCategories($userId));
        $test->assert('texte refusé', !$preferences->set($userId, 'display.home_hidden_categories', '3;DROP'));
        $test->assert('liste négative refusée', !$preferences->set($userId, 'display.home_hidden_categories', '-3'));
        $test->same('valeur refusée : réglage inchangé', [3, 7, 12], $preferences->hiddenHomeCategories($userId));
        $trop = implode(',', range(1, 61));
        $test->assert('plus de 60 catégories refusé', !$preferences->set($userId, 'display.home_hidden_categories', $trop));
        $test->assert('« 0 » : plus rien de masqué', $preferences->set($userId, 'display.home_hidden_categories', '0'));
        $test->same('« 0 » donne une liste vide', [], $preferences->hiddenHomeCategories($userId));

        // --- Filtre des vitrines ---
        $test->assert('sans masquage : dans les sorties', $voit($torrents->latest(5)));
        $test->assert('catégorie masquée : absent des sorties', !$voit($torrents->latest(5, hiddenCategoryIds: [$categorie])));
        $test->assert('catégorie masquée : absent des exclusivités', !$voit($torrents->exclusives(5, hiddenCategoryIds: [$categorie])));
        $test->assert('autre catégorie masquée : toujours là', $voit($torrents->latest(5, hiddenCategoryIds: [$categorie + 100000])));
        $test->assert('hors accueil : toujours listé', $voit($torrents->latest(5)));

        // --- Sous-catégories ---
        $test->same('liste vide : rien à étendre', [], $categories->withDescendants([]));
        $test->assert('une catégorie reste dans son extension', in_array($categorie, $categories->withDescendants([$categorie]), true));

        $parent = (int) $connection->scalar('SELECT `parent_id` FROM `torrent_categories` WHERE `parent_id` IS NOT NULL LIMIT 1');

        if ($parent > 0) {
            $enfant = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` WHERE `parent_id` = :p LIMIT 1', ['p' => $parent]);
            $test->assert('masquer un parent masque ses sous-catégories', in_array($enfant, $categories->withDescendants([$parent]), true));
        }

        $test->assert('premier niveau : identifiant et nom présents', !array_filter(
            $categories->topLevel(),
            static fn (array $ligne): bool => !is_int($ligne['id']) || $ligne['name'] === '',
        ));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        $connection->execute('DELETE FROM `user_preferences` WHERE `user_id` = :id', ['id' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
