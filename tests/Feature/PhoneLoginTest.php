<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\WebLoginRepository;
use AtlasTorrent\Services\PhoneLoginService;

/**
 * Connexion au site confirmée depuis le téléphone : usage unique, activation
 * obligatoire, aucune approbation sans la fonction.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `web_login_requests`');
    } catch (DatabaseException) {
        $test->suite('Connexion par téléphone (ignorée — base ou table absente)');

        return;
    }

    $test->suite('Connexion par téléphone');
    $service = $container->make(PhoneLoginService::class);
    $hash = $container->make(Hash::class);

    $nom = 'tel_' . bin2hex(random_bytes(4));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
        [
            'u' => $nom, 'c' => UserRepository::canonicalize($nom),
            'p' => $hash->make('Phrase de passe 42'), 's' => $hash->make('inutilise'),
            'k' => bin2hex(random_bytes(32)), 'r' => 'member',
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);

    // Sans activation, l'approbation est sans effet.
    $code = $service->start();
    $test->assert('le code porte le préfixe attendu', str_starts_with($code, PhoneLoginService::PREFIX));
    $test->same('demande en attente', 'pending', $service->status($code));
    $test->same('approbation refusée sans activation', false, $service->approve($userId, $code));
    $test->same('rien à consommer', null, $service->consume($code));

    // Activée, la demande s'approuve puis se consomme une seule fois.
    $service->enable($userId);
    $test->same('fonction activée', true, $service->isEnabled($userId));
    $test->same('approbation acceptée', true, $service->approve($userId, $code));
    $test->same('approbation unique', false, $service->approve($userId, $code));
    $test->same('demande approuvée', 'approved', $service->status($code));
    $test->same('consommation : le bon compte', $userId, $service->consume($code));
    $test->same('consommation unique', null, $service->consume($code));
    $test->same('demande consommée', 'gone', $service->status($code));

    // Codes invalides.
    $test->same('code inconnu', 'gone', $service->status(PhoneLoginService::PREFIX . 'inconnu'));
    $test->same('mauvais préfixe', false, $service->approve($userId, 'autre:abc'));

    // Une demande expirée ne s'approuve plus.
    $expire = $service->start();
    $connection->execute('UPDATE `web_login_requests` SET `expires_at` = NOW() - INTERVAL 1 SECOND WHERE `used_at` IS NULL AND `approved_at` IS NULL');
    $test->same('demande expirée refusée', false, $service->approve($userId, $expire));

    // Nombre à confirmer : avec l'option, l'approbation exige le nombre de la page.
    $config = new Config(dirname(__DIR__, 2) . '/config');
    $config->load();
    $config->set('security.phone_login.number_match', true);
    $strict = new PhoneLoginService($container->make(WebLoginRepository::class), $config);
    $nombre = $strict->start();
    $test->same('nombre exigé : absent refusé', false, $strict->approve($userId, $nombre));
    $test->same('nombre exigé : faux refusé', false, $strict->approve($userId, $nombre, $strict->number($nombre) === '00' ? '01' : '00'));
    $test->same('nombre exigé : bon nombre accepté', true, $strict->approve($userId, $nombre, $strict->number($nombre)));
    $test->assert('le nombre a deux chiffres', preg_match('/^\d{2}$/', $strict->number($nombre)) === 1);

    // Désactiver retire la fonction et annule ce qui était approuvé.
    $prete = $service->start();
    $service->approve($userId, $prete);
    $service->disable($userId);
    $test->same('fonction désactivée', false, $service->isEnabled($userId));
    $test->same('approuvée mais désactivée : rien à consommer', null, $service->consume($prete));

    $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
};
