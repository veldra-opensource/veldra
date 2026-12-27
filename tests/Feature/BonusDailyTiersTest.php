<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Bonus\DailyTiers;
use AtlasTorrent\Services\BonusService;

/**
 * Paliers dégressifs quotidiens des points de seed.
 *
 * La classe pure est testée seule, puis le service contre la base réelle :
 * amortissement, avance de la base de seed, interrupteur.
 */
return static function (TestRunner $test): void {
    $test->suite('Paliers quotidiens : calcul');

    $paliers = new DailyTiers(2000.0, 5000.0, 0.5, 0.1);
    $test->same('sous le premier seuil : plein tarif', 1500.0, $paliers->apply(0.0, 1500.0));
    $test->same('à cheval sur le premier seuil', 1250.0, $paliers->apply(1500.0, 2000.0));
    $test->same('dans le palier à 50 %', 500.0, $paliers->apply(3000.0, 1000.0));
    $test->same('au-delà du second seuil : 10 %', 100.0, $paliers->apply(6000.0, 1000.0));
    $test->same('un gros gain traverse les trois paliers', 5237.1, $paliers->apply(0.0, 22371.0));
    $test->same('gain nul', 0.0, $paliers->apply(100.0, 0.0));
    $test->same('total négatif ignoré', 100.0, $paliers->apply(-50.0, 100.0));

    $enDeux = $paliers->apply(0.0, 2500.0);
    $test->same(
        'gain en deux fois = gain en une fois',
        $paliers->apply(0.0, 9000.0),
        round($paliers->apply(0.0, 2500.0) + $paliers->apply($enDeux, 6500.0), 2),
    );

    $incoherent = new DailyTiers(3000.0, 1000.0, 2.0, -1.0);
    $test->same('seuil haut remonté au seuil bas, taux bornés', 3000.0, $incoherent->apply(0.0, 5000.0));

    $basePath = dirname(__DIR__, 2);
    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();
    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Paliers quotidiens : service (ignoré — base injoignable)');

        return;
    }

    $test->suite('Paliers quotidiens : service');

    $settings = new SettingRepository($connection);
    $users = new UserRepository($connection);
    $journal = new \AtlasTorrent\Services\Staff\ModerationLogService(
        new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
        $config,
    );
    $bonus = new BonusService(new BonusRepository($connection), $users, $settings, $connection, $journal,
        new \AtlasTorrent\Services\NotificationService(
            new \AtlasTorrent\Repositories\NotificationRepository($connection),
            new \AtlasTorrent\Services\PreferenceService(
                new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
            ),
        )
    );

    $valeurs = [
        'bonus.enabled' => '1',
        'bonus.seed_rate_per_hour' => '1',
        'bonus.reputation_cap' => '200',
        'bonus.daily_tiers_enabled' => '1',
        'bonus.daily_full_limit' => '100',
        'bonus.daily_half_limit' => '200',
        'bonus.daily_half_percent' => '50',
        'bonus.daily_over_percent' => '0',
    ];
    $saved = [];
    $definir = static function (string $clef, string $valeur) use ($connection): void {
        $connection->execute(
            'INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`)
             VALUES (:k, :v, "string", "bonus", 0)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['k' => $clef, 'v' => $valeur],
        );
    };

    foreach ($valeurs as $clef => $valeur) {
        $saved[$clef] = $settings->value($clef);
        $definir($clef, $valeur);
    }

    $roleId = (int) $connection->scalar('SELECT `id` FROM `roles` WHERE `name` = :n', ['n' => 'newcomer']);
    $crees = [];

    $creer = static function (int $seedSeconds) use ($connection, $roleId, &$crees): int {
        $username = 'tiertest_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`, `seedtime_seconds`)
             VALUES (:u, :c, :p, :s, :k, :r, :t)',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $roleId,
                't' => $seedSeconds,
            ],
        );
        $id = (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );
        $crees[] = $id;

        return $id;
    };

    try {
        // 150 h de seed = 150 points bruts : 100 pleins + 50 à 50 % = 125.
        $id = $creer(3600 * 150);
        $test->same('150 points bruts → 125 crédités', 125.0, $bonus->earnSeedBonus($users->findById($id)));

        // 100 h de plus : 250 bruts au total = 100 pleins + 50 à 50 % + 100 à 0 % = 125 → 25 de plus.
        $connection->execute('UPDATE `users` SET `seedtime_seconds` = :s WHERE `id` = :id', ['s' => 3600 * 250, 'id' => $id]);
        $test->same('le total du jour est pris en compte', 25.0, $bonus->earnSeedBonus($users->findById($id)));

        // Au-delà du second seuil (taux 0 %) : gain amorti à zéro, base avancée.
        $connection->execute('UPDATE `users` SET `seedtime_seconds` = :s WHERE `id` = :id', ['s' => 3600 * 400, 'id' => $id]);
        $test->same('au-delà des seuils : rien de plus', 0.0, $bonus->earnSeedBonus($users->findById($id)));
        $test->same(
            'la base de seed a avancé malgré un gain nul',
            3600 * 400,
            (new BonusRepository($connection))->seedBase($id),
        );
        $test->same('rejouer ne crédite rien', 0.0, $bonus->earnSeedBonus($users->findById($id)));

        // Interrupteur : plein tarif.
        $definir('bonus.daily_tiers_enabled', '0');
        $idLibre = $creer(3600 * 150);
        $test->same('paliers coupés : 150 points crédités', 150.0, $bonus->earnSeedBonus($users->findById($idLibre)));
    } finally {
        foreach ($crees as $id) {
            $connection->execute('DELETE FROM `bonus_events` WHERE `user_id` = :id', ['id' => $id]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }

        foreach ($valeurs as $clef => $_) {
            if ($saved[$clef] === null) {
                $connection->execute('DELETE FROM `settings` WHERE `key` = :k', ['k' => $clef]);
            } else {
                $connection->execute('UPDATE `settings` SET `value` = :v WHERE `key` = :k', ['k' => $clef, 'v' => $saved[$clef]]);
            }
        }
    }
};
