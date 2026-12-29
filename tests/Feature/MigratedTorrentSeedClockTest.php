<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TorrentFileReader;

/**
 * Socle de la reprise des torrents de l'ancien site : le délai de seed avant
 * refus automatique part de la reprise, une reprise différée n'est jamais
 * refusée, et seul l'import interne lit les fichiers d'archive plus gros.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    // --- Lecture d'un .torrent : la limite d'archive ne vaut que pour l'import ---
    $test->suite('Lecture .torrent : limite de l\'import interne');

    $reader = new TorrentFileReader();
    $trop = str_repeat('x', TorrentFileReader::MAX_LEGACY_BYTES + 1);
    $moyen = str_repeat('x', 2_097_152 + 10);

    $refus = static function (callable $appel): ?string {
        try {
            $appel();
        } catch (UploadException $erreur) {
            return $erreur->getMessage();
        }

        return null;
    };

    $test->same(
        'envoi ordinaire : un fichier de plus de 2 Mo est refusé pour sa taille',
        'Le fichier .torrent est trop volumineux.',
        $refus(static fn () => $reader->read($moyen)),
    );
    $test->same(
        'import interne : le même fichier passe la taille (refusé ensuite, car invalide)',
        true,
        str_starts_with((string) $refus(static fn () => $reader->read($moyen, legacyImport: true)), 'Ce fichier n’est pas un .torrent valide'),
    );
    $test->same(
        'import interne : au-delà de 3 Mo, refusé pour sa taille',
        'Le fichier .torrent est trop volumineux.',
        $refus(static fn () => $reader->read($trop, legacyImport: true)),
    );

    // --- Refus automatique : horloge de seed -------------------------------
    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Horloge de seed des torrents migrés (ignoré — base injoignable)');

        return;
    }

    $test->suite('Horloge de seed des torrents migrés');

    $publications = new TorrentPublishRepository($connection);
    $name = 'mg_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $name,
            'c' => UserRepository::canonicalize($name),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $userId = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $name]);
    $categorieId = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` LIMIT 1');

    // [âge de created_at en h, reprise il y a N h (null = non migré), différé]
    $cas = [
        'ordinaire-vieux' => [100, null, 0],
        'migre-repris-hier' => [5000, 10, 0],
        'migre-repris-il-y-a-longtemps' => [5000, 100, 0],
        'differe-vieux' => [5000, null, 1],
        'differe-repris-il-y-a-longtemps' => [5000, 100, 1],
        'differe-repris-hier' => [5000, 10, 1],
    ];
    $ids = [];

    foreach ($cas as $etiquette => [$age, $repris, $differe]) {
        $hash = bin2hex(random_bytes(20));
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`, `created_at`,
                 `migration_seed_started_at`, `deferred_migration`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'pending\',
                     NOW() - INTERVAL :age HOUR,
                     IF(:repris IS NULL, NULL, NOW() - INTERVAL :repris2 HOUR), :differe)',
            [
                'cat' => $categorieId,
                'user' => $userId,
                'titre' => $name . ' ' . $etiquette,
                'hash' => $hash,
                'age' => $age,
                'repris' => $repris,
                'repris2' => $repris ?? 0,
                'differe' => $differe,
            ],
        );
        $ids[$etiquette] = (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `info_hash` = :h', ['h' => $hash]);
    }

    try {
        $concernes = array_column($publications->pendingOlderThan(48, 1000), 'id');
        $pour = static fn (string $etiquette): bool => in_array($ids[$etiquette], $concernes, true);

        $test->same('publication ordinaire vieille de 100 h : concernée', true, $pour('ordinaire-vieux'));
        $test->same('migré repris il y a 10 h : épargné malgré sa date d\'origine', false, $pour('migre-repris-hier'));
        $test->same('migré repris il y a 100 h : concerné', true, $pour('migre-repris-il-y-a-longtemps'));
        $test->same('reprise différée sans date de reprise : concernée comme une publication ordinaire', true, $pour('differe-vieux'));
        $test->same('reprise différée publiée il y a 100 h : concernée', true, $pour('differe-repris-il-y-a-longtemps'));
        $test->same('reprise différée publiée il y a 10 h : épargnée malgré sa date d\'origine', false, $pour('differe-repris-hier'));

        // La création enregistre le drapeau de reprise différée.
        $data = [
            'category_id' => $categorieId, 'uploader_id' => $userId, 'team_id' => null, 'show_uploader' => true,
            'title' => $name . ' cree', 'info_hash' => bin2hex(random_bytes(20)),
            'description' => 'x', 'description_rendered' => '<p>x</p>',
            'size_bytes' => 1, 'file_count' => 1, 'is_freeleech' => false, 'is_exclusive' => false,
            'is_public' => false, 'announce_urls' => [], 'status' => 'pending',
            'files' => [['path' => 'a', 'size' => 1]],
        ];
        $idOrdinaire = $publications->create($data);
        $idDiffere = $publications->create(['deferred_migration' => true, 'title' => $name . ' cree2', 'info_hash' => bin2hex(random_bytes(20))] + $data);
        $drapeau = static fn (int $id): int => (int) $connection->scalar('SELECT `deferred_migration` FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        $test->same('création ordinaire : pas de reprise différée', 0, $drapeau($idOrdinaire));
        $test->same('création différée : drapeau enregistré', 1, $drapeau($idDiffere));
        $ids['cree'] = $idOrdinaire;
        $ids['cree2'] = $idDiffere;
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `torrent_files` WHERE `torrent_id` = :id', ['id' => $id]);
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }
        $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $userId]);
    }
};
