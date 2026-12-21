<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Fiche d'une publication : ce que l'auteur a coché, groupe par groupe, dans
 * l'ordre du formulaire, pour tous les torrents d'une page en une requête.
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
        $test->suite('Fiche en file de modération (ignoré — base injoignable)');

        return;
    }

    $test->suite('Fiche en file de modération');

    $name = 'qs_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $name,
            'c' => UserRepository::canonicalize($name),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $films = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'films'");

    $valeur = static fn (string $groupe, string $nom): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE g.`category_id` = :c AND g.`slug` = :g AND v.`name` = :n',
        ['c' => $films, 'g' => $groupe, 'n' => $nom],
    );

    $poser = static function (string $titre, array $valeurs) use ($connection, $films, $userId): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'pending\')',
            ['cat' => $films, 'user' => $userId, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20))],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);

        foreach ($valeurs as $valeurId) {
            $connection->execute(
                'INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)',
                ['t' => $id, 'v' => $valeurId],
            );
        }

        return $id;
    };

    $depot = new TorrentReleaseTagsRepository($connection);

    try {
        $garnie = $poser('Fiche.Garnie.2024.1080p', [
            $valeur('langue-audio', 'VFF (France)'),
            $valeur('resolution', '1080p'),
            $valeur('source', 'WEB-DL'),
            $valeur('genre', 'Action'),
            $valeur('genre', 'Thriller'),
        ]);
        $vide = $poser('Fiche.Vide.2024.1080p', []);

        $fiches = $depot->sheetsFor([$garnie, $vide, 0]);

        $test->same('torrent sans fiche : aucune entrée', false, isset($fiches[$vide]));
        $test->same('identifiant inconnu : aucune entrée', false, isset($fiches[0]));
        $test->same('liste vide : rien', [], $depot->sheetsFor([]));

        $groupes = array_column($fiches[$garnie] ?? [], 'values', 'group');
        $test->same('résolution restituée', ['1080p'], $groupes['Résolution'] ?? null);
        $test->same('source restituée', ['WEB-DL'], $groupes['Source'] ?? null);
        $test->same('langue restituée', ['VFF (France)'], $groupes['Langue audio'] ?? null);
        $test->same('genres : toutes les valeurs cochées, dans l\'ordre du formulaire', ['Action', 'Thriller'], $groupes['Genre'] ?? null);
        $test->same('un groupe par ligne, sans doublon', 4, count($fiches[$garnie] ?? []));

        // Les groupes suivent l'ordre du formulaire : la résolution avant le genre.
        $ordre = array_column($fiches[$garnie] ?? [], 'group');
        $test->assert(
            'ordre du formulaire : résolution avant genre',
            array_search('Résolution', $ordre, true) < array_search('Genre', $ordre, true),
        );
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
