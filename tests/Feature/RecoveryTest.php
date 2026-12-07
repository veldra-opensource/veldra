<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\RecoveryCodeRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\SupportRequestRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AccountRecoveryService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PasskeyGenerator;
use AtlasTorrent\Services\RecoveryCodeService;
use AtlasTorrent\Validators\RegistrationValidator;

/**
 * Récupération de compte sans email.
 *
 * Deux propriétés à tenir : une preuve fausse ne change jamais rien, et une
 * preuve valide referme derrière elle (sessions closes, code de récupération
 * consommé).
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Récupération (ignoré — base injoignable)');

        return;
    }

    $test->suite('Récupération de compte');

    $hash = new Hash(['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1], new ArrayCache());
    $users = new UserRepository($connection);
    $credentials = new UserCredentialRepository($connection);
    $session = new InMemorySession();

    $recoveryCodes = new RecoveryCodeService(
        $connection,
        $hash,
        new RecoveryCodeRepository($connection),
        new SettingRepository($connection),
    );

    $auth = new AuthService(
        $users,
        $credentials,
        new RoleRepository($connection),
        $recoveryCodes,
        new PasskeyGenerator($config),
        $hash,
        $session,
        new Csrf($session),
        $connection,
        new SettingRepository($connection),
    );

    $recovery = new AccountRecoveryService(
        $connection,
        $users,
        $credentials,
        $recoveryCodes,
        $hash,
        new \AtlasTorrent\Core\Session\SessionFiles($basePath . '/storage/sessions'),
    );

    $nom = 'rec_' . bin2hex(random_bytes(4));
    $motDePasse = 'une-phrase-de-passe-solide';

    $codes = $auth->register($nom, $motDePasse);
    $userId = (int) $users->findByUsername($nom)?->id;

    try {
        // --- Une preuve fausse ne change rien --------------------------------
        $test->throws(
            'un code de récupération faux est refusé',
            ForbiddenException::class,
            static fn () => $recovery->resetPasswordWithRecoveryCode($nom, 'faux-code-de-recuperation', 'un-mot-de-passe-neuf'),
        );

        $test->throws(
            'un pseudo inconnu est refusé de la même façon',
            ForbiddenException::class,
            static fn () => $recovery->resetPasswordWithRecoveryCode('personne-ici', $codes[1], 'un-mot-de-passe-neuf'),
        );

        $test->assert(
            'après un échec, l’ancien mot de passe fonctionne toujours',
            $auth->attempt($nom, $motDePasse) !== null,
        );

        // Un mot de passe faible est refusé, comme à l'inscription.
        $test->throws(
            'un nouveau mot de passe trop court est refusé',
            ForbiddenException::class,
            static fn () => $recovery->resetPasswordWithRecoveryCode($nom, $codes[1], 'court'),
        );

        // --- Mot de passe réinitialisé par un code de récupération -------------
        $encore = 'encore-un-autre-mot-de-passe';
        $recovery->resetPasswordWithRecoveryCode($nom, $codes[0], $encore);

        $test->assert('le code de récupération ouvre le mot de passe', $auth->attempt($nom, $encore) !== null);

        $test->throws(
            'le même code de récupération ne sert pas deux fois',
            ForbiddenException::class,
            static fn () => $recovery->resetPasswordWithRecoveryCode($nom, $codes[0], 'un-mot-de-passe-de-plus'),
        );

        // --- Les sessions sont fermées -------------------------------------------
        // Sur le stockage réel, c'est-à-dire des fichiers. Ce test insérait une
        // ligne dans une table `sessions` qu'aucune ligne de code n'alimente :
        // il vérifiait qu'un DELETE s'exécutait, pas qu'une session se fermait,
        // et il passait alors que la reprise de compte laissait l'ancienne
        // session parfaitement utilisable.
        $dossier = $basePath . '/storage/sessions';
        $fichier = $dossier . '/sess_test' . bin2hex(random_bytes(8));
        file_put_contents($fichier, sprintf('__user_id|i:%d;', $userId));

        // Une session appartenant à quelqu'un d'autre ne doit pas être emportée.
        $voisin = $dossier . '/sess_test' . bin2hex(random_bytes(8));
        file_put_contents($voisin, sprintf('__user_id|i:%d;', $userId + 999000));

        $recovery->resetPasswordWithRecoveryCode($nom, $codes[2], 'dernier-mot-de-passe-choisi');

        $test->assert('la réinitialisation ferme la session du compte', !file_exists($fichier));
        $test->assert('les sessions des autres comptes survivent', file_exists($voisin));

        @unlink($voisin);

        // --- Demandes d'aide ------------------------------------------------------
        $requests = new SupportRequestRepository($connection);
        $id = $requests->open($nom, 'contact@exemple.invalid', 'début août', 'Je partage depuis un an.');

        $test->assert('la demande est en attente', $requests->openCount() >= 1);
        $test->same('le plafond par pseudo est compté', 1, $requests->recentForUsername($nom));

        $test->assert('la clôture réussit', $requests->close($id, $userId, 'handled'));
        $test->assert('une demande close ne se referme pas', !$requests->close($id, $userId, 'handled'));

        $test->same(
            'l’adresse de contact est effacée à la clôture',
            '',
            (string) $connection->scalar('SELECT `contact_email` FROM `support_requests` WHERE `id` = :id', ['id' => $id]),
        );
    } finally {
        $connection->execute('DELETE FROM `support_requests` WHERE `username` = :u', ['u' => $nom]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
