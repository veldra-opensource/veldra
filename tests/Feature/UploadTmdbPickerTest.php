<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TorrentPublishService;

/**
 * Formulaire d'upload : le sélecteur de fiche TMDB est là, le lien TMDB reste
 * un recours plié, et reparaît ouvert quand un lien a été saisi.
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
        $test->suite('Upload : sélecteur de fiche TMDB (ignoré — base injoignable)');

        return;
    }

    $test->suite('Upload : sélecteur de fiche TMDB');

    $nom = 'pick_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'))',
        [
            'u' => $nom,
            'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);

    try {
        $view = $container->make(View::class);
        $view->share('csrfToken', str_repeat('a', 32));
        $options = $container->make(TorrentPublishService::class)->formOptions($userId) + ['maxScreenshots' => 3];
        $rendre = static fn (array $old): string => $view->render('torrents.upload', [
            'title' => 'Publier un torrent',
            'active' => 'upload',
            'options' => $options,
            'unpublished' => [],
            'publicationSeeds' => [],
            'old' => $old,
            'duplicate' => [],
            'csrfToken' => 'jeton',
        ]);

        $html = $rendre([]);
        $test->assert('le formulaire propose la recherche de fiche', str_contains($html, 'data-tmdb-search-input') && str_contains($html, 'data-tmdb-search>'));
        $test->assert('un état annonce le résultat de la recherche', str_contains($html, 'data-tmdb-search-state'));
        $test->assert('le lien TMDB reste, replié', str_contains($html, 'name="tmdb_url"') && !preg_match('/<details class="field tmdb-link"\s+open/', $html));
        $test->assert('la boîte de correspondances est toujours là', str_contains($html, 'data-suggestions'));

        $avecLien = $rendre(['tmdb_url' => 'https://www.themoviedb.org/movie/603']);
        $test->assert('un lien saisi garde le recours ouvert', (bool) preg_match('/<details class="field tmdb-link"\s+open/', $avecLien));
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
