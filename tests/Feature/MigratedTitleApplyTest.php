<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedTitleApplyService as Apply;
use AtlasTorrent\Services\Migration\MigratedTitleCatchUp;
use AtlasTorrent\Services\Migration\MigratedTitlePreviewService;

/**
 * Application des titres des fiches reprises : simulation sans écriture, mêmes
 * garde-fous que le renommage manuel, journal de l'ancien titre, annulation.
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
        $test->suite('Application des titres des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Application des titres des fiches reprises');

    $preview = $container->make(MigratedTitlePreviewService::class);
    $apply = $container->make(Apply::class);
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
    $staff = $membre("staff{$suffixe}");
    $autre = $membre("autre{$suffixe}");

    $valeur = static fn (string $group, string $value): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         JOIN `torrent_categories` c ON c.`id` = g.`category_id`
         WHERE c.`slug` = \'series\' AND g.`slug` = :g AND v.`slug` = :v',
        ['g' => $group, 'v' => $value],
    );

    $poser = static function (string $titre, int $auteur, bool $reprise, string $statut = 'active') use ($connection, $valeur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `migration_seed_started_at`)
             VALUES ((SELECT `id` FROM `torrent_categories` WHERE `slug` = \'series\'), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s, '
            . ($reprise ? 'NOW()' : 'NULL') . ')',
            ['u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $auteur, 't' => $titre]);

        foreach (['resolution' => '1080p', 'source' => 'web-dl', 'langue-audio' => 'vff-france'] as $group => $value) {
            $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur($group, $value)]);
        }

        return $id;
    };

    $a = $poser("Brassic {$suffixe} Saison 1", $skin, true);
    $b = $poser("Brassic {$suffixe} Saison 2", $skin, true, 'pending');
    $c = $poser("Brassic {$suffixe} Saison 3", $skin, true);
    $d = $poser("Brassic {$suffixe} Saison 4", $skin, true);
    $conforme = $poser("Brassic.{$suffixe}.S09.VFF.1080p.WEBRip", $skin, true);
    $occupant = $poser("Brassic.{$suffixe}.S03.VFF.1080p.WEB-DL", $autre, false);

    $titre = static fn (int $id): string => (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $id]);
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );
    $issues = static function (array $results): array {
        $parId = [];

        foreach ($results as $result) {
            $parId[$result['id']] = $result['outcome'];
        }

        return $parId;
    };

    try {
        $rows = $preview->preview($skin)['rows'];

        $migres = $container->make(\AtlasTorrent\Repositories\MigratedTorrentRepository::class)->memberIdsWithMigratedTorrents();
        $test->assert('--all trouve les membres avec des fiches reprises', in_array($skin, $migres, true));
        $test->assert('et ignore ceux qui n\'en ont pas', !in_array($autre, $migres, true) && !in_array($staff, $migres, true));

        $test->suite('Application des titres : simulation');

        $simulation = $apply->apply($rows, $staff, false);
        $test->same('seules les fiches à corriger sont traitées', [$a, $b, $c, $d], array_column($simulation, 'id'));
        $test->same('un titre déjà pris par un autre torrent est signalé', Apply::TAKEN, $issues($simulation)[$c]);
        $test->same('les autres seraient changées', [Apply::WOULD, Apply::WOULD, Apply::WOULD], [$issues($simulation)[$a], $issues($simulation)[$b], $issues($simulation)[$d]]);
        $test->same('rien n\'est écrit en simulation', "Brassic {$suffixe} Saison 1", $titre($a));
        $test->same('ni journalisé', 0, $journal($a, Apply::APPLIED));
        $test->same('--limit ne traite que les premières fiches', [$a, $b], array_column($apply->apply($rows, $staff, false, 2), 'id'));

        $test->suite('Application des titres : écriture');

        $titreD = "Brassic.{$suffixe}.S04.VFF.1080p.WEB-DL";
        $connection->execute('UPDATE `torrents` SET `title` = :t WHERE `id` = :i', ['t' => "Brassic {$suffixe} modifié", 'i' => $d]);
        $ecrit = $apply->apply($rows, $staff, true);
        $test->same('titre modifié entre l\'aperçu et l\'écriture : laissé tel quel', Apply::STALE, $issues($ecrit)[$d]);
        $test->same('titre déjà pris : laissé tel quel', "Brassic {$suffixe} Saison 3", $titre($c));
        $test->same('fiche en ligne : titre posé', "Brassic.{$suffixe}.S01.VFF.1080p.WEB-DL", $titre($a));
        $test->same('fiche en attente de validation : titre posé aussi', "Brassic.{$suffixe}.S02.VFF.1080p.WEB-DL", $titre($b));
        $test->same('le titre conforme n\'est pas touché', "Brassic.{$suffixe}.S09.VFF.1080p.WEBRip", $titre($conforme));
        $test->same('le journal garde l\'ancien titre', 1, $journal($a, Apply::APPLIED));
        $test->same('avec l\'ancien et le nouveau titre', "Brassic {$suffixe} Saison 1 → Brassic.{$suffixe}.S01.VFF.1080p.WEB-DL", (string) $connection->scalar('SELECT `detail` FROM `moderation_log` WHERE `target_id` = :i AND `action` = :a', ['i' => $a, 'a' => Apply::APPLIED]));
        $test->same('aucune écriture pour les fiches laissées telles quelles', 0, $journal($c, Apply::APPLIED) + $journal($d, Apply::APPLIED));

        $test->suite('Application des titres : relance et annulation');

        $apercu = $preview->preview($skin);
        $test->same('l\'aperçu compte les fiches corrigées dans le journal', 2, $apercu['changed']);
        $relance = $apply->apply($apercu['rows'], $staff, true);
        $test->same('relancer ne retouche pas les fiches déjà corrigées (seule la fiche au titre pris reste)', [$c], array_column($relance, 'id'));

        $connection->execute('UPDATE `torrents` SET `title` = :t WHERE `id` = :i', ['t' => "Brassic {$suffixe} Saison 4", 'i' => $d]);
        $annulation = $apply->undo($preview->preview($skin)['rows'], $staff, false);
        $test->same('simulation d\'annulation : les deux fiches changées', [$a, $b], array_column($annulation, 'id'));
        $test->same('rien n\'est remis en simulation', "Brassic.{$suffixe}.S01.VFF.1080p.WEB-DL", $titre($a));

        $fait = $apply->undo($preview->preview($skin)['rows'], $staff, true);
        $test->same('annulation : anciens titres remis', ["Brassic {$suffixe} Saison 1", "Brassic {$suffixe} Saison 2"], [$titre($a), $titre($b)]);
        $test->same('annulation journalisée', 1, $journal($a, Apply::UNDONE));
        $test->same('et réussie', [Apply::RENAMED, Apply::RENAMED], [$issues($fait)[$a], $issues($fait)[$b]]);
        $test->same('annuler deux fois ne fait rien', [], $apply->undo($preview->preview($skin)['rows'], $staff, true));

        $apply->apply($preview->preview($skin)['rows'], $staff, true);
        $test->same('on peut réappliquer après une annulation', "Brassic.{$suffixe}.S01.VFF.1080p.WEB-DL", $titre($a));

        $connection->execute('UPDATE `torrents` SET `title` = :t WHERE `id` = :i', ['t' => 'Autre titre à la main', 'i' => $a]);
        $test->same('un titre changé à la main depuis n\'est pas écrasé par l\'annulation', 0, count(array_filter($apply->undo($preview->preview($skin)['rows'], $staff, true), static fn (array $r): bool => $r['id'] === $a)));
        $test->same('et reste ce que le staff a écrit', 'Autre titre à la main', $titre($a));

        $connection->execute('UPDATE `torrents` SET `status` = \'removed\' WHERE `id` = :i', ['i' => $b]);
        $test->same('une fiche retirée n\'est pas renommée', Apply::GONE, $issues($apply->apply([['id' => $b, 'title' => $titre($b), 'status' => 'a_corriger', 'proposed' => 'Autre']], $staff, true))[$b]);

        $test->suite('Application des titres : fiches désignées par identifiant');

        $restauree = $poser("Restauree {$suffixe} Saison 1", $autre, false, 'pending');
        $test->same('une fiche sans marque de reprise échappe à l\'aperçu par membre', 0, count($preview->preview($autre)['rows']));

        $designee = $preview->previewIds([$restauree])['rows'];
        $test->same('mais l\'aperçu par identifiant la voit', [$restauree], array_column($designee, 'id'));
        $test->same('la simulation ne l\'écrit pas', Apply::WOULD, $issues($apply->apply($designee, $staff, false))[$restauree]);
        $test->same('et le titre n\'a pas bougé', "Restauree {$suffixe} Saison 1", $titre($restauree));

        $test->same('l\'écriture la renomme', Apply::RENAMED, $issues($apply->apply($designee, $staff, true))[$restauree]);
        $test->same('avec le titre à la convention', "Restauree.{$suffixe}.S01.VFF.1080p.WEB-DL", $titre($restauree));
        $test->same('le changement est journalisé', 1, $journal($restauree, Apply::APPLIED));
        $test->same('la fiche reste en attente', 'pending', (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :i', ['i' => $restauree]));

        $test->same('l\'annulation remet l\'ancien titre', Apply::RENAMED, $issues($apply->undo($preview->previewIds([$restauree])['rows'], $staff, true))[$restauree] ?? '');
        $test->same('le titre d\'origine est revenu', "Restauree {$suffixe} Saison 1", $titre($restauree));

        $test->suite('Application des titres : liste id;titre');

        $ligne = static fn (int $id, string $titre, string $sheet, string $files): array => ['id' => $id, 'title' => "Ancien {$id}", 'category' => 'films', 'sheet' => $sheet, 'files' => $files, 'nfo' => '', 'status' => MigratedTitleCatchUp::A_VERIFIER, 'proposed' => null, 'reason' => 'x'];
        $prepare = $apply->fromList(
            [$ligne(1, '', '1080p', '1080p'), $ligne(2, '', '1080p', '1080p'), $ligne(3, '', '4k-2160p', '2160p'), $ligne(4, '', 'sd', ''), $ligne(5, '', '1080p', ''), $ligne(7, '', '1080p', '1080p')],
            [
                1 => 'Taxi.2.2000.VFF.1080p.BluRay',
                2 => 'Taxi.3.2003.VFF.720p.BluRay',
                3 => 'Avatar.2009.VFF.2160p.BluRay',
                4 => 'Vieux.Film.1950.DVDRip',
                5 => 'Rocky.1976.VFF.2160p.BluRay',
                6 => 'Inconnu.2000.1080p',
                7 => 'Taxi 2',
            ],
        );
        $test->same('titres conformes gardés', [1, 3, 4], array_column($prepare['ready'], 'id'));
        $test->same('résolution contredite par les fichiers refusée', Apply::MISMATCH, array_column($prepare['refused'], 'outcome', 'id')[2] ?? '');
        $test->same('à défaut de fichiers, la fiche fait foi', Apply::MISMATCH, array_column($prepare['refused'], 'outcome', 'id')[5] ?? '');
        $test->same('fiche absente de l\'aperçu', Apply::NOT_FOUND, array_column($prepare['refused'], 'outcome', 'id')[6] ?? '');
        $test->same('titre hors convention refusé', Apply::INVALID, array_column($prepare['refused'], 'outcome', 'id')[7] ?? '');
        $test->same('les titres prêts sont à corriger', [MigratedTitleCatchUp::A_CORRIGER], array_values(array_unique(array_column($prepare['ready'], 'status'))));

        $sansAnnee = $poser("Sans annee {$suffixe}", $autre, false, 'pending');
        $voulu = "Sans.annee.{$suffixe}.2001.VFF.1080p.WEB-DL";
        $liste = $apply->fromList($preview->previewIds([$sansAnnee])['rows'], [$sansAnnee => $voulu]);
        $test->same('la fiche réelle passe les contrôles', [$sansAnnee], array_column($liste['ready'], 'id'));
        $test->same('la liste s\'applique', Apply::RENAMED, $issues($apply->apply($liste['ready'], $staff, true))[$sansAnnee] ?? '');
        $test->same('le titre voulu est posé', $voulu, $titre($sansAnnee));
        $test->same('journalisé', 1, $journal($sansAnnee, Apply::APPLIED));
        $test->same('l\'annulation remet l\'ancien titre', Apply::RENAMED, $issues($apply->undo($preview->previewIds([$sansAnnee])['rows'], $staff, true))[$sansAnnee] ?? '');
        $test->same('titre d\'origine revenu', "Sans annee {$suffixe}", $titre($sansAnnee));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` IN (:a, :b))', ['a' => $skin, 'b' => $autre]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $skin, 'b' => $autre]);
        $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $staff]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b, :c)', ['a' => $skin, 'b' => $staff, 'c' => $autre]);
    }

    unset($occupant, $conforme);
};
