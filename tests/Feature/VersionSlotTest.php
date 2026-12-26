<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\VersionSlotTakenException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\ExistingVersionsService;
use AtlasTorrent\Services\Torrent\TorrentPublishService;

/**
 * Place d'une version : œuvre + résolution + source + langue (+ découpage
 * pour une série). Une place prise est trouvée ; codec, dynamique et fiches
 * incomplètes ne comptent pas.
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
        $test->suite('Place d\'une version (ignoré — base injoignable)');

        return;
    }

    $test->suite('Place d\'une version');

    $versions = $container->make(ExistingVersionsService::class);
    $films = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'films'");

    $valeur = static fn (string $groupe, string $slug): ?int => ($id = $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE g.`category_id` = :c AND g.`slug` = :g AND v.`slug` = :s',
        ['c' => $films, 'g' => $groupe, 's' => $slug],
    )) === null || $id === false ? null : (int) $id;

    $res1080 = $valeur('resolution', '1080p');
    $webdl = $valeur('source', 'web-dl');
    $webrip = $valeur('source', 'webrip');
    $multi = $valeur('langue-audio', 'multi');
    $vo = $valeur('langue-audio', 'vo');
    $x265 = $valeur('codec-video', 'x265-hevc');

    if (in_array(null, [$films ?: null, $res1080, $webdl, $webrip, $multi, $vo, $x265], true)) {
        $test->suite('Place d\'une version (ignoré — attributs absents du jeu de données)');

        return;
    }

    $nom = 'slot_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $nom,
            'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT),
            's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $auteur = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    $tmdb = random_int(900000000, 999999999);

    $poser = static function (string $titre, array $valeurs, string $statut = 'active') use ($connection, $films, $auteur, $tmdb): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `tmdb_id`, `tmdb_type`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, :statut, :tmdb, \'movie\')',
            ['cat' => $films, 'user' => $auteur, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)), 'statut' => $statut, 'tmdb' => $tmdb],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);

        foreach ($valeurs as $valeurId) {
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeurId]);
        }

        return $id;
    };

    try {
        $existant = $poser('Slot.Test.2025.MULTi.1080p.WEB-DL.H265-X', [$res1080, $webdl, $multi]);
        $sansAttributs = $poser('Slot.Test.2025.Migre', []);

        $test->same('même résolution, source et langue : place prise', $existant, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl, $multi])['id'] ?? null);
        $test->same('le codec ne change pas la place', $existant, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl, $multi, $x265])['id'] ?? null);
        $test->same('autre source : place libre', null, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webrip, $multi]));
        $test->same('autre langue : place libre', null, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl, $vo]));
        $test->same('dépôt sans langue : rien n\'est refusé', null, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl]));
        $test->same('autre œuvre : place libre', null, $versions->occupant($tmdb + 1, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl, $multi]));
        $test->assert('une fiche sans attributs n\'occupe aucune place', ($versions->occupant($tmdb, 'movie', 'x', [$res1080, $webrip, $multi])['id'] ?? null) !== $sansAttributs);

        // Le branchement dans la publication : la place prise lève l'exception,
        // sans fiche TMDB ou sans place complète rien n'est refusé.
        $garde = new ReflectionMethod(TorrentPublishService::class, 'assertSlotFree');
        $publication = $container->make(TorrentPublishService::class);
        $refus = static function (array $data, array $valeurs) use ($garde, $publication): ?VersionSlotTakenException {
            try {
                $garde->invoke($publication, $data, 'Slot.Test.2025.1080p', $valeurs);
            } catch (VersionSlotTakenException $e) {
                return $e;
            }

            return null;
        };
        $prise = $refus(['tmdb_id' => $tmdb, 'tmdb_type' => 'movie'], [$res1080, $webdl, $multi]);
        $test->same('la publication refuse une place prise', $existant, $prise?->torrentId());
        $test->assert('le refus nomme la version en place', $prise !== null && str_contains($prise->getMessage(), 'Slot.Test.2025.MULTi'));
        $test->same('place libre : la publication passe', null, $refus(['tmdb_id' => $tmdb, 'tmdb_type' => 'movie'], [$res1080, $webrip, $multi]));
        $test->same('sans fiche TMDB : la publication passe', null, $refus(['tmdb_id' => null], [$res1080, $webdl, $multi]));

        $connection->execute("UPDATE `torrents` SET `status` = 'removed' WHERE `id` = :id", ['id' => $existant]);
        $test->same('version retirée : la place se libère', null, $versions->occupant($tmdb, 'movie', 'Slot.Test.2025.1080p', [$res1080, $webdl, $multi]));
    } finally {
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $auteur]);
    }
};
