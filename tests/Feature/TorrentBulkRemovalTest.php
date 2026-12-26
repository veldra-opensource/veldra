<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TorrentBulkRemovalService;

/**
 * Retrait groupé de fiches (bin/torrents-retire) : même retrait que le bouton,
 * simulation sans écriture, droit exigé.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `torrents`');
    } catch (DatabaseException) {
        $test->suite('Retrait groupé (ignoré — base absente)');

        return;
    }

    $test->suite('Retrait groupé de fiches');

    $service = $container->make(TorrentBulkRemovalService::class);
    $suffixe = bin2hex(random_bytes(4));

    $membre = static function (string $nom, string $role) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)), 'r' => $role,
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);
    };

    $staff = $membre("retire-staff{$suffixe}", 'torrent_moderator');
    $simple = $membre("retire-membre{$suffixe}", 'member');
    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` WHERE `slug` = \'films\'');

    $poser = static function (string $statut) use ($connection, $categorie, $simple, $suffixe): int {
        $titre = "Retrait.{$suffixe}." . bin2hex(random_bytes(3));
        $connection->execute(
            'INSERT INTO `torrents` (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:c, :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s)',
            ['c' => $categorie, 'u' => $simple, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );

        return (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $titre]);
    };

    $actif = $poser('active');
    $autre = $poser('active');
    $retiree = $poser('removed');
    $statut = static fn (int $id): string => (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :i', ['i' => $id]);

    try {
        $plan = $service->plan([$actif, $retiree, 999999999, $actif], $staff);
        $test->same('simulation : une ligne par fiche, doublons ignorés', 3, count($plan));
        $test->same('simulation : active, déjà retirée, introuvable', ['would', 'already', 'not_found'], array_column($plan, 'outcome'));
        $test->same('la simulation n\'écrit rien', 'active', $statut($actif));

        $refus = $service->apply([$actif], $simple);
        $test->same('sans le droit : refusé', 'forbidden', $refus[0]['outcome']);
        $test->same('sans le droit : la fiche reste en ligne', 'active', $statut($actif));

        $fait = $service->apply([$actif, $retiree, 999999999], $staff);
        $test->same('retrait : retirée, déjà retirée, introuvable', ['removed', 'already', 'not_found'], array_column($fait, 'outcome'));
        $test->same('la fiche est retirée', 'removed', $statut($actif));
        $test->same('une autre fiche n\'est pas touchée', 'active', $statut($autre));
        $test->same('le journal garde le retrait', 1, (int) $connection->scalar(
            'SELECT COUNT(*) FROM `moderation_log` WHERE `action` = \'torrent.removed\' AND `target_id` = :t AND `staff_id` = :s',
            ['t' => $actif, 's' => $staff],
        ));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (:a, :b, :c)', ['a' => $actif, 'b' => $autre, 'c' => $retiree]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $simple]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $staff, 'b' => $simple]);
    }
};
