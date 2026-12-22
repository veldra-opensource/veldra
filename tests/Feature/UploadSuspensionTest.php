<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Repositories\ModuleBanRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TorrentPublishService;
use AtlasTorrent\Services\Torrent\UploadEligibilityService;

/**
 * Interdiction « Envoi de torrents » : coupe les nouveaux envois (site, API),
 * laisse la modification des torrents existants, et épargne l'import de l'ancien tracker.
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
        $test->suite('Interdiction d\'envoi de torrents (ignoré — base injoignable)');

        return;
    }

    $test->suite('Interdiction d\'envoi de torrents');

    $s = bin2hex(random_bytes(3));
    $creer = static function (string $nom) use ($connection): int {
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
    $membre = $creer("us_{$s}");
    $autre = $creer("uo_{$s}");
    $staff = $creer("ut_{$s}");

    $bans = $container->make(ModuleBanRepository::class);
    $publisher = $container->make(TorrentPublishService::class);
    $eligibilite = $container->make(UploadEligibilityService::class);

    try {
        $test->same('le module est connu du staff', true, in_array('uploads', ModuleBanRepository::MODULES, true));
        $test->same('avant l\'interdiction : envois non suspendus', false, $publisher->uploadsSuspended($membre));

        $bans->set($membre, ModuleBanRepository::MODULE_UPLOADS, 'Fiches fausses à répétition', $staff);
        $test->same('après l\'interdiction : envois suspendus', true, $publisher->uploadsSuspended($membre));
        $test->same('un autre membre n\'est pas touché', false, $publisher->uploadsSuspended($autre));

        $refus = null;
        try {
            $publisher->publish($membre, '', ['category_id' => 1]);
        } catch (ForbiddenException $e) {
            $refus = $e->getMessage();
        } catch (Throwable) {
            $refus = 'autre erreur';
        }
        $test->assert('un envoi est refusé avec un message clair', is_string($refus) && str_contains($refus, 'suspendus'));

        $autreErreur = null;
        try {
            $publisher->publish($membre, '', ['category_id' => 1], false, true);
        } catch (ForbiddenException) {
            $autreErreur = 'refusé';
        } catch (Throwable) {
            $autreErreur = 'passe la garde';
        }
        $test->same('l\'import de l\'ancien tracker n\'est pas bloqué par la garde', 'passe la garde', $autreErreur);

        $verdict = $eligibilite->check($membre);
        $test->same('l\'API le dit : refusé, raison dédiée', [false, UploadEligibilityService::SUSPENDED], [$verdict['allowed'], $verdict['reason']]);

        $bans->remove($membre, ModuleBanRepository::MODULE_UPLOADS);
        $test->same('levée : envois de nouveau permis', false, $publisher->uploadsSuspended($membre));
        $test->same('levée : l\'API ne cite plus la suspension', true, $eligibilite->check($membre)['reason'] !== UploadEligibilityService::SUSPENDED);
    } finally {
        $liste = implode(',', array_map('intval', [$membre, $autre, $staff]));
        $connection->execute("DELETE FROM `module_bans` WHERE `user_id` IN ({$liste})");
        $connection->execute("DELETE FROM `users` WHERE `id` IN ({$liste})");
    }
};
