<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedAudioCodecService;

/**
 * Codec audio des fiches reprises : simulation sans écriture, mêmes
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
        $test->suite('Codec audio des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Codec audio des fiches reprises');

    $service = $container->make(MigratedAudioCodecService::class);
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

    $poser = static function (string $titre, string $nfo, ?string $codec) use ($connection, $skin, $valeur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `nfo`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'active\', :n, NOW())',
            ['u' => $skin, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 'n' => $nfo],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $skin, 't' => $titre]);

        if ($codec !== null) {
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur('codec-audio', $codec)]);
        }

        return $id;
    };

    $rapport = static fn (string $format): string => "General\nFormat : Matroska\n\nAudio\nFormat : {$format}\nChannel(s) : 2 channels\n";

    $a = $poser("Audio {$suffixe} A", $rapport('AAC LC'), null);
    $b = $poser("Audio {$suffixe} B", $rapport('AC-3'), 'aac');
    $c = $poser("Audio {$suffixe} C", 'texte sans rapport', null);
    $d = $poser("Audio {$suffixe} D", $rapport('Vorbis'), null);

    $codecs = static fn (int $id): array => array_map('strval', array_column($connection->select(
        'SELECT v.`slug` FROM `torrent_attributes` ta JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id` WHERE ta.`torrent_id` = :i AND g.`slug` = \'codec-audio\'',
        ['i' => $id],
    ), 'slug'));
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );

    try {
        $test->suite('Codec audio : simulation');

        $simulation = $service->fill([$skin], $staff, false);
        $test->same('seule la fiche au codec vide et au NFO lisible serait remplie', [$a], array_column($simulation, 'id'));
        $test->same('avec le codec du NFO', [['aac']], array_column($simulation, 'slugs'));
        $test->same('rien n\'est écrit', [], $codecs($a));

        $test->suite('Codec audio : écriture');

        $service->fill([$skin], $staff, true);
        $test->same('codec posé', ['aac'], $codecs($a));
        $test->same('une valeur déjà cochée n\'est pas remplacée', ['aac'], $codecs($b));
        $test->same('NFO sans rapport : rien', [], $codecs($c));
        $test->same('piste inconnue : rien', [], $codecs($d));
        $test->same('journalisé', 1, $journal($a, MigratedAudioCodecService::FILLED));
        $test->same('pas de journal pour les autres', 0, $journal($b, MigratedAudioCodecService::FILLED) + $journal($c, MigratedAudioCodecService::FILLED));
        $test->same('relancer ne refait rien', [], $service->fill([$skin], $staff, true));

        $test->suite('Codec audio : annulation');

        $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $a, 'v' => $valeur('source', 'web-dl')]);
        $test->same('simulation d\'annulation', [$a], array_column($service->undo([$skin], $staff, false), 'id'));
        $test->same('rien n\'est retiré en simulation', ['aac'], $codecs($a));

        $service->undo([$skin], $staff, true);
        $test->same('le codec posé est retiré', [], $codecs($a));
        $test->same('les autres attributs restent', 1, (int) $connection->scalar('SELECT COUNT(*) FROM `torrent_attributes` WHERE `torrent_id` = :i', ['i' => $a]));
        $test->same('la valeur cochée à la main reste', ['aac'], $codecs($b));
        $test->same('annuler deux fois ne fait rien', [], $service->undo([$skin], $staff, true));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :a)', ['a' => $skin]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :a', ['a' => $skin]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $staff]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $staff]);
    }
};
