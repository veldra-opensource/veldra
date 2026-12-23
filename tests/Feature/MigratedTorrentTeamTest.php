<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedTorrentTeamService;

/**
 * Rattachement en masse des fiches reprises à une team : seulement les fiches
 * reprises, seulement celles sans team, seulement vers une team du membre.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(`migration_seed_started_at`) FROM `torrents`');
    } catch (DatabaseException) {
        $test->suite('Fiches reprises et team (ignorée — base absente)');

        return;
    }

    $test->suite('Fiches reprises : rattachement à une team');

    $service = $container->make(MigratedTorrentTeamService::class);
    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $suffixe = bin2hex(random_bytes(4));

    $membre = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);
    };

    $skin = $membre("skin{$suffixe}");
    $autre = $membre("autre{$suffixe}");

    $equipe = static function (string $slug, int $createur, bool $dedans) use ($connection, $skin): int {
        $connection->execute(
            'INSERT INTO `teams` (`name`, `slug`, `created_by`) VALUES (:n, :s, :c)',
            ['n' => "Team {$slug}", 's' => $slug, 'c' => $createur],
        );
        $id = (int) $connection->scalar('SELECT `id` FROM `teams` WHERE `slug` = :s', ['s' => $slug]);

        if ($dedans) {
            $connection->execute(
                'INSERT INTO `team_members` (`team_id`, `user_id`, `role`) VALUES (:t, :u, \'member\')',
                ['t' => $id, 'u' => $skin],
            );
        }

        return $id;
    };

    $sienne = $equipe("sienne{$suffixe}", $skin, true);
    $etrangere = $equipe("etrangere{$suffixe}", $autre, false);

    $poser = static function (string $titre, int $auteur, bool $reprise, ?int $team) use ($connection, $categorie): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `team_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `migration_seed_started_at`)
             VALUES (:c, :u, :team, :t, :h, \'x\', \'<p>x</p>\', 1, 1, \'active\', ' . ($reprise ? 'NOW()' : 'NULL') . ')',
            ['c' => $categorie, 'u' => $auteur, 'team' => $team, 't' => $titre, 'h' => bin2hex(random_bytes(20))],
        );

        return (int) $connection->scalar('SELECT `id` FROM `torrents` WHERE `title` = :t', ['t' => $titre]);
    };
    $equipeDe = static fn (int $id): ?int => ($v = $connection->scalar('SELECT `team_id` FROM `torrents` WHERE `id` = :i', ['i' => $id])) === null ? null : (int) $v;

    $reprise1 = $poser("Reprise.1.{$suffixe}", $skin, true, null);
    $reprise2 = $poser("Reprise.2.{$suffixe}", $skin, true, null);
    $dejaEquipe = $poser("Reprise.Equipe.{$suffixe}", $skin, true, $etrangere);
    $ordinaire = $poser("Ordinaire.{$suffixe}", $skin, false, null);
    $celleDAutrui = $poser("Autrui.{$suffixe}", $autre, true, null);

    try {
        $test->same('seules les fiches reprises sans team sont comptées', 2, $service->countWithoutTeam($skin));
        $test->same('le membre ne voit que ses teams', [$sienne], array_map(static fn (array $t): int => (int) $t['id'], $service->teamsOf($skin)));

        $refus = $service->attach($skin, $etrangere);
        $test->same('une team dont il ne fait pas partie est refusée', [MigratedTorrentTeamService::NOT_MEMBER, 0], [$refus['result'], $refus['count']]);
        $test->same('rien n\'a changé après le refus', [null, null], [$equipeDe($reprise1), $equipeDe($reprise2)]);

        $fait = $service->attach($skin, $sienne);
        $test->same('deux fiches rattachées', [MigratedTorrentTeamService::ATTACHED, 2], [$fait['result'], $fait['count']]);
        $test->same('les deux fiches reprises ont la team', [$sienne, $sienne], [$equipeDe($reprise1), $equipeDe($reprise2)]);
        $test->same('une fiche déjà dans une team n\'est pas déplacée', $etrangere, $equipeDe($dejaEquipe));
        $test->same('un upload ordinaire n\'est pas touché', null, $equipeDe($ordinaire));
        $test->same('les fiches d\'un autre membre ne sont pas touchées', null, $equipeDe($celleDAutrui));

        $encore = $service->attach($skin, $sienne);
        $test->same('rejouer ne change plus rien', [MigratedTorrentTeamService::NOTHING, 0], [$encore['result'], $encore['count']]);
        $test->same('team inconnue : refusée', MigratedTorrentTeamService::NOT_MEMBER, $service->attach($skin, 0)['result']);
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $skin, 'b' => $autre]);
        $connection->execute('DELETE FROM `team_members` WHERE `team_id` IN (:a, :b)', ['a' => $sienne, 'b' => $etrangere]);
        $connection->execute('DELETE FROM `teams` WHERE `id` IN (:a, :b)', ['a' => $sienne, 'b' => $etrangere]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $autre]);
    }
};
