<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Repositories\ChatAttachmentRepository;
use AtlasTorrent\Repositories\ChatMuteRepository;
use AtlasTorrent\Repositories\ChatReactionRepository;
use AtlasTorrent\Repositories\ChatRepository;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Community\ChatAttachmentService;
use AtlasTorrent\Services\Community\ChatPresence;
use AtlasTorrent\Services\Community\ChatService;
use AtlasTorrent\Services\PermissionService;

/**
 * Images du chat global : rattachement, affichage, accès au fichier, suppression
 * du message et purge, contre la base réelle.
 *
 * Le dépôt HTTP (is_uploaded_file) n'est pas simulable en ligne de commande :
 * on passe l'image par l'optimiseur, comme le fait store() après ses contrôles.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1 FROM `chat_attachments` LIMIT 1');
    } catch (DatabaseException) {
        $test->suite('Images du chat (ignoré — table absente)');

        return;
    }

    $test->suite('Images du chat');

    $dossier = sys_get_temp_dir() . '/chatimg_' . bin2hex(random_bytes(4));
    mkdir($dossier);

    $cache = new ArrayCache();
    $repoImages = new ChatAttachmentRepository($connection);
    $images = new ChatAttachmentService(
        $repoImages,
        new ImageOptimizer($dossier, (array) $config->get('site.uploads.chat', [])),
        $config,
        $dossier,
    );
    $chat = new ChatService(
        new ChatRepository($connection),
        new ChatReactionRepository($connection),
        new ChatMuteRepository($connection),
        new ChatPresence($cache),
        new PermissionService(new PermissionRepository($connection), new RoleRepository($connection), $cache, $config),
        new RateLimiter($cache),
        $config,
        images: $images,
    );

    $username = 'chatimg_' . bin2hex(random_bytes(4));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
        [
            'u' => $username,
            'c' => UserRepository::canonicalize($username),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
            'r' => 'member',
        ],
    );
    $userId = (int) $connection->scalar(
        'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
        ['c' => UserRepository::canonicalize($username)],
    );

    $png = static function (): string {
        $chemin = tempnam(sys_get_temp_dir(), 'png');
        $im = imagecreatetruecolor(40, 30);
        imagepng($im, (string) $chemin);

        return (string) $chemin;
    };

    $refuse = static function (callable $action): bool {
        try {
            $action();
        } catch (HttpException | NotFoundException) {
            return true;
        }

        return false;
    };

    try {
        // --- Un message avec image ----------------------------------------------
        $message = $chat->post($userId, 'general', 'regardez');
        $test->same('message texte : pas d’image', null, $message['image']);

        $source = $png();
        $image = (new ImageOptimizer($dossier, (array) $config->get('site.uploads.chat', [])))->optimize($source);
        $images->attach($message['id'], $image);

        $vu = $chat->messages($userId, 'general', $message['id'] - 1)[0];
        $test->same('lecture : l’image est jointe au message', '/chat/image/' . $image['filename'], $vu['image']['url'] ?? null);
        $test->same('lecture : largeur conservée', 40, $vu['image']['width'] ?? null);
        $test->same('lecture : hauteur conservée', 30, $vu['image']['height'] ?? null);
        $test->assert('fichier écrit sur le disque en WebP', is_file($dossier . '/' . $image['filename']));

        // --- Accès au fichier ---------------------------------------------------
        $test->same('accès : le chemin est celui du dossier dédié', $dossier . '/' . $image['filename'], $images->pathFor($image['filename']));
        $test->assert('accès : nom inventé refusé', $refuse(fn () => $images->pathFor(str_repeat('a', 32) . '.webp')));
        $test->assert('accès : traversée de chemin refusée', $refuse(fn () => $images->pathFor('../../.env')));
        $test->assert('accès : extension autre que webp refusée', $refuse(fn () => $images->pathFor(str_repeat('a', 32) . '.php')));

        // --- Envoi : refus -------------------------------------------------------
        $test->assert('envoi : image absente refusée', $refuse(fn () => $chat->post($userId, 'general', '', ['error' => UPLOAD_ERR_NO_FILE])));
        $test->assert('envoi : fichier non déposé par HTTP refusé', $refuse(fn () => $chat->post($userId, 'general', '', [
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
            'tmp_name' => $source,
        ])));
        $test->assert('envoi : message vide sans image refusé', $refuse(fn () => $chat->post($userId, 'general', '   ')));

        // --- Suppression du message ---------------------------------------------
        $chat->delete($userId, $message['id']);
        $test->assert('suppression : le fichier part avec le message', !is_file($dossier . '/' . $image['filename']));
        $test->assert('suppression : la ligne part avec le message', !$repoImages->hasFile($image['filename']));

        // --- Purge de rétention ---------------------------------------------------
        $vieux = $chat->post($userId, 'general', 'ancien');
        $vieuxImage = (new ImageOptimizer($dossier, (array) $config->get('site.uploads.chat', [])))->optimize($png());
        $images->attach($vieux['id'], $vieuxImage);
        $connection->execute(
            'UPDATE `chat_messages` SET `created_at` = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE `id` = :id',
            ['id' => $vieux['id']],
        );

        $chat->purge();
        $test->assert('purge : le fichier du message expiré est retiré', !is_file($dossier . '/' . $vieuxImage['filename']));
        $test->same('purge : le message expiré a disparu', [], $chat->stillThere('general', [$vieux['id']]));

        // --- Fichiers orphelins ---------------------------------------------------
        $orphelin = (new ImageOptimizer($dossier, (array) $config->get('site.uploads.chat', [])))->optimize($png());
        $recent = $dossier . '/' . $orphelin['filename'];
        $test->same('orphelin récent : conservé (envoi peut-être en cours)', 0, $images->purgeOrphans());
        touch($recent, time() - 2 * 86400);
        $test->same('orphelin ancien : balayé', 1, $images->purgeOrphans());
        $test->assert('orphelin ancien : fichier retiré', !is_file($recent));
    } finally {
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);

        foreach (glob($dossier . '/*') ?: [] as $f) {
            @unlink($f);
        }

        @rmdir($dossier);
    }
};
