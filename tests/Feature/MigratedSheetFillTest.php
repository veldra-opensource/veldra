<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedSheetFillService;

/**
 * Attributs de fiche des fiches reprises : simulation sans écriture, mêmes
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
        $test->suite('Attributs de fiche des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Attributs de fiche des fiches reprises');

    $service = $container->make(MigratedSheetFillService::class);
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
         WHERE c.`slug` = \'films\' AND g.`slug` = :g AND v.`slug` = :v',
        ['g' => $group, 'v' => $value],
    );

    $skin = $membre("skin{$suffixe}");
    $staff = $membre("staff{$suffixe}");

    $poser = static function (string $titre, string $description, ?string $genre) use ($connection, $skin, $valeur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `nfo`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'films\'), :u, :t, :h, :d, \'<p>x</p>\', 1, 1, \'active\', \'\', NOW())',
            ['u' => $skin, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 'd' => $description],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $skin, 't' => $titre]);

        if ($genre !== null) {
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur('genre', $genre)]);
        }

        return $id;
    };

    $texte = "Annee : 2007\nGenre : Comédie, Drame\nEncodage : Xvid\nSous-titres : Aucun\n";

    $a = $poser("Fiche {$suffixe} A", $texte, null);
    $b = $poser("Fiche {$suffixe} B", $texte, 'action');
    $c = $poser("Fiche {$suffixe} C", 'Rien de lisible ici', null);

    $slugs = static fn (int $id, string $groupe): array => array_map('strval', array_column($connection->select(
        'SELECT v.`slug` FROM `torrent_attributes` ta JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id` WHERE ta.`torrent_id` = :i AND g.`slug` = :g ORDER BY v.`slug`',
        ['i' => $id, 'g' => $groupe],
    ), 'slug'));
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );

    try {
        $test->suite('Attributs de fiche : simulation');

        $simulation = $service->fill([$skin], $staff, false);
        $test->same('les fiches lisibles seraient remplies', [$a, $b], array_column($simulation, 'id'));
        $test->same('rien n\'est écrit', [], $slugs($a, 'codec-video'));

        $test->suite('Attributs de fiche : écriture');

        $service->fill([$skin], $staff, true);
        $test->same('codec vidéo posé', ['xvid'], $slugs($a, 'codec-video'));
        $test->same('sous-titres posés', ['aucun'], $slugs($a, 'sous-titres'));
        $test->same('genres posés', ['comedie', 'drame'], $slugs($a, 'genre'));
        $test->same('décennie posée', ['2000s'], $slugs($a, 'annee'));
        $test->same('un genre déjà coché n\'est pas remplacé', ['action'], $slugs($b, 'genre'));
        $test->same('mais les autres groupes de la même fiche sont remplis', ['xvid'], $slugs($b, 'codec-video'));
        $test->same('description illisible : rien', [], $slugs($c, 'codec-video'));
        $test->same('journalisé', 1, $journal($a, MigratedSheetFillService::FILLED));
        $test->same('pas de journal pour la fiche illisible', 0, $journal($c, MigratedSheetFillService::FILLED));
        $test->same('relancer ne refait rien', [], $service->fill([$skin], $staff, true));

        $test->suite('Attributs de fiche : annulation');

        $test->same('simulation d\'annulation', [$a, $b], array_column($service->undo([$skin], $staff, false), 'id'));
        $test->same('rien n\'est retiré en simulation', ['xvid'], $slugs($a, 'codec-video'));

        $service->undo([$skin], $staff, true);
        $test->same('les valeurs posées sont retirées', [], $slugs($a, 'genre'));
        $test->same('le genre coché à la main reste', ['action'], $slugs($b, 'genre'));
        $test->same('annuler deux fois ne fait rien', [], $service->undo([$skin], $staff, true));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :a)', ['a' => $skin]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :a', ['a' => $skin]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $staff]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $staff]);
    }
};
