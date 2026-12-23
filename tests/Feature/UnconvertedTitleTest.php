<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\UnconvertedTitleService;

/**
 * « Titres non convertis » : seules les fiches reprises au titre pas encore à
 * la convention apparaissent, « à corriger » d'abord, avec la proposition.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(`migration_seed_started_at`) FROM `torrents`');
    } catch (DatabaseException) {
        $test->suite('Titres non convertis (ignorée — base absente)');

        return;
    }

    $test->suite('Titres non convertis');

    $service = $container->make(UnconvertedTitleService::class);
    $suffixe = bin2hex(random_bytes(4));
    $nom = "migrant{$suffixe}";

    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'))',
        [
            'u' => $nom, 'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $membre = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);

    $poser = static function (string $titre) use ($connection, $membre): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `nfo`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'active\', \'\', NOW())',
            ['u' => $membre, 't' => $titre, 'h' => bin2hex(random_bytes(20))],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $membre, 't' => $titre]);
    };

    $conforme = $poser("Conforme{$suffixe}.S01.VFF.1080p.WEB-DL");
    $propose = $poser("Release{$suffixe} S02 MULTi 1080p WEBRiP x265-GRP Saison 2");
    $inconnu = $poser("Un titre {$suffixe} sans rien de reconnaissable");

    try {
        $test->same('le membre figure dans la liste', true, in_array($nom, array_column($service->members(), 'username'), true));

        $resultat = $service->forMember($membre, 1, 30);
        $test->same('le titre conforme est absent', [$propose, $inconnu], array_column($resultat['items'], 'id'));
        $test->same('« à corriger » d\'abord, avec sa proposition', "Release{$suffixe}.S02.MULTi.1080p.WEBRip.x265-GRP", $resultat['items'][0]['proposed']);
        $test->same('« à vérifier » sans proposition, avec une raison', true, $resultat['items'][1]['proposed'] === null && $resultat['items'][1]['reason'] !== null);
        $test->same('compteurs', [2, 1, 1], [$resultat['total'], $resultat['toFix'], $resultat['toCheck']]);

        $page = $service->forMember($membre, 9, 1);
        $test->same('la page demandée est ramenée dans les bornes', [2, 2], [$page['page'], $page['pages']]);
        $test->same('rien n\'a été écrit', 3, (int) $connection->scalar('SELECT COUNT(*) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $membre]));
        $test->same('conforme intact', "Conforme{$suffixe}.S01.VFF.1080p.WEB-DL", (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $conforme]));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $membre]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $membre]);
    }
};
