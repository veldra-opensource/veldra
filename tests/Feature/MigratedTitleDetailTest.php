<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedTitleApplyService as Apply;
use AtlasTorrent\Services\Migration\MigratedTitleDetailService;

/**
 * Titres détaillés des fiches reprises : simulation sans écriture, mêmes
 * garde-fous que le renommage manuel, journal de l'ancien titre, annulation.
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
        $test->suite('Titres détaillés des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Titres détaillés des fiches reprises');

    $service = $container->make(MigratedTitleDetailService::class);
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

    $valeur = static fn (string $group, string $value): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         JOIN `torrent_categories` c ON c.`id` = g.`category_id`
         WHERE c.`slug` = \'series\' AND g.`slug` = :g AND v.`slug` = :v',
        ['g' => $group, 'v' => $value],
    );

    $skin = $membre("skin{$suffixe}");
    $staff = $membre("staff{$suffixe}");

    $poser = static function (string $titre, ?string $video, ?string $audio) use ($connection, $skin, $valeur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `nfo`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'active\', \'\', NOW())',
            ['u' => $skin, 't' => $titre, 'h' => bin2hex(random_bytes(20))],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $skin, 't' => $titre]);

        foreach (['codec-video' => $video, 'codec-audio' => $audio] as $groupe => $slug) {
            if ($slug !== null) {
                $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur($groupe, $slug)]);
            }
        }

        return $id;
    };

    $a = $poser("Detail{$suffixe}.S01.VFF.WEBRip", 'xvid', 'mp3');
    $b = $poser("Detail{$suffixe}.S02.VFF.WEBRip.x264", 'x264-h-264', 'aac');
    $c = $poser("Detail{$suffixe}.S03.VFF.WEBRip", null, 'aac');
    $d = $poser("Detail {$suffixe} Saison 4", 'xvid', 'mp3');
    $e = $poser("Detail{$suffixe}.S05.VFF.WEBRip", 'xvid', 'mp3');
    $connection->execute(
        'INSERT INTO `torrents` (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `size_bytes`, `file_count`, `status`)
         VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'active\')',
        ['u' => $staff, 't' => "Detail{$suffixe}.S05.VFF.WEBRip.MP3.XviD", 'h' => bin2hex(random_bytes(20))],
    );

    $titre = static fn (int $id): string => (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $id]);
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );
    $issues = static function (array $results): array {
        $out = [];

        foreach ($results as $result) {
            $out[$result['id']] = $result['outcome'];
        }

        return $out;
    };

    try {
        $test->suite('Titres détaillés : simulation');

        $simulation = $service->apply([$skin], $staff, false);
        $test->same('seules les fiches conformes avec un codec vidéo sont concernées', [$a, $e], array_column($simulation, 'id'));
        $test->same('le titre pris par un autre torrent est signalé', Apply::TAKEN, $issues($simulation)[$e]);
        $test->same('rien n\'est écrit en simulation', "Detail{$suffixe}.S01.VFF.WEBRip", $titre($a));

        $test->suite('Titres détaillés : écriture');

        $service->apply([$skin], $staff, true);
        $test->same('codecs ajoutés', "Detail{$suffixe}.S01.VFF.WEBRip.MP3.XviD", $titre($a));
        $test->same('codec déjà dans le titre : intact', "Detail{$suffixe}.S02.VFF.WEBRip.x264", $titre($b));
        $test->same('sans codec vidéo : intact', "Detail{$suffixe}.S03.VFF.WEBRip", $titre($c));
        $test->same('titre non conforme : intact', "Detail {$suffixe} Saison 4", $titre($d));
        $test->same('titre pris : intact', "Detail{$suffixe}.S05.VFF.WEBRip", $titre($e));
        $test->same('journalisé', 1, $journal($a, MigratedTitleDetailService::DETAILED));
        $test->same('relancer ne refait rien (sauf le titre pris)', [$e], array_column($service->apply([$skin], $staff, true), 'id'));

        $test->suite('Titres détaillés : annulation');

        $test->same('simulation d\'annulation', [$a], array_column($service->undo([$skin], $staff, false), 'id'));
        $service->undo([$skin], $staff, true);
        $test->same('ancien titre remis', "Detail{$suffixe}.S01.VFF.WEBRip", $titre($a));
        $test->same('annulation journalisée', 1, $journal($a, MigratedTitleDetailService::UNDONE));
        $test->same('annuler deux fois ne fait rien', [], $service->undo([$skin], $staff, true));

        $test->suite('Titres détaillés : fiches désignées par identifiant');

        $test->same('seule la fiche conforme avec un codec est concernée', [$a], array_column($service->applyIds([$a, $b, $c, $d], $staff, false), 'id'));
        $test->same('rien n\'est écrit en simulation', "Detail{$suffixe}.S01.VFF.WEBRip", $titre($a));
        $service->applyIds([$a, $b, $c, $d], $staff, true);
        $test->same('codecs ajoutés par identifiant', "Detail{$suffixe}.S01.VFF.WEBRip.MP3.XviD", $titre($a));
        $test->same('les autres fiches désignées sont intactes', "Detail{$suffixe}.S03.VFF.WEBRip", $titre($c));
        $test->same('l\'annulation par identifiant remet l\'ancien titre', [$a], array_column($service->undoIds([$a, $b], $staff, true), 'id'));
        $test->same('ancien titre revenu', "Detail{$suffixe}.S01.VFF.WEBRip", $titre($a));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` IN (:a, :b))', ['a' => $skin, 'b' => $staff]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $skin, 'b' => $staff]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $staff]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $staff]);
    }
};
