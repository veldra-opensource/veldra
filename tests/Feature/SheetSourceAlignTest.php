<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\SheetSourceAlignService;
use AtlasTorrent\Services\Torrent\TitleConventionChecker;

/**
 * « Aligner la fiche sur le titre » : la Source de la fiche d'une publication
 * en attente prend la valeur que dit son titre, avec trace.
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
        $test->suite('Alignement de la fiche sur le titre (ignoré — base injoignable)');

        return;
    }

    $test->suite('Alignement de la fiche sur le titre');

    $valeur = static fn (string $groupe, string $nom): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE g.`name` = :g AND v.`name` = :n ORDER BY v.`id` LIMIT 1',
        ['g' => $groupe, 'n' => $nom],
    );
    $remux = $valeur('Source', 'BluRay Remux');
    $bluray = $valeur('Source', 'BluRay');
    $p1080 = $valeur('Résolution', '1080p');

    if ($remux === 0 || $bluray === 0 || $p1080 === 0) {
        $test->assert('valeurs de fiche présentes dans le catalogue', false);

        return;
    }

    $categorie = (int) $connection->scalar('SELECT `category_id` FROM `torrent_attribute_groups` WHERE `name` = \'Source\' ORDER BY `id` LIMIT 1');
    $nom = 'al_' . bin2hex(random_bytes(3));
    $connection->execute(
        'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
         VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
        [
            'u' => $nom, 'c' => UserRepository::canonicalize($nom),
            'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
            'k' => bin2hex(random_bytes(32)),
        ],
    );
    $auteur = (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);

    $poser = static function (string $titre, string $statut = 'pending', ?int $source = null, bool $corrige = false) use ($connection, $auteur, $categorie, $remux, $p1080): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES (:c, :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s)',
            ['c' => $categorie, 'u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v), (:t2, :w)', ['t' => $id, 'v' => $source ?? $remux, 't2' => $id, 'w' => $p1080]);
        if ($corrige) {
            $connection->execute('UPDATE `torrents` SET `correction_requested_at` = NOW() WHERE `id` = :id', ['id' => $id]);
        }

        return $id;
    };
    $sources = static fn (int $id): array => array_column($connection->select(
        'SELECT v.`name` FROM `torrent_attributes` ta
         JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE ta.`torrent_id` = :id AND g.`name` = \'Source\'',
        ['id' => $id],
    ), 'name');

    $service = $container->make(SheetSourceAlignService::class);
    $s = bin2hex(random_bytes(3));

    try {
        $divergent = $poser("Film.{$s}.2019.MULTi.VFF.1080p.HDLight.BluRay.x265-GRP");
        $accord = $poser("Film.Remux.{$s}.2019.MULTi.1080p.REMUX.AVC-GRP");
        $enLigne = $poser("Film.Actif.{$s}.2019.MULTi.1080p.HDLight.BluRay.x265-GRP", 'active');

        $resultat = $service->align($divergent, $auteur);
        $test->same('la fiche est alignée', SheetSourceAlignService::ALIGNED, $resultat['status']);
        $test->same('la source de la fiche est celle du titre', ['BluRay'], $sources($divergent));
        $test->same('la résolution cochée n\'a pas bougé', 1, (int) $connection->scalar(
            'SELECT COUNT(*) FROM `torrent_attributes` WHERE `torrent_id` = :id AND `value_id` = :v',
            ['id' => $divergent, 'v' => $p1080],
        ));
        $test->same('l\'ancienne valeur est journalisée', 1, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'torrent.sheet_source_aligned' AND `target_id` = :id AND `detail` LIKE '%BluRay Remux%'",
            ['id' => $divergent],
        ));

        $test->same('titre et fiche d\'accord : rien ne change', SheetSourceAlignService::NOTHING, $service->align($accord, $auteur)['status']);
        $test->same('la fiche d\'accord reste Remux', ['BluRay Remux'], $sources($accord));
        $test->same('une publication déjà en ligne est laissée', SheetSourceAlignService::GONE, $service->align($enLigne, $auteur)['status']);
        $test->same('sa fiche reste inchangée', ['BluRay Remux'], $sources($enLigne));
        $lot1 = $poser("Film.Lot.{$s}.2019.MULTi.VFF.1080p.HDLight.BluRay.x265-GRP");
        $lot2 = $poser("Film.Lot2.{$s}.2019.MULTi.1080p.WEBRip.x264-GRP");
        $bilan = $service->alignMany([$lot1, $lot2, $accord, $enLigne, $lot1], $auteur);
        $test->same('le lot corrige les divergentes, laisse les autres', [2, 1, 1], [$bilan['aligned'], $bilan['nothing'], $bilan['gone']]);
        $test->same('première du lot : fiche sur BluRay', ['BluRay'], $sources($lot1));
        $test->same('seconde du lot : fiche sur WEBRip', ['WEBRip'], $sources($lot2));
        $test->same('une publication déjà d\'accord reste intacte', ['BluRay Remux'], $sources($accord));

        // Une demande de correction réglée par le geste sort de son onglet.
        $marque = static fn (int $id): bool => $connection->scalar('SELECT `correction_requested_at` FROM `torrents` WHERE `id` = :id', ['id' => $id]) !== null;
        $titreNet = "Film.Net.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP";
        $test->same('le titre de test est complet', [], TitleConventionChecker::missing($titreNet));
        $reglee = $poser($titreNet, 'pending', null, true);
        $deja = $poser("Film.Net2.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", 'pending', $bluray, true);
        $incomplete = $poser("Film.Inc.{$s}.1080p.x265-GRP", 'pending', null, true);
        $test->assert('la demande de correction est posée', $marque($reglee) && $marque($deja) && $marque($incomplete));

        $resultat = $service->align($reglee, $auteur);
        $test->same('alignée et libérée', [SheetSourceAlignService::ALIGNED, true], [$resultat['status'], $resultat['released']]);
        $test->same('la demande de correction est levée', false, $marque($reglee));

        $resultat = $service->align($deja, $auteur);
        $test->same('déjà d\'accord mais encore marquée : libérée sans rien modifier', [SheetSourceAlignService::NOTHING, true], [$resultat['status'], $resultat['released']]);
        $test->same('sa demande de correction est levée', false, $marque($deja));

        $resultat = $service->align($incomplete, $auteur);
        $test->same('titre incomplet : la demande reste', [false, true], [$resultat['released'], $marque($incomplete)]);

        $test->same('un second geste ne change plus rien', SheetSourceAlignService::NOTHING, $service->align($divergent, $auteur)['status']);
    } finally {
        $connection->execute("DELETE FROM `moderation_log` WHERE `target_type` = 'torrent' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :u)", ['u' => $auteur]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $auteur]);
    }
};
