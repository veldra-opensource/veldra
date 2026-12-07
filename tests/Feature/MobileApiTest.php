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
use AtlasTorrent\Services\ApiTokenService;

/**
 * API de l'application mobile, de bout en bout : la vraie application, ses
 * vrais middlewares, la vraie base.
 *
 * Ce qui compte : la connexion exige les trois facteurs et subit les mêmes
 * limites que le site ; le jeton délivré ouvre le chat ; un jeton d'API
 * personnel, lui, ne l'ouvre pas ; la déconnexion coupe le jeton.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1 FROM `mobile_sessions` LIMIT 1');
    } catch (DatabaseException) {
        $test->suite('API mobile (ignorée — base ou table absente)');

        return;
    }

    $test->suite('API mobile');

    // Pas de session PHP en ligne de commande : le magasin en mémoire suffit,
    // l'API mobile n'en dépend pas.
    $container->instance(SessionStore::class, new InMemorySession());

    $hash = $container->make(Hash::class);
    $roleId = (int) $connection->scalar('SELECT `id` FROM `roles` WHERE `name` = :n', ['n' => 'member']);
    $username = 'mobile_' . bin2hex(random_bytes(4));

    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, :r)',
        [
            'u' => $username,
            'c' => UserRepository::canonicalize($username),
            'p' => $hash->make('Phrase de passe 42'),
            's' => $hash->make('01234567'),
            'k' => bin2hex(random_bytes(32)),
            'r' => $roleId,
        ],
    );
    $userId = (int) $connection->scalar(
        'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
        ['c' => UserRepository::canonicalize($username)],
    );

    $appel = static function (string $method, string $path, array $body = [], ?string $jeton = null, array $query = []) use ($application): Response {
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '203.0.113.' . random_int(1, 254)];

        if ($jeton !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $jeton;
        }

        return $application->handle(Request::create($method, $path, $query, $body, $server));
    };
    $json = static fn (Response $r): array => (array) json_decode($r->content(), true);

    // --- Connexion -----------------------------------------------------------
    $faux = $appel('POST', '/api/mobile/v1/connexion', [
        'username' => $username, 'password' => 'Phrase de passe 42', 'secret_code' => '1234567',
    ]);
    $test->same('code faux (zéro initial manquant) : 401', 401, $faux->status());
    $test->same('code faux : message neutre', 'Identifiants incorrects.', $json($faux)['message'] ?? null);
    $test->assert('code faux : aucun jeton', !isset($json($faux)['token']));

    $incomplet = $appel('POST', '/api/mobile/v1/connexion', ['username' => $username, 'password' => 'x']);
    $test->same('code absent : 422', 422, $incomplet->status());

    $ok = $appel('POST', '/api/mobile/v1/connexion', [
        'username' => $username, 'password' => 'Phrase de passe 42', 'secret_code' => '0123 4567', 'device' => "Pixel\n8",
    ]);
    $corps = $json($ok);
    $jeton = (string) ($corps['token'] ?? '');

    $test->same('trois facteurs justes : 200', 200, $ok->status());
    $test->assert('un jeton mobile est délivré', str_starts_with($jeton, 'veldra_m_'));
    $test->same('le profil accompagne le jeton', $username, $corps['user']['username'] ?? null);
    $test->same('seule l’empreinte est stockée', 0, (int) $connection->scalar(
        'SELECT COUNT(*) FROM `mobile_sessions` WHERE `token_hash` = :t',
        ['t' => $jeton],
    ));
    $test->same('nom d’appareil nettoyé', 'Pixel 8', (string) $connection->scalar(
        'SELECT `device_name` FROM `mobile_sessions` WHERE `user_id` = :u',
        ['u' => $userId],
    ));

    // --- Connexion par QR code -----------------------------------------------
    $qr = $container->make(\AtlasTorrent\Services\Mobile\MobileQrLoginService::class);
    $code = $qr->issue($userId);
    $test->same('QR : l’aperçu donne le pseudo', $username, $json($appel('POST', '/api/mobile/v1/connexion/qr/apercu', ['code' => $code]))['username'] ?? null);
    $parQr = $json($appel('POST', '/api/mobile/v1/connexion/qr', ['code' => $code, 'device' => 'Test QR']));
    $test->assert('QR : session ouverte', str_starts_with((string) ($parQr['token'] ?? ''), 'veldra_m_'));
    $test->same('QR : le code ne sert qu’une fois', 401, $appel('POST', '/api/mobile/v1/connexion/qr', ['code' => $code])->status());
    $ancien = $qr->issue($userId);
    $nouveau = $qr->issue($userId);
    $test->same('QR : un nouveau code annule le précédent', 401, $appel('POST', '/api/mobile/v1/connexion/qr', ['code' => $ancien])->status());
    $connection->execute('UPDATE `mobile_qr_logins` SET `expires_at` = NOW() - INTERVAL 1 SECOND WHERE `user_id` = :u', ['u' => $userId]);
    $test->same('QR : code expiré refusé', 401, $appel('POST', '/api/mobile/v1/connexion/qr', ['code' => $nouveau])->status());
    $test->same('QR : code forgé refusé', 401, $appel('POST', '/api/mobile/v1/connexion/qr', ['code' => 'veldra-qr:' . str_repeat('a', 43)])->status());
    $test->same('QR : contenu étranger refusé', 401, $appel('POST', '/api/mobile/v1/connexion/qr/apercu', ['code' => 'https://exemple.test'])->status());
    $connection->execute('DELETE FROM `mobile_sessions` WHERE `device_name` = :d', ['d' => 'Test QR']);

    // Côté site : le QR code n'est délivré qu'après le code secret.
    $sessionWeb = $container->make(\AtlasTorrent\Core\Session\SessionStore::class);
    $container->make(\AtlasTorrent\Services\AuthService::class)->login($userId);
    $page = $container->make(\AtlasTorrent\Controllers\AccessSettingsController::class);
    $page->createMobileQr(Request::create('POST', '/parametres/acces/qr-mobile', [], ['secret_code' => '99999999']));
    $test->same('site : mauvais code secret, pas de QR', 0, (int) $connection->scalar('SELECT COUNT(*) FROM `mobile_qr_logins` WHERE `user_id` = :u AND `used_at` IS NULL AND `expires_at` > NOW()', ['u' => $userId]));
    $page->createMobileQr(Request::create('POST', '/parametres/acces/qr-mobile', [], ['secret_code' => '0123 4567']));
    $test->same('site : bon code secret, un QR valable', 1, (int) $connection->scalar('SELECT COUNT(*) FROM `mobile_qr_logins` WHERE `user_id` = :u AND `used_at` IS NULL AND `expires_at` > NOW()', ['u' => $userId]));
    $container->make(\AtlasTorrent\Core\View\View::class)->share('csrfToken', 'test');
    $test->assert('site : la page affiche le QR code une fois', str_contains($page->index()->content(), '<svg'));
    for ($i = 0; $i < 5; $i++) {
        $page->createMobileQr(Request::create('POST', '/parametres/acces/qr-mobile', [], ['secret_code' => '99999999']));
    }
    $test->same('site : 5 codes secrets faux ferment la session', null, $sessionWeb->get('__user_id'));
    $sessionWeb->forget('__user_id');

    // --- Accès avec le jeton -------------------------------------------------
    $test->same('sans jeton : 401', 401, $appel('GET', '/api/mobile/v1/moi')->status());
    $test->same('jeton dans l’URL refusé', 401, $appel('GET', '/api/mobile/v1/moi', [], null, ['apikey' => $jeton])->status());

    $moi = $appel('GET', '/api/mobile/v1/moi', [], $jeton);
    $test->same('jeton mobile : /moi répond', 200, $moi->status());
    $test->same('jeton mobile : bon compte', $userId, $json($moi)['user']['id'] ?? null);

    $salons = $appel('GET', '/api/mobile/v1/chat/salons', [], $jeton);
    $test->same('chat : salons lisibles', 200, $salons->status());
    $test->assert('chat : la liste des salons est fournie', is_array($json($salons)['channels'] ?? null));

    // Le jeton personnel d'API ne donne jamais accès au chat : il est fait
    // pour les outils tiers, pas pour parler au nom du membre.
    $personnel = $container->make(ApiTokenService::class)->create($userId, 'Outil tiers')['token'];
    $test->same('jeton personnel refusé par l’API mobile', 401, $appel('GET', '/api/mobile/v1/chat/salons', [], $personnel)->status());
    $test->same('jeton mobile refusé par l’API v1', 401, $appel('GET', '/api/v1/moi', [], $jeton)->status());

    // Aucun jeton CSRF n'est demandé : la preuve est l'en-tête Authorization.
    $salon = (string) ($json($salons)['channels'][0]['slug'] ?? '');

    if ($salon !== '') {
        $envoi = $appel('POST', '/api/mobile/v1/chat/' . $salon, ['content' => 'Bonjour depuis le téléphone'], $jeton);
        $test->same('chat : un membre peut écrire', 200, $envoi->status());
        $test->same('chat : le message revient tel qu’affiché', 'Bonjour depuis le téléphone', $json($envoi)['message']['content'] ?? null);

        $lus = $appel('GET', '/api/mobile/v1/chat/' . $salon . '/messages', [], $jeton);
        $test->assert('chat : le message est relu', in_array(
            'Bonjour depuis le téléphone',
            array_column($json($lus)['messages'] ?? [], 'content'),
            true,
        ));

        $connection->execute('DELETE FROM `chat_messages` WHERE `user_id` = :u', ['u' => $userId]);
    }

    // --- Accueil, catalogue, favoris ----------------------------------------
    $accueil = $appel('GET', '/api/mobile/v1/accueil', [], $jeton);
    $test->same('accueil : 200', 200, $accueil->status());
    $test->assert('accueil : dernières sorties', is_array($json($accueil)['latest'] ?? null));
    $test->assert('accueil : compteur de messages', is_int($json($accueil)['unread_messages'] ?? null));

    $catalogue = $json($appel('GET', '/api/mobile/v1/torrents', [], $jeton));
    $test->assert('catalogue : liste paginée', isset($catalogue['items'], $catalogue['pages']));
    $premier = (int) ($catalogue['items'][0]['id'] ?? 0);

    if ($premier > 0) {
        $fiche = $json($appel('GET', '/api/mobile/v1/torrents/' . $premier, [], $jeton));
        $test->same('fiche : bon torrent', $premier, $fiche['torrent']['id'] ?? null);
        $test->assert('fiche : description et fichiers', isset($fiche['torrent']['description_html'], $fiche['torrent']['files']));
        $test->assert('fiche : aucune colonne brute (info_hash)', !isset($fiche['torrent']['info_hash']));

        $favori = $json($appel('POST', '/api/mobile/v1/torrents/' . $premier . '/favori', [], $jeton));
        $test->same('favori : ajouté', true, $favori['favorite'] ?? null);
        $commentaire = (int) ($json($appel('POST', '/api/mobile/v1/torrents/' . $premier . '/commentaires', ['content' => 'Merci pour le partage'], $jeton))['id'] ?? 0);
        $test->assert('commentaire publié', $commentaire > 0);
        $test->same('commentaire : réponse', 200, $appel('POST', '/api/mobile/v1/torrents/' . $premier . '/commentaires/' . $commentaire . '/reponse', ['content' => 'Je réponds'], $jeton)->status());
        $test->same('commentaire : voter pour soi-même refusé', 403, $appel('POST', '/api/mobile/v1/torrents/' . $premier . '/commentaires/' . $commentaire . '/vote', [], $jeton)->status());
        $test->assert('nfo : réponse propre', in_array($appel('GET', '/api/mobile/v1/torrents/' . $premier . '/nfo', [], $jeton)->status(), [200, 404], true));
        $connection->execute('DELETE FROM `torrent_comments` WHERE `user_id` = :u', ['u' => $userId]);
        $favoris = $json($appel('GET', '/api/mobile/v1/favoris', [], $jeton));
        $test->same('favoris : le torrent y figure', [$premier], array_column($favoris['items'] ?? [], 'id'));
        $appel('POST', '/api/mobile/v1/torrents/' . $premier . '/favori', [], $jeton);
    }

    $test->assert('catégories listées', count($json($appel('GET', '/api/mobile/v1/categories', [], $jeton))['items'] ?? []) > 0);
    $test->same('capture inconnue : 404', 404, $appel('GET', '/api/mobile/v1/captures/' . str_repeat('0', 32) . '.webp', [], $jeton)->status());

    // --- Messagerie ----------------------------------------------------------
    $destinataire = (string) $connection->scalar(
        'SELECT `username` FROM `users` WHERE `id` <> :u AND `deleted_at` IS NULL ORDER BY `id` LIMIT 1',
        ['u' => $userId],
    );
    $envoi = $appel('POST', '/api/mobile/v1/messages', [
        'recipients' => $destinataire, 'subject' => 'Depuis le téléphone', 'content' => 'Bonjour !',
    ], $jeton);
    $conversation = (int) ($json($envoi)['id'] ?? 0);
    $test->same('message : envoyé', 200, $envoi->status());
    $test->same('message : destinataire inconnu refusé', 422, $appel('POST', '/api/mobile/v1/messages', [
        'recipients' => 'personne_' . bin2hex(random_bytes(4)), 'content' => 'x',
    ], $jeton)->status());

    if ($conversation > 0) {
        $test->same('message : réponse', 200, $appel('POST', '/api/mobile/v1/messages/' . $conversation . '/repondre', ['content' => 'Encore moi'], $jeton)->status());
        $fil = $json($appel('GET', '/api/mobile/v1/messages/' . $conversation, [], $jeton));
        $test->same('message : le fil contient les deux messages', ['Bonjour !', 'Encore moi'], array_column($fil['items'] ?? [], 'content'));
        $test->same('boîte : la conversation est listée', [$conversation], array_column($json($appel('GET', '/api/mobile/v1/messages', [], $jeton))['direct']['items'] ?? [], 'id'));
        $premierMsg = (int) ($fil['items'][0]['id'] ?? 0);
        $test->same('message : modifier son message', 200, $appel('POST', '/api/mobile/v1/messages/' . $conversation . '/messages/' . $premierMsg . '/modifier', ['content' => 'Bonjour (corrigé)'], $jeton)->status());
        $test->same('message : épingler', 200, $appel('POST', '/api/mobile/v1/messages/' . $conversation . '/epingler', [], $jeton)->status());
        $test->same('message : archiver', 200, $appel('POST', '/api/mobile/v1/messages/' . $conversation . '/archiver', [], $jeton)->status());
        $test->same('message : action inconnue', 404, $appel('POST', '/api/mobile/v1/messages/' . $conversation . '/supprimer', [], $jeton)->status());
        $test->assert('message : recherche', in_array($conversation, array_column($json($appel('GET', '/api/mobile/v1/messages/recherche', [], $jeton, ['q' => 'corrigé']))['items'] ?? [], 'conversation_id'), true));
        $test->same('signalement d’un message privé', 200, $appel('POST', '/api/mobile/v1/signaler', ['type' => 'message', 'id' => $premierMsg, 'reason' => 'spam'], $jeton)->status());
        $test->same('signalement : type inconnu refusé', 403, $appel('POST', '/api/mobile/v1/signaler', ['type' => 'torrent', 'id' => 1, 'reason' => 'spam'], $jeton)->status());
        $connection->execute('DELETE FROM `reports` WHERE `reporter_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `conversations` WHERE `id` = :id', ['id' => $conversation]);
    }

    $hr = $json($appel('GET', '/api/mobile/v1/hit-and-run', [], $jeton));
    $test->assert('hit & run : liste et règles', isset($hr['items'], $hr['stats'], $hr['required_hours']));

    // --- Notifications --------------------------------------------------------
    $premier = $json($appel('GET', '/api/mobile/v1/notifications/nouvelles', [], $jeton, ['forum_tout' => '1']));
    $test->assert('nouvelles : repère de date fourni', preg_match('/^\d{4}-\d{2}-\d{2} /', (string) ($premier['server_time'] ?? '')) === 1);
    $test->same('nouvelles : rien au premier passage', [], $premier['notifications'] ?? null);
    $test->assert('nouvelles : repère du forum fourni', is_int($premier['latest_post_id'] ?? null));
    $test->assert('nouvelles : pas de compteurs staff pour un membre', array_key_exists('staff', $premier) && $premier['staff'] === null);
    $container->make(\AtlasTorrent\Services\NotificationService::class)
        ->notify($userId, 'forum.reply', 'Réponse de test', '/forum', null);
    $suite = $json($appel('GET', '/api/mobile/v1/notifications/nouvelles', [], $jeton, ['depuis' => date('Y-m-d H:i:s', strtotime((string) $premier['server_time']) - 1)]));
    $test->assert('nouvelles : la notification apparaît', in_array('Réponse de test', array_column($suite['notifications'] ?? [], 'title'), true));
    $liste = $json($appel('GET', '/api/mobile/v1/notifications', [], $jeton));
    $test->assert('notifications : liste', ($liste['unread'] ?? 0) >= 1);
    $test->same('notifications : tout lu', 200, $appel('POST', '/api/mobile/v1/notifications/tout-lu', [], $jeton)->status());
    $test->same('notifications : compteur remis à zéro', 0, $json($appel('GET', '/api/mobile/v1/notifications', [], $jeton))['unread'] ?? null);

    // --- Forum ---------------------------------------------------------------
    $forum = $json($appel('GET', '/api/mobile/v1/forum', [], $jeton));
    $slug = (string) ($forum['categories'][0]['forums'][0]['slug'] ?? '');
    $test->assert('forum : catégories et forums', $slug !== '');

    if ($slug !== '' && ($forum['can_create_topic'] ?? false)) {
        $sujet = (int) ($json($appel('POST', '/api/mobile/v1/forum/' . $slug . '/sujets', [
            'title' => 'Sujet depuis le téléphone', 'content' => 'Premier message',
        ], $jeton))['id'] ?? 0);
        $test->assert('forum : sujet créé', $sujet > 0);
        $test->same('forum : réponse', 200, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/repondre', ['content' => 'Deuxième message'], $jeton)->status());
        $fil = $json($appel('GET', '/api/mobile/v1/forum/sujets/' . $sujet, [], $jeton, ['page' => '0']));
        $test->same('forum : page 0 ouvre la dernière', 2, count($fil['topic']['items'] ?? []));
        $liste = $json($appel('GET', '/api/mobile/v1/forum/' . $slug, [], $jeton));
        $test->assert('forum : le sujet est listé', in_array($sujet, array_column($liste['topics']['items'] ?? [], 'id'), true));
        $fil = $json($appel('GET', '/api/mobile/v1/forum/sujets/' . $sujet, [], $jeton, ['page' => '0']));
        $premierMessage = (int) ($fil['topic']['items'][0]['id'] ?? 0);
        $test->assert('forum : son propre message est modifiable', ($fil['topic']['items'][0]['can_edit'] ?? false) === true);
        $test->same('forum : modification', 200, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/messages/' . $premierMessage . '/modifier', ['content' => 'Premier message corrigé'], $jeton)->status());
        $test->same('forum : suivre le sujet', true, $json($appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/suivre', [], $jeton))['subscribed'] ?? null);
        $test->assert('forum : recherche', in_array($sujet, array_column($json($appel('GET', '/api/mobile/v1/forum/recherche', [], $jeton, ['q' => 'téléphone']))['items'] ?? [], 'id'), true));

        // Un membre sans droit de modération est refusé par le serveur, quoi
        // que l'application affiche.
        $test->same('forum : épingler refusé à un membre', 403, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/epingler', [], $jeton)->status());
        $test->same('forum : supprimer un sujet refusé à un membre', 403, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/supprimer', [], $jeton)->status());
        $test->same('forum : supprimer un message refusé à un membre', 403, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/messages/' . $premierMessage . '/supprimer', [], $jeton)->status());
        $test->same('forum : message d’un autre sujet introuvable', 404, $appel('POST', '/api/mobile/v1/forum/sujets/' . ($sujet + 100000) . '/messages/' . $premierMessage . '/modifier', ['content' => 'x x'], $jeton)->status());

        $test->same('forum : réagir à son propre message refusé', 403, $appel('POST', '/api/mobile/v1/forum/sujets/' . $sujet . '/messages/' . $premierMessage . '/reaction', ['reaction' => 'thanks'], $jeton)->status());
        $test->assert('forum : réactions décrites par message', isset($fil['topic']['items'][0]['reactions']['helpful']));
        $connection->execute('DELETE FROM `forum_topics` WHERE `id` = :id', ['id' => $sujet]);
    }

    // --- Jeux et bonus mobile -------------------------------------------------
    $reglages = $container->make(\AtlasTorrent\Repositories\SettingRepository::class);
    $avant = [
        'games.enabled' => $reglages->value('games.enabled'),
        'games.coinflip_cost' => $reglages->value('games.coinflip_cost'),
        'games.mobile_second_chance_percent' => $reglages->value('games.mobile_second_chance_percent'),
    ];
    $reglages->upsert('games.enabled', '1');
    $reglages->upsert('games.coinflip_cost', '10');
    $reglages->upsert('games.mobile_second_chance_percent', '100');

    $container->make(\AtlasTorrent\Repositories\BonusRepository::class)
        ->record($userId, 5000, \AtlasTorrent\Services\BonusService::REASON_GRANT, \AtlasTorrent\Services\BonusService::SUBJECT_STAFF, null);
    $container->make(\AtlasTorrent\Services\BonusService::class)->refresh($userId);
    $solde = static fn (): float => (float) $connection->scalar('SELECT `bonus_points` FROM `users` WHERE `id` = :id', ['id' => $userId]);

    $jeux = $json($appel('GET', '/api/mobile/v1/jeux', [], $jeton));
    $test->same('jeux : bonus plafonné et annoncé', \AtlasTorrent\Services\Games\MobileGameBonus::MAX_PERCENT, $jeux['mobile_bonus']['second_chance_percent'] ?? null);
    $test->assert('jeux : pas de seconde chance sur un multiplicateur choisi (limbo)', !isset($jeux['mobile_bonus']['per_game']['limbo']));
    $test->assert('jeux : pile ou face plafonné par le garde-fou de RTP', ($jeux['mobile_bonus']['per_game']['coinflip'] ?? 0) > 0
        && ($jeux['mobile_bonus']['per_game']['coinflip'] ?? 99) < 10);
    $test->assert('jeux : catalogue fourni', count($jeux['games'] ?? []) > 10);

    $depart = $solde();
    $gains = 0;
    $secondes = 0;

    for ($i = 0; $i < 40; $i++) {
        $partie = $json($appel('POST', '/api/mobile/v1/jeux/jouer', ['game' => 'slots'], $jeton));
        $gains += (int) ($partie['reward'] ?? 0);
        $secondes += ($partie['data']['mobile_second_chance'] ?? false) ? 1 : 0;
    }

    $test->assert('jeux : la seconde chance mobile se déclenche', $secondes > 0);
    $test->same('jeux : une seule mise débitée par partie', $depart - 40 * $container->make(\AtlasTorrent\Services\Games\GameCatalog::class)->costOf('slots') + $gains, $solde());

    // Le site lui-même ne donne jamais la seconde chance.
    $web = $container->make(\AtlasTorrent\Services\Games\GameService::class);
    $webSecondes = 0;

    for ($i = 0; $i < 40; $i++) {
        $webSecondes += ($web->play($userId, 'slots')['data']['mobile_second_chance'] ?? false) ? 1 : 0;
    }

    $test->same('jeux : aucune seconde chance sur le web', 0, $webSecondes);

    $reglages->upsert('games.mobile_second_chance_percent', '0');
    $zero = 0;

    for ($i = 0; $i < 20; $i++) {
        $partie = $json($appel('POST', '/api/mobile/v1/jeux/jouer', ['game' => 'slots'], $jeton));
        $zero += ($partie['data']['mobile_second_chance'] ?? false) ? 1 : 0;
    }

    $test->same('jeux : bonus à 0 %, aucune seconde chance', 0, $zero);
    $test->same('jeux : choix invalide refusé', 422, $appel('POST', '/api/mobile/v1/jeux/jouer', ['game' => 'coinflip', 'choice' => 'tranche'], $jeton)->status());

    foreach ($avant as $cle => $valeur) {
        if ($valeur !== null) {
            $reglages->upsert($cle, $valeur);
        }
    }

    // --- Roue de la fortune et succès ----------------------------------------
    $roue = $json($appel('GET', '/api/mobile/v1/roue', [], $jeton));
    $test->assert('roue : disponible au premier passage', ($roue['available'] ?? false) === true);
    $test->same('roue : probabilités publiques, total 100 %', 100.0, round(array_sum(array_column($roue['prizes'] ?? [], 'percent')), 1));
    $tour = $appel('POST', '/api/mobile/v1/roue/tourner', [], $jeton);
    $gain = $json($tour);
    $test->same('roue : premier tour accepté', 200, $tour->status());
    $test->assert('roue : la case gagnée est dans le barème', isset(\AtlasTorrent\Services\Mobile\MobileWheelService::PRIZES[$gain['index'] ?? -1]));
    $test->assert('roue : succès « Premier tour »', in_array('Premier tour', $gain['achievements'] ?? [], true));
    $test->same('roue : second tour du jour refusé', 429, $appel('POST', '/api/mobile/v1/roue/tourner', [], $jeton)->status());
    $test->assert('roue : indisponible jusqu’à demain', ($json($appel('GET', '/api/mobile/v1/roue', [], $jeton))['available'] ?? true) === false);

    // Série : la veille comptée, le 7e jour décerne « Fidèle au poste ».
    $connection->execute(
        'UPDATE `mobile_wheel` SET `last_spin_on` = CURDATE() - INTERVAL 1 DAY, `streak` = 6 WHERE `user_id` = :u',
        ['u' => $userId],
    );
    $serie = $json($appel('POST', '/api/mobile/v1/roue/tourner', [], $jeton));
    $test->same('roue : série de 7 jours', 7, $serie['streak'] ?? 0);
    $test->assert('roue : succès « Fidèle au poste »', in_array('Fidèle au poste', $serie['achievements'] ?? [], true));

    // Le tirage suit les poids : bornes du barème.
    $test->same('roue : tirage 1 → première case', 0, \AtlasTorrent\Services\Mobile\MobileWheelService::draw(1));
    $test->same('roue : dernier tirage → dernière case', count(\AtlasTorrent\Services\Mobile\MobileWheelService::PRIZES) - 1,
        \AtlasTorrent\Services\Mobile\MobileWheelService::draw(\AtlasTorrent\Services\Mobile\MobileWheelService::totalWeight()));

    $succes = $json($appel('GET', '/api/mobile/v1/succes', [], $jeton))['achievements'] ?? [];
    $acquis = array_column(array_filter($succes, static fn (array $s): bool => $s['owned']), 'slug');
    $test->assert('succès : connexion depuis l’application', in_array('mobile_first_login', $acquis, true));
    $test->assert('succès : seuls les succès mobiles sont listés', $succes !== [] && array_filter(array_column($succes, 'slug'), static fn (string $s): bool => !str_starts_with($s, 'mobile_')) === []);
    $test->assert('succès : aucune route pour en réclamer un', in_array(
        $appel('POST', '/api/mobile/v1/succes', ['slug' => 'mobile_wheel_jackpot'], $jeton)->status(),
        [404, 405],
        true,
    ));

    // --- Rapport de bug -------------------------------------------------------
    $reglagesGithub = $container->make(\AtlasTorrent\Core\Config::class);
    $reglagesGithub->set('github.bug_reports.token', '');
    $test->same('bug : sans jeton serveur, désactivé', false, $json($appel('GET', '/api/mobile/v1/rapport-bug', [], $jeton))['enabled'] ?? null);
    $test->same('bug : sans jeton serveur, 503', 503, $appel('POST', '/api/mobile/v1/rapport-bug', ['title' => 'Plantage', 'description' => 'L’écran reste blanc.'], $jeton)->status());

    $envoye = new class implements \AtlasTorrent\Core\Http\HttpClientInterface {
        /** @var list<array{url: string, payload: array<string, mixed>, headers: array<string, string>}> */
        public array $appels = [];

        public function post(string $url, array $payload, array $headers = []): array
        {
            $this->appels[] = ['url' => $url, 'payload' => $payload, 'headers' => $headers];

            return ['ok' => true, 'status' => 201, 'body' => json_encode(['number' => 42, 'html_url' => 'https://github.com/o/r/issues/42'])];
        }

        public function get(string $url, array $headers = []): array
        {
            return ['ok' => false, 'status' => 0, 'body' => ''];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => false, 'status' => 0, 'body' => ''];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return [];
        }
    };
    $vraiClient = $container->make(\AtlasTorrent\Core\Http\HttpClientInterface::class);
    $container->instance(\AtlasTorrent\Core\Http\HttpClientInterface::class, $envoye);
    $reglagesGithub->set('github.bug_reports.token', 'jeton-de-test');

    $rapport = $appel('POST', '/api/mobile/v1/rapport-bug', [
        'title' => 'Le chat se fige',
        'description' => "Après 10 min le chat se fige. Mon IP 192.168.1.20, passkey 0123456789abcdef0123456789abcdef, lien https://veldra.cc/rss?passkey=abc",
        'app_version' => '0.8.0',
        'device' => 'Galaxy Z Fold',
    ], $jeton);
    $test->same('bug : issue créée', 201, $rapport->status());
    $test->same('bug : numéro renvoyé', 42, $json($rapport)['number'] ?? 0);
    $corps = (string) ($envoye->appels[0]['payload']['body'] ?? '');
    $test->assert('bug : jeton dans l’en-tête, côté serveur', ($envoye->appels[0]['headers']['Authorization'] ?? '') === 'Bearer jeton-de-test');
    $test->assert('bug : ni IP, ni passkey, ni paramètres de lien', !str_contains($corps, '192.168') && !str_contains($corps, '0123456789abcdef') && !str_contains($corps, 'passkey=abc'));
    $test->assert('bug : aucun pseudo dans l’issue', !str_contains($corps, $username) && !str_contains((string) ($envoye->appels[0]['payload']['title'] ?? ''), $username));

    $statuts = [];

    for ($i = 0; $i < 3; $i++) {
        $statuts[] = $appel('POST', '/api/mobile/v1/rapport-bug', ['title' => 'Encore un bug', 'description' => 'Description suffisante.'], $jeton)->status();
    }

    $test->same('bug : limite de 3 rapports par heure', [201, 201, 429], $statuts);
    $test->same('bug : la requête refusée n’atteint pas GitHub', 3, count($envoye->appels));
    $container->instance(\AtlasTorrent\Core\Http\HttpClientInterface::class, $vraiClient);
    $reglagesGithub->set('github.bug_reports.token', '');

    // --- Sessions et déconnexion ---------------------------------------------
    $liste = $json($appel('GET', '/api/mobile/v1/sessions', [], $jeton))['sessions'] ?? [];
    $test->same('une session listée, marquée courante', [true], array_column($liste, 'current'));

    $test->same('déconnexion : 200', 200, $appel('POST', '/api/mobile/v1/deconnexion', [], $jeton)->status());
    $test->same('après déconnexion : le jeton ne marche plus', 401, $appel('GET', '/api/mobile/v1/moi', [], $jeton)->status());

    // Une session expirée ne vaut plus rien, même jamais révoquée.
    $autre = $json($appel('POST', '/api/mobile/v1/connexion', [
        'username' => $username, 'password' => 'Phrase de passe 42', 'secret_code' => '01234567',
    ]))['token'] ?? '';
    $connection->execute(
        'UPDATE `mobile_sessions` SET `expires_at` = NOW() - INTERVAL 1 MINUTE WHERE `user_id` = :u',
        ['u' => $userId],
    );
    $test->same('session expirée : 401', 401, $appel('GET', '/api/mobile/v1/moi', [], (string) $autre)->status());

    // Changer de mot de passe déconnecte les téléphones.
    $troisieme = (string) ($json($appel('POST', '/api/mobile/v1/connexion', [
        'username' => $username, 'password' => 'Phrase de passe 42', 'secret_code' => '01234567',
    ]))['token'] ?? '');
    $test->same('nouvelle session valide', 200, $appel('GET', '/api/mobile/v1/moi', [], $troisieme)->status());
    $container->make(\AtlasTorrent\Services\AccountService::class)
        ->changePassword($userId, 'Phrase de passe 42', 'Nouvelle phrase solide 2026 !');
    $test->same('mot de passe changé : les sessions mobiles tombent', 401, $appel('GET', '/api/mobile/v1/moi', [], $troisieme)->status());

    // --- Blocage après trop d'échecs -----------------------------------------
    $max = $container->make(\AtlasTorrent\Services\LoginThrottle::class)->maxAttempts();
    $statut = 0;

    for ($i = 0; $i <= $max + 1; $i++) {
        $statut = $appel('POST', '/api/mobile/v1/connexion', [
            'username' => $username, 'password' => 'mauvais', 'secret_code' => '0',
        ])->status();
    }

    $test->same('trop d’échecs : 429', 429, $statut);
    $test->same('bloqué même avec les bons facteurs', 429, $appel('POST', '/api/mobile/v1/connexion', [
        'username' => $username, 'password' => 'Nouvelle phrase solide 2026 !', 'secret_code' => '01234567',
    ])->status());

    // --- Nettoyage -----------------------------------------------------------
    foreach (['mobile_wheel', 'mobile_counters', 'user_badges', 'upload_credits', 'bonus_events'] as $table) {
        $connection->execute("DELETE FROM `{$table}` WHERE `user_id` = :id", ['id' => $userId]);
    }
    $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    $test->same('nettoyage : sessions supprimées avec le compte', 0, (int) $connection->scalar(
        'SELECT COUNT(*) FROM `mobile_sessions` WHERE `user_id` = :u',
        ['u' => $userId],
    ));
};
