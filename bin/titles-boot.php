<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Log\Logger;

/**
 * Démarrage commun des scripts `titles-*` : charge l'environnement et rend la
 * connexion à la base du site. Inclus par `bin/titles-preview` et `bin/titles-apply`.
 */
$basePath = dirname(__DIR__);

require_once $basePath . '/vendor/autoload.php';

Env::load($basePath . '/.env');

$config = new Config($basePath . '/config');
$config->load();

date_default_timezone_set((string) $config->get('app.timezone', 'UTC'));

$logger = new Logger(
    $basePath . '/storage/logs',
    (string) $config->get('log.level', 'error'),
    (int) $config->get('log.retention_days', 14),
);

return new Connection((array) $config->get('database.connections.web', []), $logger);
