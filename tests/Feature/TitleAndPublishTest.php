<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\TitleAndPublishService;
use AtlasTorrent\Services\Torrent\TitleCorrectionService;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

/**
 * « Corriger et mettre en ligne » : renommage puis validation en un geste, sans
 * jamais publier si le renommage n'a pas eu lieu.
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
        $test->suite('Corriger et mettre en ligne (ignoré — base injoignable)');

        return;
    }

    $test->suite('Corriger et mettre en ligne');

    $nom = 'tp_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $nom, 'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);

    // Sans preuve de seed exigée : c'est la mise en ligne qu'on teste ici, pas le tracker.
    $validation = new TorrentValidationService(
        $container->make(TorrentPublishRepository::class),
        $container->make(PermissionService::class),
        $container->make(NotificationService::class),
        $container->make(ModerationLogService::class),
    );
    $service = new TitleAndPublishService($container->make(TitleCorrectionService::class), $validation);

    $suffixe = bin2hex(random_bytes(3));
    $desordre = "Un.Film.{$suffixe}.2026.MULTi.VFF.1080p.WEBRip.DDP5.1.Atmos.x265-.PSA.-GRP";
    $range = "Un.Film.{$suffixe}.2026.MULTi.VFF.1080p.WEBRip.DDP5.1.Atmos.x265-PSA-GRP";

    $poser = static function (string $titre, string $statut = 'pending') use ($connection, $userId): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s)',
            ['u' => $userId, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
    };
    $etat = static fn (int $id): array => (array) $connection->selectOne(
        'SELECT `title`, `status` FROM `torrents` WHERE `id` = :id',
        ['id' => $id],
    );

    try {
        // Titre déjà porté par un autre torrent : rien n'est publié, rien n'est renommé.
        $existant = $poser($range, 'active');
        $pris = $poser($desordre);
        $r = $service->run($pris, $userId);
        $test->same('titre déjà pris : refusé', TitleAndPublishService::TITLE_TAKEN, $r['status']);
        $test->same('titre déjà pris : ni renommé ni publié', [$desordre, 'pending'], array_values($etat($pris)));

        // Cas normal : renommé puis publié.
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $existant]);
        $r = $service->run($pris, $userId);
        $test->same('cas normal : publié', TitleAndPublishService::PUBLISHED, $r['status']);
        $test->same('cas normal : titre rangé et torrent en ligne', [$range, 'active'], array_values($etat($pris)));

        // Déjà en ligne : plus en attente.
        $test->same('déjà publié : introuvable', TitleAndPublishService::GONE, $service->run($pris, $userId)['status']);

        // Titre sans rien à corriger : on ne publie pas à l'aveugle.
        $propre = $poser("Un.Autre.{$suffixe}.2026.MULTi.VFF.1080p.WEB-DL.x265-GRP");
        $test->same('titre déjà bon : rien n\'est publié', [TitleAndPublishService::TITLE_UNCHANGED, 'pending'], [$service->run($propre, $userId)['status'], $etat($propre)['status']]);

        $test->same('publication inconnue', TitleAndPublishService::GONE, $service->run(2000000000, $userId)['status']);
    } finally {
        $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :u)', ['u' => $userId]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
