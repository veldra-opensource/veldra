<?php

declare(strict_types=1);

use AtlasTorrent\Services\RememberLoginService;
use AtlasTorrent\Repositories\RememberLoginRepository;

return static function (TestRunner $test): void {
    $test->suite('Reconnexion persistante');
    $token = str_repeat('a', 64);
    $test->same('seule empreinte SHA-256 du jeton', hash('sha256', $token), RememberLoginService::tokenHash($token));
    $test->same('jeton court refusé', null, RememberLoginService::tokenHash('abc'));
    $test->same('jeton illisible refusé', null, RememberLoginService::tokenHash(str_repeat('z', 64)));
    $test->same('jeton absent refusé', null, RememberLoginService::tokenHash(null));
    $test->same('durée absolue 30 jours', 2592000, RememberLoginService::TTL);
    $test->assert('cookie host-only', str_starts_with(RememberLoginService::COOKIE, '__Host-'));
    $test->assert('repository chargé', class_exists(RememberLoginRepository::class));
    $test->same('HTTPS public force Secure malgré un ancien réglage', true, \AtlasTorrent\Core\Session\Session::secureCookie('production', 'https://veldra.example', false));
    $test->same('HTTPS hors production reste sécurisé', true, \AtlasTorrent\Core\Session\Session::secureCookie('local', 'https://veldra.example', false));
    $test->same('HTTP local peut désactiver Secure', false, \AtlasTorrent\Core\Session\Session::secureCookie('local', 'http://localhost:8000', false));
    $test->same('production reste sûre en cas d’URL mal configurée', true, \AtlasTorrent\Core\Session\Session::secureCookie('production', 'http://localhost:8000', false));
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE remember_logins (token_hash TEXT PRIMARY KEY, user_id INTEGER, credential_stamp TEXT, expires_at INTEGER)');
    $connection = new \AtlasTorrent\Core\Database\Connection([], new \AtlasTorrent\Core\Log\Logger(sys_get_temp_dir(), 'critical'));
    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $db);
    $repo = new RememberLoginRepository($connection);
    $old = hash('sha256','old');
    $next = hash('sha256','next');
    $repo->issue($old, 7, str_repeat('b',64), 1000);
    $test->assert('jeton valide avant expiration', $repo->findValid($old,999) !== null);
    $test->same('jeton expiré à la borne', null, $repo->findValid($old,1000));
    $test->assert('rotation atomique', $repo->rotate($old,$next,999));
    $test->assert('rejeu refusé', !$repo->rotate($old,hash('sha256','replay'),999));
    $test->same('expiration non prolongée', 1000, (int) $repo->findValid($next,999)['expires_at']);
    $repo->revoke($next);
    $test->same('jeton révoqué', null, $repo->findValid($next,999));
    $repo->issue($old, 7, str_repeat('b',64), 1000);
    $repo->purge(1000);
    $test->same('purge des jetons expirés', 0, (int) $db->query('SELECT COUNT(*) FROM remember_logins')->fetchColumn());
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, password_hash TEXT, secret_code_hash TEXT, deleted_at TEXT)');
    $db->exec("INSERT INTO users VALUES (7,'hash-original','code-original',NULL)");
    $config = new \AtlasTorrent\Core\Config('');
    $config->set('app.key', str_repeat('k',64));
    $service = new RememberLoginService($repo,
        new \AtlasTorrent\Repositories\UserCredentialRepository($connection),
        new \AtlasTorrent\Repositories\UserRepository($connection), $config);
    $stamp = $service->stamp(7);
    $test->assert('empreinte de preuve calculée', is_string($stamp) && strlen($stamp) === 64);
    $db->exec("UPDATE users SET password_hash='hash-changed' WHERE id=7");
    $test->assert('changement de mot de passe invalide la preuve', $service->stamp(7) !== $stamp);
    $newStamp = $service->stamp(7);
    $db->exec("UPDATE users SET secret_code_hash='code-changed' WHERE id=7");
    $test->assert('changement de code invalide la preuve', $service->stamp(7) !== $newStamp);
    $db->exec("UPDATE users SET deleted_at='deleted' WHERE id=7");
    $test->same('compte supprimé non reconnectable', null, $service->stamp(7));
};
