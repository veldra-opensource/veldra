<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

/**
 * Refus d'une publication au titre long, avec un motif long : la notification
 * à l'auteur dépassait la colonne du titre et le refus finissait en erreur 500.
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
        $test->suite('Refus avec titre et motif longs (ignoré — base injoignable)');

        return;
    }

    $test->suite('Refus avec titre et motif longs');

    $creer = static function (string $prefixe) use ($connection): int {
        $nom = $prefixe . bin2hex(random_bytes(3));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };

    $auteur = $creer('rl_a_');
    $staff = $creer('rl_s_');
    $titre = 'Titre.Tres.Long.' . str_repeat('Mot.', 30) . '2024.MULTi.1080p.WEB-DL.x265-GRP';
    $motif = str_repeat('attention au nommage de ton titre. ', 6);
    $connection->execute(
        'INSERT INTO `torrents`
            (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
             `size_bytes`, `file_count`, `status`)
         VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'pending\')',
        ['u' => $auteur, 't' => mb_substr($titre, 0, 250), 'h' => bin2hex(random_bytes(20))],
    );
    $id = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);

    try {
        $erreur = null;
        try {
            $container->make(TorrentValidationService::class)->reject($id, $staff, mb_substr($motif, 0, 190));
        } catch (Throwable $e) {
            $erreur = $e::class;
        }

        $test->same('le refus ne lève aucune erreur', null, $erreur);
        $test->same('la publication est refusée', 'removed', $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :i', ['i' => $id]));
        $notif = (string) $connection->scalar('SELECT `title` FROM `notifications` WHERE `user_id` = :u ORDER BY `id` DESC LIMIT 1', ['u' => $auteur]);
        $test->same('l\'auteur est prévenu, titre tronqué à 190 caractères', [true, true], [$notif !== '', mb_strlen($notif) <= 190]);
        $test->same('le refus est journalisé', 1, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'torrent.rejected' AND `target_id` = :i",
            ['i' => $id],
        ));
    } finally {
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :u', ['u' => $auteur]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i', ['i' => $id]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $auteur, 'b' => $staff]);
    }
};
