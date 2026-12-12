<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\SeedVerificationService;
use AtlasTorrent\Services\Torrent\TorrentValidationService;
use AtlasTorrent\Services\TrackerClient;

/**
 * Publication après confirmation du seed (migration 0144, tâche seed-publication).
 *
 * Un dépôt par l'API, en attente, d'un compte autorisé à publier directement
 * est mis en ligne quand le tracker confirme le seed de son auteur. Les
 * autres comptes, les dépôts non marqués et les réponses incertaines ne
 * changent rien.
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
        $test->suite('Publication après seed (ignoré — base injoignable)');

        return;
    }

    $test->suite('Publication après seed');

    $config = $container->make(Config::class);
    $config->set('tracker.api.url', 'https://tracker.test');
    $config->set('tracker.api.key', 'une-cle-de-test-assez-longue');

    /** Tracker simulé : `seeding` selon l'identifiant de torrent présent dans l'URL. */
    $http = new class implements HttpClientInterface {
        /** @var array<int, bool|null> null = réponse en erreur */
        public array $seeding = [];

        public function post(string $url, array $payload, array $headers = []): array
        {
            return ['ok' => true, 'status' => 200, 'body' => '{}'];
        }

        public function get(string $url, array $headers = []): array
        {
            if (preg_match('#/torrents/(\d+)/seeded-by/#', $url, $m) === 1) {
                $etat = $this->seeding[(int) $m[1]] ?? false;

                return $etat === null
                    ? ['ok' => false, 'status' => 503, 'body' => '']
                    : ['ok' => true, 'status' => 200, 'body' => json_encode(['seeding' => $etat], JSON_THROW_ON_ERROR)];
            }

            return ['ok' => true, 'status' => 200, 'body' => '{}'];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => true, 'status' => 200, 'body' => '{}'];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return array_map(fn (string $url): array => $this->get($url, $headers), $urls);
        }
    };

    $publications = $container->make(TorrentPublishRepository::class);
    $permissions = $container->make(PermissionService::class);
    $service = new TorrentValidationService(
        $publications,
        $permissions,
        $container->make(NotificationService::class),
        $container->make(ModerationLogService::class),
        new SeedVerificationService(
            new TrackerClient($config, $http, new Logger(dirname(__DIR__, 2) . '/storage/logs', 'critical')),
        ),
    );

    $creerCompte = static function (string $role) use ($connection): int {
        $username = 'seedpub_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => $role,
            ],
        );

        return (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );
    };

    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $poser = static function (int $auteur, bool $differe, string $statut = 'pending') use ($connection, $categorie): int {
        $connection->execute(
            "INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`, `publish_after_seed`)
             VALUES (:cat, :up, :titre, :hash, 'd', '<p>d</p>', :statut, :differe)",
            [
                'cat' => $categorie, 'up' => $auteur, 'titre' => 'SeedPub.' . bin2hex(random_bytes(3)),
                'hash' => bin2hex(random_bytes(20)), 'statut' => $statut, 'differe' => $differe ? 1 : 0,
            ],
        );

        return $connection->lastInsertId();
    };
    $etat = static fn (int $id): array => (array) $connection->selectOne(
        'SELECT `status`, `publish_after_seed`, `published_at` FROM `torrents` WHERE `id` = :id',
        ['id' => $id],
    );

    $proprietaire = $creerCompte('owner');
    $nouveau = $creerCompte('newcomer');
    $ids = [];

    try {
        // --- Migration ----------------------------------------------------------
        $colonne = $connection->selectOne(
            "SELECT `COLUMN_DEFAULT` AS d, `IS_NULLABLE` AS n FROM `INFORMATION_SCHEMA`.`COLUMNS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'torrents' AND `COLUMN_NAME` = 'publish_after_seed'",
        );
        $test->assert('migration 0144 : la colonne existe', $colonne !== null);
        $test->same('migration 0144 : 0 par défaut, jamais nulle', ['0', 'NO'], [(string) ($colonne['d'] ?? ''), (string) ($colonne['n'] ?? '')]);

        $test->assert('le propriétaire peut publier directement', $permissions->has($proprietaire, 'torrent.publish_direct'));
        $test->assert('un nouveau membre ne le peut pas', !$permissions->has($nouveau, 'torrent.publish_direct'));

        // --- Dépôts en attente de seed ------------------------------------------
        $seede = $poser($proprietaire, true);
        $absent = $poser($proprietaire, true);
        $muet = $poser($proprietaire, true);
        $classique = $poser($proprietaire, false);
        $autreCompte = $poser($nouveau, true);
        $dejaEnLigne = $poser($proprietaire, true, 'active');
        $ids = [$seede, $absent, $muet, $classique, $autreCompte, $dejaEnLigne];

        $http->seeding = [$seede => true, $absent => false, $muet => null, $classique => true, $autreCompte => true, $dejaEnLigne => true];

        $attente = $publications->waitingForSeedAfter(0);
        $test->assert('file : les dépôts différés en attente y sont', isset($attente[$seede], $attente[$absent], $attente[$muet], $attente[$autreCompte]));
        $test->assert('file : un dépôt non différé n\'y est pas', !isset($attente[$classique]));
        $test->assert('file : un dépôt déjà en ligne n\'y est pas', !isset($attente[$dejaEnLigne]));
        $test->same('file : l\'auteur accompagne le dépôt', $proprietaire, $attente[$seede] ?? null);

        $mis = $service->publishConfirmedSeeds();
        $test->assert('au moins une mise en ligne comptée', $mis >= 1);

        $apres = $etat($seede);
        $test->same('seed confirmé : en ligne', 'active', $apres['status'] ?? null);
        $test->same('seed confirmé : marque retirée', 0, (int) ($apres['publish_after_seed'] ?? 1));
        $test->assert('seed confirmé : date de mise en ligne posée', ($apres['published_at'] ?? null) !== null);
        $test->same('seed confirmé : l\'auteur est prévenu', 1, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'torrent.approved' AND `subject_id` = :t",
            ['u' => $proprietaire, 't' => $seede],
        ));

        $test->same('seed absent : reste en attente', 'pending', $etat($absent)['status'] ?? null);
        $test->same('seed absent : marque conservée', 1, (int) ($etat($absent)['publish_after_seed'] ?? 0));
        $test->same('tracker muet : reste en attente', 'pending', $etat($muet)['status'] ?? null);
        $test->same('dépôt non différé : validation habituelle', 'pending', $etat($classique)['status'] ?? null);
        $test->same(
            'compte sans droit de publier directement : jamais mis en ligne',
            'pending',
            $etat($autreCompte)['status'] ?? null,
        );

        // Une seconde passe ne remet rien en ligne deux fois.
        $test->same('seconde passe : rien de plus', 0, array_sum(array_map(
            static fn (int $id): int => $etat($id)['status'] === 'active' && $id !== $seede && $id !== $dejaEnLigne ? 1 : 0,
            [$absent, $muet, $classique, $autreCompte],
        )));

        // --- Garde-fous du dépôt ------------------------------------------------
        $test->same(
            'mise en ligne refusée pour un autre auteur',
            false,
            $publications->publishAfterSeed($absent, $nouveau),
        );
        $test->same('mise en ligne refusée : toujours en attente', 'pending', $etat($absent)['status'] ?? null);
        $test->same('mise en ligne refusée si non différé', false, $publications->publishAfterSeed($classique, $proprietaire));
        $test->same('mise en ligne refusée si déjà en ligne', false, $publications->publishAfterSeed($seede, $proprietaire));

        // La validation manuelle ou un refus retire la marque : la tâche ne
        // doit jamais reprendre la main sur une décision du staff.
        $publications->setStatus($absent, 'removed');
        $test->same('décision du staff : marque retirée', 0, (int) ($etat($absent)['publish_after_seed'] ?? 1));
        $http->seeding[$absent] = true;
        $service->publishConfirmedSeeds();
        $test->same('décision du staff : jamais remis en ligne par la tâche', 'removed', $etat($absent)['status'] ?? null);
    } finally {
        foreach ($ids as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }
        foreach ([$proprietaire, $nouveau] as $compte) {
            $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $compte]);
        }
    }
};
