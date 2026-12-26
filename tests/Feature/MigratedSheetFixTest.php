<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedSheetFixService as Fix;
use AtlasTorrent\Services\Migration\MigratedTitlePreviewService;

/**
 * Correction de la résolution et de la source des fiches reprises d'après le diagnostic :
 * simulation sans écriture, niveaux de confiance, filtres, journal et rétablissement.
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
        $test->suite('Correction des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Correction des fiches reprises');

    $preview = $container->make(MigratedTitlePreviewService::class);
    $fix = $container->make(Fix::class);
    $attributs = $container->make(TorrentAttributeRepository::class);
    $suffixe = bin2hex(random_bytes(4));

    $membre = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);
    };

    $skin = $membre("skin{$suffixe}");
    $staff = $membre("staff{$suffixe}");

    $valeur = static fn (string $group, string $value): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         JOIN `torrent_categories` c ON c.`id` = g.`category_id`
         WHERE c.`slug` = \'series\' AND g.`slug` = :g AND v.`slug` = :v',
        ['g' => $group, 'v' => $value],
    );

    $poser = static function (string $titre, string $description, string $resolution, string $source) use ($connection, $valeur, $skin): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, :d, \'<p>x</p>\', 1, 1, \'active\', NOW())',
            ['u' => $skin, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 'd' => $description],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $skin, 't' => $titre]);

        foreach (['resolution' => $resolution, 'source' => $source, 'langue-audio' => 'vff-france'] as $group => $value) {
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur($group, $value)]);
        }

        return $id;
    };

    $a = $poser("Gotham {$suffixe} Saison 3", "Source : WEBRip\nQualite : 720p HD\n", '720p', 'bluray');
    $b = $poser("Soda {$suffixe} Saison 1", "Source : WEBRip\nQualite : 720p HD\n", '720p', 'web-dl');
    $c = $poser("Brassic {$suffixe} Saison 2", "Source : BluRay\nQualite : 720p HD\n", '720p', 'bluray');
    $d = $poser("Dark {$suffixe} Saison 1", "Source : WEBRip\nQualite : 1080p Full HD\n", '720p', 'webrip');

    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );
    $slugs = static fn (int $id, string $groupe): array => $attributs->slugsInGroup($id, $groupe);
    $parId = static function (array $results): array {
        $out = [];

        foreach ($results as $result) {
            $out[$result['id']] = $result['outcome'];
        }

        return $out;
    };

    try {
        $rows = $preview->preview($skin)['rows'];

        $test->suite('Correction des fiches : simulation');

        $simulation = $fix->apply($rows, 'source', ['à confirmer'], $staff, false);
        $test->same('seules les sources contredites par la description sont visées', [$a, $b], array_column($simulation, 'id'));
        $test->same('elles seraient corrigées', [Fix::WOULD, Fix::WOULD], array_column($simulation, 'outcome'));
        $test->same('rien n\'est écrit en simulation', ['bluray'], $slugs($a, 'source'));
        $test->same('ni journalisé', 0, $journal($a, Fix::TYPES['source']));
        $test->same('le niveau de confiance filtre', [], $fix->apply($rows, 'source', ['sûr'], $staff, false));
        $test->same('--de ne garde que ce changement', [$a], array_column($fix->apply($rows, 'source', ['à confirmer'], $staff, false, 'bluray'), 'id'));
        $test->same('--vers aussi', [], $fix->apply($rows, 'source', ['à confirmer'], $staff, false, null, 'dvdrip'));
        $test->same('--limit ne traite que les premières fiches', [$a], array_column($fix->apply($rows, 'source', ['à confirmer'], $staff, false, null, null, 1), 'id'));
        $test->same('une fiche conforme à sa description est laissée', false, in_array($d, array_column($simulation, 'id'), true) || in_array($c, array_column($simulation, 'id'), true));
        $test->same('la résolution contredite par la description est un autre type de constat', [$d], array_column($fix->apply($rows, 'resolution', ['à confirmer'], $staff, false), 'id'));

        $test->suite('Correction des fiches : écriture');

        $fait = $fix->apply($rows, 'source', ['à confirmer'], $staff, true, 'bluray', 'webrip');
        $test->same('la fiche visée est corrigée', [$a => Fix::FIXED], $parId($fait));
        $test->same('sa source est posée', ['webrip'], $slugs($a, 'source'));
        $test->same('l\'autre n\'a pas bougé', ['web-dl'], $slugs($b, 'source'));
        $test->same('journalisé', 1, $journal($a, Fix::TYPES['source']));

        $deuxieme = $fix->apply($preview->preview($skin)['rows'], 'source', ['à confirmer'], $staff, true, 'bluray', 'webrip');
        $test->same('un second passage ne trouve plus rien', [], $deuxieme);

        $connection->execute('UPDATE `torrent_attributes` SET `value_id` = :v WHERE `torrent_id` = :t AND `value_id` = :w', ['v' => $valeur('source', 'hdtv'), 't' => $b, 'w' => $valeur('source', 'web-dl')]);
        $perime = $fix->apply($rows, 'source', ['à confirmer'], $staff, true, 'web-dl');
        $test->same('une fiche modifiée depuis le diagnostic est laissée', [$b => Fix::STALE], $parId($perime));
        $test->same('sa valeur actuelle est intacte', ['hdtv'], $slugs($b, 'source'));

        $test->suite('Correction des fiches : rétablissement');

        $simulationUndo = $fix->undo([$a, $b, $c], 'source', $staff, false);
        $test->same('seules les fiches corrigées sont rétablissables', [$a => Fix::WOULD], $parId($simulationUndo));
        $test->same('rien n\'est écrit en simulation', ['webrip'], $slugs($a, 'source'));

        $rendu = $fix->undo([$a, $b, $c], 'source', $staff, true);
        $test->same('la fiche est rétablie', [$a => Fix::FIXED], $parId($rendu));
        $test->same('son ancienne source est revenue', ['bluray'], $slugs($a, 'source'));
        $test->same('le rétablissement est journalisé', 1, $journal($a, Fix::UNDONE['source']));
        $test->same('un second rétablissement ne trouve rien à faire', [], $fix->undo([$a], 'source', $staff, true));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :a)', ['a' => $skin]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :a', ['a' => $skin]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $staff]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $staff]);
    }
};
