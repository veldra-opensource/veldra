<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\ExclusiveExpiryService;

/**
 * Fin des exclusivités : au-delà du délai, le marquage est retiré avec trace ;
 * en deçà, ou avec un délai à 0, rien ne bouge.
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
        $test->suite('Fin des exclusivités (ignoré — base injoignable)');

        return;
    }

    $test->suite('Fin des exclusivités');

    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $nom = 'fx_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $nom, 'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $auteur = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);

    $poser = static function (string $titre, int $jours, int $exclusif) use ($connection, $categorie, $auteur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `is_exclusive`, `created_at`)
             VALUES (:c, :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'removed\', :e, NOW() - INTERVAL :j DAY)',
            ['c' => $categorie, 'u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 'e' => $exclusif, 'j' => $jours],
        );

        return (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $titre]);
    };
    $exclusif = static fn (int $id): int => (int) $connection->scalar('SELECT `is_exclusive` FROM `torrents` WHERE `id` = :i', ['i' => $id]);

    $ancien = $poser("Exclu.Ancien.$nom", 30, 1);
    $recent = $poser("Exclu.Recent.$nom", 5, 1);
    $dejaFini = $poser("Exclu.Normal.$nom", 40, 0);

    $reglage = (string) $connection->scalar("SELECT `value` FROM `settings` WHERE `key` = 'torrent.exclusive_days'");
    $fixer = static function (string $valeur) use ($connection): void {
        $connection->execute(
            "INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES ('torrent.exclusive_days', :v, 'integer', 'torrent', 0, 'test')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['v' => $valeur],
        );
    };

    try {
        $service = $container->make(ExclusiveExpiryService::class);

        $fixer('0');
        $service->run();
        $test->same('délai à 0 : rien ne change', 1, $exclusif($ancien));

        $fixer('21');
        $service->run();
        $test->same('plus de 21 jours : exclusivité terminée', 0, $exclusif($ancien));
        $test->same('5 jours : toujours exclusif', 1, $exclusif($recent));
        $test->same('non exclusif au départ : inchangé', 0, $exclusif($dejaFini));
        $test->same(
            'fin journalisée avec le titre',
            1,
            (int) $connection->scalar(
                "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'torrent.exclusive_ended' AND `target_id` = :i",
                ['i' => $ancien],
            ),
        );

        $service->run();
        $test->same(
            'seconde passe : pas de doublon au journal',
            1,
            (int) $connection->scalar(
                "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'torrent.exclusive_ended' AND `target_id` = :i",
                ['i' => $ancien],
            ),
        );

        $fixer('3');
        $service->run();
        $test->same('délai réduit à 3 jours : le récent suit', 0, $exclusif($recent));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (:a, :b, :c)', ['a' => $ancien, 'b' => $recent, 'c' => $dejaFini]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $auteur]);
        $connection->execute("UPDATE `settings` SET `value` = :v WHERE `key` = 'torrent.exclusive_days'", ['v' => $reglage === '' ? '21' : $reglage]);
    }
};
