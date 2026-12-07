<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\TotpService;

/**
 * Administration depuis l'application mobile : ce qui doit être impossible.
 *
 * Le code de l'application est public. Ce qui protège l'administration ne
 * peut donc être que le serveur : un membre sans droit est refusé, un membre
 * du staff doit ressaisir un code TOTP, les essais sont comptés, et aucun
 * secret ne sort dans les réponses.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT `elevated_until` FROM `mobile_sessions` LIMIT 1');
    } catch (DatabaseException) {
        $test->suite('Administration mobile (ignorée — base ou colonne absente)');

        return;
    }

    $test->suite('Administration mobile');
    $container->instance(SessionStore::class, new InMemorySession());
    $hash = $container->make(Hash::class);

    $creer = static function (string $role) use ($connection, $hash): array {
        $nom = 'adm_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => $hash->make('Phrase de passe 42'), 's' => $hash->make('24681357'),
                'k' => bin2hex(random_bytes(32)), 'r' => $role,
            ],
        );

        return [$nom, (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom])];
    };

    $appel = static function (string $method, string $path, array $body = [], ?string $jeton = null, array $query = []) use ($application): Response {
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '198.51.100.' . random_int(1, 254)];
        if ($jeton !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $jeton;
        }

        return $application->handle(Request::create($method, $path, $query, $body, $server));
    };
    $json = static fn (Response $r): array => (array) json_decode($r->content(), true);
    $connexion = static fn (string $nom): string => (string) ($json($appel('POST', '/api/mobile/v1/connexion', [
        'username' => $nom, 'password' => 'Phrase de passe 42',
    ]))['token'] ?? '');

    $totp = $container->make(TotpService::class);

    [$membre, $membreId] = $creer('member');
    [$admin, $adminId] = $creer('administrator');

    // Code TOTP valide du moment. `last_step` est remis à zéro : le test enchaîne
    // plusieurs vérifications dans la même fenêtre de 30 s, que la protection
    // contre le rejeu refuserait sinon (elle est testée à part, dans TotpTest).
    $cleTotp = '';
    $code = static function () use (&$cleTotp, $connection, $adminId): string {
        $connection->execute('UPDATE `user_totp` SET `last_step` = 0 WHERE `user_id` = :u', ['u' => $adminId]);

        return TotpService::codeAt($cleTotp, intdiv(time(), TotpService::PERIOD));
    };
    $jetonMembre = $connexion($membre);
    $jeton = $connexion($admin);

    // --- Sans double authentification activée, l'administration reste fermée --
    $test->same('admin sans TOTP : vérification refusée', 403, $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => '123456'], $jeton)->status());

    $cleTotp = $totp->begin($adminId);
    $totp->confirm($adminId, TotpService::codeAt($cleTotp, intdiv(time(), TotpService::PERIOD)));

    // --- Un membre n'a aucun accès, même en connaissant les routes ----------
    $test->same('membre : accueil admin refusé', 403, $appel('GET', '/api/mobile/v1/admin', [], $jetonMembre)->status());
    $test->same('membre : vérification refusée', 403, $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => '123456'], $jetonMembre)->status());
    $test->same('membre : liste des membres refusée', 403, $appel('GET', '/api/mobile/v1/admin/membres', [], $jetonMembre)->status());
    $test->same('membre : restriction refusée', 403, $appel('POST', '/api/mobile/v1/admin/membres/' . $adminId . '/restriction', ['level' => 3], $jetonMembre)->status());
    $test->same('sans jeton : 401', 401, $appel('GET', '/api/mobile/v1/admin/membres')->status());

    // --- Le staff doit ressaisir un code TOTP ------------------------------
    $accueil = $json($appel('GET', '/api/mobile/v1/admin', [], $jeton));
    $test->same('admin : accueil, non vérifié', false, $accueil['elevated'] ?? null);
    $test->same('admin : action bloquée tant que le code n’est pas ressaisi', 428, $appel('GET', '/api/mobile/v1/admin/membres', [], $jeton)->status());
    $test->same('admin : mauvais code refusé', 422, $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => '000000'], $jeton)->status());
    $r = $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => $code()], $jeton); $test->same('admin : bon code accepté', 200, $r->status());

    $membres = $appel('GET', '/api/mobile/v1/admin/membres', [], $jeton, ['q' => $membre]);
    $test->same('admin : liste des membres', 200, $membres->status());
    $dossier = $appel('GET', '/api/mobile/v1/admin/membres/' . $membreId, [], $jeton);
    $test->same('admin : dossier d’un membre', 200, $dossier->status());

    foreach (['password_hash', 'secret_code_hash', 'passkey', '"token'] as $secret) {
        $test->assert('aucun secret dans les réponses : ' . $secret, !str_contains($membres->content() . $dossier->content(), $secret));
    }

    $test->same('admin : restriction appliquée', 200, $appel('POST', '/api/mobile/v1/admin/membres/' . $membreId . '/restriction', ['level' => 1, 'reason' => 'test'], $jeton)->status());
    $test->same('restriction en base', 1, (int) $connection->scalar('SELECT `restriction_level` FROM `users` WHERE `id` = :id', ['id' => $membreId]));
    // Ouvrir la file vaut lecture de toutes les alertes « torrent à valider »,
    // et d'elles seules ; ouvrir une conversation ne lit que la sienne.
    $avis = $container->make(\AtlasTorrent\Services\NotificationService::class);
    foreach ([901, 902, 903] as $faux) {
        $avis->notify($adminId, 'torrent.submitted', 'Nouveau torrent à valider', '/moderation/torrents', null, 'torrent', $faux);
    }
    $avis->notify($adminId, 'message', 'Nouveau message de A', '/messages/801', null, 'conversation', 801);
    $avis->notify($adminId, 'message', 'Nouveau message de B', '/messages/802', null, 'conversation', 802);
    $nonLues = static fn (string $type): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = :t AND `is_read` = 0',
        ['u' => $adminId, 't' => $type],
    );
    $test->same('alertes : 3 torrents à valider non lus', 3, $nonLues('torrent.submitted'));
    $test->same('admin : file des torrents', 200, $appel('GET', '/api/mobile/v1/admin/torrents', [], $jeton)->status());
    $test->same('alertes : la file ouverte les marque toutes lues', 0, $nonLues('torrent.submitted'));
    $test->same('alertes : les messages ne bougent pas', 2, $nonLues('message'));
    $avis->markSeen($adminId, 'conversation', 801);
    $test->same('alertes : ouvrir une conversation ne lit que la sienne', 1, $nonLues('message'));
    $test->same('alertes : la bonne conversation reste à lire', '/messages/802', (string) $connection->scalar(
        "SELECT `url` FROM `notifications` WHERE `user_id` = :u AND `type` = 'message' AND `is_read` = 0",
        ['u' => $adminId],
    ));
    $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :u', ['u' => $adminId]);
    // Fiche d'un torrent en attente : tout ce que l'auteur a fourni.
    $enAttente = (int) $connection->scalar("SELECT `id` FROM `torrents` WHERE `status` = 'active' ORDER BY `id` LIMIT 1");

    if ($enAttente > 0) {
        $connection->execute("UPDATE `torrents` SET `status` = 'pending' WHERE `id` = :id", ['id' => $enAttente]);
        $fiche = $appel('GET', '/api/mobile/v1/admin/torrents/' . $enAttente, [], $jeton);
        $donnees = $json($fiche)['torrent'] ?? [];
        $connection->execute("UPDATE `torrents` SET `status` = 'active' WHERE `id` = :id", ['id' => $enAttente]);
        $test->same('admin : fiche d’un torrent en attente', 200, $fiche->status());
        $test->assert('fiche : description, attributs, captures, fichiers, NFO, auteur', array_diff(
            ['description_html', 'attributes', 'screenshots', 'files', 'nfo', 'uploader', 'tmdb_id', 'category_path'],
            array_keys($donnees),
        ) === []);
        $test->same('fiche : un torrent déjà en ligne n’y est pas', 404, $appel('GET', '/api/mobile/v1/admin/torrents/' . $enAttente, [], $jeton)->status());
        $test->same('fiche : refusée à un membre', 403, $appel('GET', '/api/mobile/v1/admin/torrents/' . $enAttente, [], $jetonMembre)->status());
    }

    $test->same('admin : signalements', 200, $appel('GET', '/api/mobile/v1/admin/signalements', [], $jeton)->status());
    $test->same('admin : chat du staff', 200, $appel('POST', '/api/mobile/v1/admin/chat', ['content' => 'Test depuis le téléphone'], $jeton)->status());
    $test->assert('admin : message du staff relu', str_contains($appel('GET', '/api/mobile/v1/admin/chat', [], $jeton)->content(), 'Test depuis le téléphone'));

    foreach (['/api/mobile/v1/admin/annonces', '/api/mobile/v1/admin/parametres', '/api/mobile/v1/admin/avertissements'] as $route) {
        $r = $appel('GET', $route, [], $jeton);
        $test->same('admin : ' . $route, 200, $r->status());
        $test->assert('admin : pas de secret dans ' . $route, !preg_match('/"[a-z_]*(hash|passkey|token)[a-z_]*"\s*:/i', $r->content()));
    }

    $test->same('admin : annonce publiée', 200, $appel('POST', '/api/mobile/v1/admin/annonces', ['title' => 'Annonce de test', 'content' => 'Depuis le téléphone'], $jeton)->status());
    $connection->execute("DELETE FROM `announcements` WHERE `title` = 'Annonce de test'");
    $test->same('admin : paramètre inconnu ignoré', 0, $json($appel('POST', '/api/mobile/v1/admin/parametres', ['reglages' => ['cle.inexistante' => '1']], $jeton))['saved'] ?? null);

    // La vérification est propre à la session : un autre téléphone du même
    // compte doit ressaisir le code.
    $autre = $connexion($admin);
    $test->same('vérification propre à la session', 428, $appel('GET', '/api/mobile/v1/admin/membres', [], $autre)->status());

    // Quitter l'administration referme l'accès immédiatement.
    $appel('POST', '/api/mobile/v1/admin/verrouiller', [], $jeton);
    $test->same('après verrouillage : code redemandé', 428, $appel('GET', '/api/mobile/v1/admin/membres', [], $jeton)->status());

    // Une vérification expirée ne vaut plus rien.
    $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => $code()], $jeton);
    $connection->execute('UPDATE `mobile_sessions` SET `elevated_until` = NOW() - INTERVAL 1 SECOND WHERE `user_id` = :u', ['u' => $adminId]);
    $test->same('vérification expirée : code redemandé', 428, $appel('GET', '/api/mobile/v1/admin/membres', [], $jeton)->status());

    // Trop d'essais ferment la session mobile.
    $statut = 0;
    for ($i = 0; $i < 5; $i++) {
        $statut = $appel('POST', '/api/mobile/v1/admin/verifier', ['code' => '000000'], $autre)->status();
    }
    $test->same('5 mauvais codes : session fermée', 401, $statut);
    $test->same('session fermée : plus aucun accès', 401, $appel('GET', '/api/mobile/v1/moi', [], $autre)->status());

    $connection->execute('DELETE FROM `user_totp` WHERE `user_id` = :u', ['u' => $adminId]);
    $connection->execute('DELETE FROM `staff_messages` WHERE `author_id` = :u', ['u' => $adminId]);
    $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $adminId, 'b' => $membreId]);
};
