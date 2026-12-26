<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\TitleNormalizationService;

/**
 * La tâche de normalisation complète le titre avec la langue et la source de la
 * fiche : seulement quand la fiche est sans ambiguïté, avec trace du titre
 * précédent, et sous un interrupteur qui l'arrête sans toucher au rangement.
 *
 * Le service est construit par le conteneur réel : un défaut de câblage
 * casserait ici, pas en production.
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
        $test->suite('Titres complétés par la tâche (ignoré — base injoignable)');

        return;
    }

    $test->suite('Titres complétés par la tâche');

    $name = 'tcp_' . bin2hex(random_bytes(3));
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
    $series = (int) $connection->scalar("SELECT `id` FROM `torrent_categories` WHERE `slug` = 'series'");

    $valeur = static fn (string $groupe, string $nom): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE g.`category_id` = :c AND g.`slug` = :g AND v.`name` = :n',
        ['c' => $series, 'g' => $groupe, 'n' => $nom],
    );

    $valeurSlug = static fn (string $groupe, string $slug): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE g.`category_id` = :c AND g.`slug` = :g AND v.`slug` = :s',
        ['c' => $series, 'g' => $groupe, 's' => $slug],
    );

    $poser = static function (string $titre, array $valeurs) use ($connection, $series, $userId): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, \'active\')',
            ['cat' => $series, 'user' => $userId, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20))],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);

        foreach ($valeurs as $valeurId) {
            $connection->execute(
                'INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)',
                ['t' => $id, 'v' => $valeurId],
            );
        }

        return $id;
    };

    $titreDe = static fn (int $id): string => (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $id]);
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );
    $passe = static function (int $depuisId) use ($container, $connection): void {
        $connection->execute(
            "INSERT INTO `settings` (`key`, `value`, `type`, `group`, `is_public`, `description`)
             VALUES ('torrent.title_cursor', :v, 'integer', 'torrent', 0, 'test')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['v' => (string) ($depuisId - 1)],
        );
        $container->make(TitleNormalizationService::class)->run(500);
    };
    $reglage = static fn (string $cle, string $valeur) => $connection->execute(
        'UPDATE `settings` SET `value` = :v WHERE `key` = :k',
        ['v' => $valeur, 'k' => $cle],
    );

    $curseurAvant = $connection->scalar("SELECT `value` FROM `settings` WHERE `key` = 'torrent.title_cursor'");

    try {
        $pack = 'Complet.Test.S03.2024.2160p.H265';
        $complet = $poser($pack, [$valeur('langue-audio', 'VFF (France)'), $valeur('source', 'WEB-DL')]);
        $ambigu = $poser('Ambigu.Test.S01.2024.2160p.H265', [$valeur('langue-audio', 'VFF (France)'), $valeur('source', 'WEB-DL'), $valeur('source', 'BluRay')]);
        $sansFiche = $poser('Sans.Fiche.S01.2024.2160p.H265', []);
        $dejaPris = $poser('Pris.Test.S02.2024.2160p.H265', [$valeur('langue-audio', 'VO'), $valeur('source', 'HDTV')]);
        $poser('Pris.Test.S02.2024.VO.2160p.HDTV.H265', []);
        $premier = min($complet, $ambigu, $sansFiche, $dejaPris);

        $codec = $poser('Codec.Test.S01.2024.VFF.2160p.WEB-DL-GRP', [$valeurSlug('codec-video', 'x265-hevc')]);
        $premier = min($premier, $codec);

        $passe($premier);

        $test->same('fiche avec codec vidéo : codec ajouté avant le groupe', 'Codec.Test.S01.2024.VFF.2160p.WEB-DL.x265-GRP', $titreDe($codec));
        $test->same('fiche claire : langue et source ajoutées', 'Complet.Test.S03.2024.VFF.2160p.WEB-DL.H265', $titreDe($complet));
        $test->same('complétion journalisée avec l\'ancien titre', 1, $journal($complet, 'torrent.title_completed'));
        $test->same(
            'ancien titre conservé dans le journal',
            $pack,
            (string) $connection->scalar(
                "SELECT `detail` FROM `moderation_log` WHERE `target_id` = :i AND `action` = 'torrent.title_completed'",
                ['i' => $complet],
            ),
        );
        $test->same(
            'deux sources dans la fiche : la langue claire est ajoutée, la source reste absente',
            'Ambigu.Test.S01.2024.VFF.2160p.H265',
            $titreDe($ambigu),
        );
        $test->same('fiche vide : titre intact', 'Sans.Fiche.S01.2024.2160p.H265', $titreDe($sansFiche));
        $test->same('titre proposé déjà pris : intact', 'Pris.Test.S02.2024.2160p.H265', $titreDe($dejaPris));

        $passe($premier);
        $test->same('deuxième passe : rien ne bouge', 1, $journal($complet, 'torrent.title_completed'));

        // L'interrupteur arrête la complétion, pas le rangement.
        $coupe = $poser('Coupe.Test.S01.2024.2160p.H265', [$valeur('langue-audio', 'MULTi'), $valeur('source', 'WEBRip')]);
        $reglage('torrent.title_completion', '0');
        $passe($coupe);
        $test->same('interrupteur fermé : titre intact', 'Coupe.Test.S01.2024.2160p.H265', $titreDe($coupe));
        $reglage('torrent.title_completion', '1');
        $passe($coupe);
        $test->same('interrupteur rouvert : titre complété', 'Coupe.Test.S01.2024.MULTi.2160p.WEBRip.H265', $titreDe($coupe));
    } finally {
        $connection->execute(
            'DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :u)',
            ['u' => $userId],
        );
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
        $reglage('torrent.title_completion', '1');

        if ($curseurAvant === false || $curseurAvant === null) {
            $connection->execute("DELETE FROM `settings` WHERE `key` = 'torrent.title_cursor'");
        } else {
            $reglage('torrent.title_cursor', (string) $curseurAvant);
        }
    }
};
