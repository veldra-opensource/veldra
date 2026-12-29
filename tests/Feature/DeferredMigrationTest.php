<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Bencode\BencodeEncoder;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository;
use AtlasTorrent\Repositories\Migration\MigrationRegistryRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\DeferredMigrationService;
use AtlasTorrent\Services\Migration\LegacyTorrentImporter;
use AtlasTorrent\Services\Migration\MigrationHelperService;
use AtlasTorrent\Services\Migration\MigrationSheetPreview;

/**
 * Reprise des fiches « à compléter » : chaque membre ne voit et ne reprend que
 * les siennes, et une reprise interrompue puis relancée ne crée aucun doublon.
 *
 * Le registre et l'ancienne base sont deux bases temporaires, créées puis
 * supprimées par le test.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $config = $container->make(Config::class);
    $admin = new Connection((array) $config->get('database.connections.migration', []), $container->make(AtlasTorrent\Core\Log\Logger::class));
    $web = $container->make(Connection::class);

    $suffixe = bin2hex(random_bytes(3));
    $registryDb = 'vt_registre_' . $suffixe;
    $legacyDb = 'vt_ancien_' . $suffixe;

    try {
        $admin->execute("CREATE DATABASE `{$registryDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $admin->execute("CREATE DATABASE `{$legacyDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (DatabaseException) {
        $test->suite('Reprise des fiches à compléter (ignoré — bases temporaires impossibles)');

        return;
    }

    $dossier = sys_get_temp_dir() . '/vt_torrents_' . $suffixe;
    mkdir($dossier);
    $users = [];
    $torrentIds = [];

    try {
        $registry = new Connection(['database' => $registryDb] + (array) $config->get('database.connections.migration', []), $container->make(AtlasTorrent\Core\Log\Logger::class));
        $legacy = new Connection(['database' => $legacyDb] + (array) $config->get('database.connections.migration', []), $container->make(AtlasTorrent\Core\Log\Logger::class));

        $registry->execute('CREATE TABLE `account_migrations` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `legacy_user_id` INT UNSIGNED NOT NULL, `user_id` INT UNSIGNED NOT NULL,
            `existing_account` TINYINT(1) NOT NULL DEFAULT 0, `torrents_migrated` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_legacy` (`legacy_user_id`)) ENGINE=InnoDB');
        $registry->execute('CREATE TABLE `migration_pending_torrents` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `legacy_user_id` INT UNSIGNED NOT NULL, `user_id` INT UNSIGNED NOT NULL,
            `legacy_torrent_id` INT UNSIGNED NOT NULL, `kind` VARCHAR(10) NOT NULL, `reason` VARCHAR(500) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_pending` (`legacy_user_id`, `legacy_torrent_id`)) ENGINE=InnoDB');
        $legacy->execute('CREATE TABLE `torrents` (
            `id` INT UNSIGNED NOT NULL, `name` VARCHAR(255), `info_hash` VARCHAR(40), `category` INT, `sub_category` INT,
            `file_size` BIGINT, `uploaded_at` DATETIME, `seeders` INT DEFAULT 0, `leechers` INT DEFAULT 0, `completed` INT DEFAULT 0,
            `file` VARCHAR(255), `nfo` TEXT, `description` TEXT, `image_path` VARCHAR(255), `audio_language` VARCHAR(50),
            `video_quality` VARCHAR(50), `episode` VARCHAR(50), PRIMARY KEY (`id`)) ENGINE=InnoDB');
        $legacy->execute('CREATE TABLE `migration_torrents_disponibles` (`torrent_id` INT UNSIGNED NOT NULL, PRIMARY KEY (`torrent_id`)) ENGINE=InnoDB');

        $config->set('database.connections.legacy', ['database' => $legacyDb] + (array) $config->get('database.connections.migration', []));
        $config->set('database.connections.migration_registry', ['database' => $registryDb] + (array) $config->get('database.connections.migration', []));
        $config->set('migration.torrents_path', $dossier);
        $config->set('migration.images_path', '');

        $tracker = new class implements \AtlasTorrent\Core\Http\HttpClientInterface {
            public bool $dropAcknowledgement = false;
            public array $attempts = [];
            public array $registrations = [];

            public function get(string $url, array $headers = []): array
            {
                return ['ok' => true, 'status' => 200, 'body' => '{}'];
            }

            public function getMany(array $urls, array $headers = []): array
            {
                return array_map(fn (string $url): array => $this->get($url, $headers), $urls);
            }

            public function post(string $url, array $payload, array $headers = []): array
            {
                if (parse_url($url, PHP_URL_PATH) === '/api/internal/torrents') {
                    $id = (int) $payload['torrent_id'];
                    $this->attempts[] = $id;
                    $this->registrations[$id] = $payload['info_hash'];

                    if ($this->dropAcknowledgement) {
                        return ['ok' => false, 'status' => 503, 'body' => ''];
                    }
                }

                return ['ok' => true, 'status' => 200, 'body' => '{}'];
            }

            public function delete(string $url, array $headers = []): array
            {
                return ['ok' => true, 'status' => 200, 'body' => '{}'];
            }
        };
        $config->set('tracker.api.url', 'https://tracker.test');
        $config->set('tracker.api.key', 'une-cle-locale-de-test');
        $container->instance(\AtlasTorrent\Core\Http\HttpClientInterface::class, $tracker);
        $roleId = (int) $web->scalar('SELECT `id` FROM `roles` WHERE `name` = \'member\' LIMIT 1');
        $creer = static function (string $nom) use ($web, $roleId, &$users): int {
            $web->execute(
                'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
                 VALUES (:u, :c, :p, :s, :k, :r)',
                ['u' => $nom, 'c' => UserRepository::canonicalize($nom), 'p' => 'x', 's' => 'x', 'k' => bin2hex(random_bytes(32)), 'r' => $roleId],
            );

            return $users[] = (int) $web->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
        };
        $alice = $creer('DefAlice_' . $suffixe);
        $bob = $creer('DefBob_' . $suffixe);

        $batches = new \AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository($web);
        $test->same('aucun accès à la migration sans délégation', false, $batches->canHelp($alice, $bob));
        $batches->grantHelp($alice, $bob);
        $test->same('la délégation autorise le compte ciblé', true, $batches->canHelp($alice, $bob));
        $test->same('la délégation ne donne aucun droit réciproque', false, $batches->canHelp($bob, $alice));
        $batches->revokeHelp($alice, $bob);
        $test->same('la révocation retire immédiatement le droit', false, $batches->canHelp($alice, $bob));
        // Une catégorie ouverte à tous, et de quoi satisfaire ses attributs obligatoires.
        $categorie = (int) $web->scalar(
            'SELECT c.`id` FROM `torrent_categories` c WHERE c.`is_active` = 1
             AND (c.`upload_permission` IS NULL OR c.`upload_permission` = \'\') ORDER BY c.`id` LIMIT 1',
        );
        $groupes = $container->make(AtlasTorrent\Repositories\TorrentAttributeRepository::class)->groupsByCategory()[$categorie] ?? [];
        $attributs = [];
        foreach ($groupes as $groupe) {
            if ($groupe['required']) {
                $attributs[(int) $groupe['id']] = [(int) $groupe['values'][0]['id']];
            }
        }

        // Quatre fiches de l'ancien site : deux pour Alice, une pour Bob, une sans rattachement.
        $fiches = [];
        foreach ([101 => [$alice, 1], 102 => [$alice, 1], 201 => [$bob, 2], 301 => [$alice, 3]] as $id => [$membre, $ancien]) {
            $info = ['length' => 1048576, 'name' => "fiche-{$id}-{$suffixe}.bin", 'piece length' => 16384, 'pieces' => str_repeat(chr($id % 250), 20)];
            $fichier = "fiche{$id}.torrent";
            file_put_contents($dossier . '/' . $fichier, BencodeEncoder::encode(['announce' => 'http://exemple.invalid/a', 'info' => $info]));
            $hash = sha1(BencodeEncoder::encode($info));
            $legacy->execute(
                'INSERT INTO `torrents` (`id`, `name`, `info_hash`, `category`, `sub_category`, `file_size`, `uploaded_at`, `seeders`, `file`, `description`)
                 VALUES (:id, :n, :h, 1, 1, 1048576, \'2019-05-04 10:00:00\', 3, :f, :d)',
                ['id' => $id, 'n' => "Fiche test {$id} {$suffixe}", 'h' => $hash, 'f' => $fichier, 'd' => 'Une description assez longue pour passer.'],
            );
            $legacy->execute('INSERT INTO `migration_torrents_disponibles` (`torrent_id`) VALUES (:id)', ['id' => $id]);
            $fiches[$id] = $hash;
        }
        $registry->execute('INSERT INTO `account_migrations` (`legacy_user_id`, `user_id`) VALUES (1, :a), (2, :b)', ['a' => $alice, 'b' => $bob]);
        $lignes = [[1, $alice, 101], [1, $alice, 102], [2, $bob, 201], [3, $alice, 301]];
        foreach ($lignes as [$ancien, $membre, $torrent]) {
            $registry->execute(
                'INSERT INTO `migration_pending_torrents` (`legacy_user_id`, `user_id`, `legacy_torrent_id`, `kind`, `reason`)
                 VALUES (:l, :u, :t, \'uploads\', \'Choisissez une catégorie.\')',
                ['l' => $ancien, 'u' => $membre, 't' => $torrent],
            );
        }
        $pendant = static fn (int $torrent): int => (int) $registry->scalar('SELECT `id` FROM `migration_pending_torrents` WHERE `legacy_torrent_id` = :t', ['t' => $torrent]);

        // --- Chacun ne voit que ses fiches ---
        $test->suite('Reprise des fiches à compléter : isolation');

        $depot = $container->make(MigrationRegistryRepository::class);
        $ids = static fn (array $rows): array => array_map(static fn (array $r): int => (int) $r['legacy_torrent_id'], $rows);

        $test->same('Alice voit ses deux fiches rattachées', [101, 102], $ids($depot->pendingForUser($alice)));
        $test->same('Bob ne voit que la sienne', [201], $ids($depot->pendingForUser($bob)));
        $test->same('une fiche sans rattachement du bon compte reste invisible', false, in_array(301, $ids($depot->pendingForUser($alice)), true));
        $test->same('Bob ne peut pas retrouver la fiche d\'Alice', null, $depot->findPending($bob, $pendant(101)));
        $depot->resolvePending($bob, $pendant(101));
        $test->same('Bob ne peut pas retirer la fiche d\'Alice', 1, (int) $registry->scalar('SELECT COUNT(*) FROM `migration_pending_torrents` WHERE `legacy_torrent_id` = 101'));

        $apercu = $container->make(MigrationSheetPreview::class);
        $test->same('l\'aperçu d\'Alice ne contient que ses fiches', [$pendant(101), $pendant(102)], array_column($apercu->forUser($alice), 'id'));
        $test->same('l\'aperçu de Bob ne contient que la sienne', [$pendant(201)], array_column($apercu->forUser($bob), 'id'));
        $test->same('l\'aperçu peut se limiter aux premières fiches', [$pendant(101)], array_column($apercu->forUser($alice, [], 1), 'id'));
        $test->same('la page suivante reprend là où la précédente s\'arrête', [$pendant(102)], array_column($apercu->forUser($alice, [], 1, 1), 'id'));
        $test->same('au-delà des fiches : page vide', [], $apercu->forUser($alice, [], 50, 2));
        $test->same('à l\'envoi, seules les fiches saisies sont relues', [$pendant(102)], array_column($apercu->forAnswered($alice, [$pendant(102) => ['include' => '1']]), 'id'));
        $test->same('une saisie sur la fiche d\'un autre membre est ignorée', [], $apercu->forAnswered($alice, [$pendant(201) => ['include' => '1']]));
        $test->same('le total ne lit aucun fichier : deux fiches pour Alice', 2, $apercu->countPending($alice));
        $test->same('et une seule pour Bob', 1, $apercu->countPending($bob));

        $suivi = $container->make(MigrationHelperService::class);
        $attente = $suivi->pendingSheets($alice);
        $test->same('le suivi liste les deux fiches d\'Alice', 2, count($attente['items']));
        $test->same('chaque fiche porte son détail et ses remarques', true, array_reduce($attente['items'], static fn (bool $ok, array $f): bool => $ok && is_array($f['details']) && is_array($f['notes']), true));
        $test->same('avec le total du registre', 2, $attente['total']);
        $test->same('chaque fiche a un titre', true, array_reduce($attente['items'], static fn (bool $ok, array $f): bool => $ok && $f['title'] !== '', true));
        $test->same('et un état connu', true, array_reduce($attente['items'], static fn (bool $ok, array $f): bool => $ok && in_array($f['state'], [
            MigrationHelperService::SHEET_READY, MigrationHelperService::SHEET_TODO,
            MigrationHelperService::SHEET_FILE, MigrationHelperService::SHEET_EXISTS,
        ], true), true));
        $test->same('une seule page tant qu\'il y a moins de 50 fiches', [1, 1], [$attente['page'], $attente['pages']]);
        $hors = $suivi->pendingSheets($alice, 9);
        $test->same('une page hors limites est ramenée à la dernière', [1, 2], [$hors['page'], count($hors['items'])]);
        $aCompleter = $suivi->pendingSheets($alice, 1, true);
        $test->same('le filtre ne garde que les fiches non prêtes', true, array_reduce($aCompleter['items'], static fn (bool $ok, array $f): bool => $ok && $f['state'] !== MigrationHelperService::SHEET_READY, true));
        $test->same('et compte ces fiches sans toucher au total du registre', [count($aCompleter['items']), 2], [$aCompleter['matching'], $aCompleter['total']]);
        $test->same('le suivi de Bob ne contient que sa fiche', [1, 1], [count($suivi->pendingSheets($bob)['items']), $suivi->pendingSheets($bob)['total']]);

        // --- Reprise interrompue puis relancée ---
        $test->suite('Reprise des fiches à compléter : interruption et reprise');

        $saisies = [];
        foreach ([101, 102] as $torrent) {
            $saisies[$pendant($torrent)] = ['include' => '1', 'category_id' => $categorie, 'attributes' => $attributs,
                'title' => "Fiche test {$torrent} {$suffixe}", 'description' => 'Une description assez longue pour passer.'];
        }
        $items = array_filter($apercu->forUser($alice, $saisies), static fn (array $i): bool => $i['include']);
        $test->same('les deux fiches cochées sont complètes', [[], []], array_values(array_map(static fn (array $i): array => $i['missing'], $items)));

        $service = static fn (?Connection $batchConnection = null): DeferredMigrationService => new DeferredMigrationService(
            $depot,
            $container->make(LegacyTorrentImporter::class),
            $container->make(LegacyTorrentRepository::class),
            $container->make(TorrentFavoriteRepository::class),
            new \AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository($batchConnection ?? $web),
            1,
        );
        $service()->queue($alice, $items, 0);

        $test->same('Bob n\'a pas accès au lot d\'Alice', null, $service()->step($bob));

        $premier = $service()->step($alice);
        $test->same('un premier lot publie une fiche', [1, 2, false], [$premier['processed'], $premier['total'], $premier['done']]);
        $test->same('la fiche publiée est partie du registre', 1, (int) $registry->scalar('SELECT COUNT(*) FROM `migration_pending_torrents` WHERE `legacy_torrent_id` IN (101, 102)'));

        // Reconnexion après la première fiche : nouveau service et nouvelle connexion MariaDB.
        $reconnected = new Connection(
            (array) $config->get('database.connections.web', []),
            $container->make(AtlasTorrent\Core\Log\Logger::class),
        );
        $tracker->dropAcknowledgement = true;
        $suite = $service($reconnected)->step($alice);
        $test->same('la reprise termine le lot', [2, true], [$suite['processed'], $suite['done']]);

        $combien = static fn (string $hash): int => (int) $web->scalar('SELECT COUNT(*) FROM `torrents` WHERE `info_hash` = :h', ['h' => $hash]);
        $torrentIds = array_map(static fn (string $h): int => (int) $web->scalar('SELECT `id` FROM `torrents` WHERE `info_hash` = :h', ['h' => $h]), [$fiches[101], $fiches[102]]);
        $test->same('chaque fiche existe une seule fois', [1, 1], [$combien($fiches[101]), $combien($fiches[102])]);
        $test->same('Alice est l\'uploadeuse des deux', [$alice, $alice], array_map(static fn (int $id): int => (int) $web->scalar('SELECT `uploader_id` FROM `torrents` WHERE `id` = :id', ['id' => $id]), $torrentIds));
        $test->same('elles sont marquées reprises, avec une horloge de seed', [1, 1], [
            (int) $web->scalar('SELECT COUNT(*) FROM `torrents` WHERE `id` = :a AND `deferred_migration` = 1 AND `migration_seed_started_at` IS NOT NULL', ['a' => $torrentIds[0]]),
            (int) $web->scalar('SELECT COUNT(*) FROM `torrents` WHERE `id` = :a AND `deferred_migration` = 1 AND `migration_seed_started_at` IS NOT NULL', ['a' => $torrentIds[1]]),
        ]);
        $test->same('le bilan compte deux fiches', 2, (int) $registry->scalar('SELECT `torrents_migrated` FROM `account_migrations` WHERE `legacy_user_id` = 1'));

        $trackerState = $container->make(\AtlasTorrent\Repositories\TrackerSyncStateRepository::class);
        $test->same('le tracker a reçu les deux fiches avant la coupure de la réponse', $torrentIds, $tracker->attempts);
        $test->same('seule la fiche sans accusé de réception attend le tracker', [false, true], [
            $trackerState->unsyncedSince($torrentIds[0]) !== null,
            $trackerState->unsyncedSince($torrentIds[1]) !== null,
        ]);
        $tracker->dropAcknowledgement = false;
        $container->make(\AtlasTorrent\Services\TrackerSyncService::class)->retryUnsyncedTorrents();
        $migrationAttempts = array_values(array_intersect($tracker->attempts, $torrentIds));
        $test->same('la reprise tracker renvoie uniquement la deuxième fiche', [...$torrentIds, $torrentIds[1]], $migrationAttempts);
        $test->same('une seule inscription par fiche côté tracker simulé', [$fiches[101], $fiches[102]], [
            $tracker->registrations[$torrentIds[0]],
            $tracker->registrations[$torrentIds[1]],
        ]);
        $test->same('le tracker a confirmé la seconde fiche', null, $trackerState->unsyncedSince($torrentIds[1]));
        // Plantage entre la publication et le retrait du registre : la ligne revient, la fiche existe déjà.
        $registry->execute(
            'INSERT INTO `migration_pending_torrents` (`legacy_user_id`, `user_id`, `legacy_torrent_id`, `kind`, `reason`) VALUES (1, :u, 101, \'uploads\', \'x\')',
            ['u' => $alice],
        );
        $rejeu = $service()->complete($alice, $pendant(101), $saisies[array_key_first($saisies)] + ['team_id' => null]);
        $test->same('rejouer une fiche déjà publiée la rattache sans doublon', [LegacyTorrentImporter::LINKED, 1], [$rejeu['status'], $combien($fiches[101])]);
        $test->same('et la retire du registre', 0, (int) $registry->scalar('SELECT COUNT(*) FROM `migration_pending_torrents` WHERE `legacy_torrent_id` = 101'));
        $test->same('sans la compter une deuxième fois', 2, (int) $registry->scalar('SELECT `torrents_migrated` FROM `account_migrations` WHERE `legacy_user_id` = 1'));

        $vide = $service()->complete($bob, $pendant(201), []);
        $test->same('une fiche sans réponses reste à compléter, sans rien publier', [LegacyTorrentImporter::INCOMPLETE, 0], [$vide['status'], $combien($fiches[201])]);
        $autre = $service()->complete($bob, $pendant(301), []);
        $test->same('une fiche d\'un autre compte n\'est jamais reprise', LegacyTorrentImporter::SKIPPED, $autre['status']);
        $test->same('aucune fiche de l\'autre compte n\'est créée', 0, $combien($fiches[301]));

        // --- Sans seeder sur l'ancien site : la fiche n'est pas reprise ---
        $test->suite('Reprise des fiches à compléter : torrent sans seeder');

        $legacy->execute('UPDATE `torrents` SET `seeders` = 0 WHERE `id` = 201');
        $sansSeed = $service()->complete($bob, $pendant(201), []);
        $test->same('une fiche sans seeder n\'est pas reprise, avec sa raison', [LegacyTorrentImporter::SKIPPED, LegacyTorrentImporter::NO_SEED, 0], [$sansSeed['status'], $sansSeed['detail'], $combien($fiches[201])]);
        $test->same('l\'aperçu la signale et ne permet pas de la cocher', [LegacyTorrentImporter::NO_SEED, false], [$apercu->forUser($bob)[0]['proposal']['file_issue'], $apercu->forUser($bob)[0]['include']]);
        $legacy->execute('UPDATE `torrents` SET `seeders` = 3 WHERE `id` = 201');

        // --- Réessayer les fiches en erreur ---
        $test->suite('Reprise des fiches à compléter : réessai des fiches en erreur');

        $service()->queue($bob, [['id' => $pendant(201), 'proposal' => ['title' => 'Fiche en erreur']]], 0);
        $erreur = $service()->step($bob);
        $test->same('une fiche incomplète est comptée en erreur', [true, 1, 1], [$erreur['done'], $erreur['processed'], $erreur['failed']]);
        $test->same('Alice ne peut pas relancer les fiches de Bob', false, $service()->retryFailed($alice));
        $test->same('Bob relance sa fiche en erreur', true, $service()->retryFailed($bob));
        $relance = $service()->batch($bob);
        $test->same('le lot contient uniquement la fiche en erreur, sans erreur en réserve', [1, 1, []], [$relance['total'], count($relance['queue']), $relance['failed']]);
        $test->same('rien à relancer tant que le lot tourne', false, $service()->retryFailed($bob));
        $encore = $service()->step($bob);
        $test->same('la fiche toujours incomplète repasse en erreur, sans rien publier', [1, 0], [$encore['failed'], $combien($fiches[201])]);
        $service()->retryFailed($bob);
        (new \AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository($web))->save($bob, ['user_id' => $bob, 'total' => 0, 'queue' => [], 'failed' => []]);
        $test->same('sans erreur, le réessai ne fait rien', false, $service()->retryFailed($bob));

        // --- Affichage d'une fiche ---
        $test->suite('Reprise des fiches à compléter : affichage');

        $fiche = $apercu->forUser($bob)[0];
        $fiche['description_html'] = '<p>Description</p>';
        $html = $container->make(AtlasTorrent\Core\View\View::class)->render('migration._sheet', [
            'item' => $fiche,
            'username' => 'DefBob',
            'categoryNames' => [$categorie => 'Catégorie test'],
            'groups' => [],
        ]);
        $test->assert('la fiche affiche son titre', str_contains($html, 'Fiche test 201 ' . $suffixe));
        $test->assert('elle dit ce qui manque', str_contains($html, 'Catégorie'));
        $test->assert('elle ne porte ni style ni script en ligne', !str_contains($html, '<style') && !str_contains($html, '<script') && !str_contains($html, 'style="'));
        $test->assert('elle ne cherche aucune image de l\'ancien site', !str_contains($html, '/migration/image/'));
    } finally {
        foreach ($torrentIds as $id) {
            $web->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }
        foreach ($users as $id) {
            $web->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
        $admin->execute("DROP DATABASE IF EXISTS `{$registryDb}`");
        $admin->execute("DROP DATABASE IF EXISTS `{$legacyDb}`");
        array_map('unlink', glob($dossier . '/*') ?: []);
        @rmdir($dossier);
    }
};
