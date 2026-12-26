<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Migration\MigratedTitlePreviewService;

/**
 * Aperçu des titres des fiches reprises : il lit la fiche, les fichiers et le
 * journal, ne touche qu'aux fiches reprises du membre, et n'écrit rien.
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
        $test->suite('Aperçu des titres des fiches reprises (ignorée — base absente)');

        return;
    }

    $test->suite('Aperçu des titres des fiches reprises');

    $service = $container->make(MigratedTitlePreviewService::class);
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

    $categorie = static fn (string $slug): int => (int) $connection->scalar('SELECT `id` FROM `torrent_categories` WHERE `slug` = :s', ['s' => $slug]);
    $valeur = static fn (string $categorySlug, string $group, string $value): int => (int) $connection->scalar(
        'SELECT v.`id` FROM `torrent_attribute_values` v
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         JOIN `torrent_categories` c ON c.`id` = g.`category_id`
         WHERE c.`slug` = :c AND g.`slug` = :g AND v.`slug` = :v',
        ['c' => $categorySlug, 'g' => $group, 'v' => $value],
    );

    $poser = static function (string $titre, string $slug, int $auteur, bool $reprise, string $statut, array $valeurs, array $fichiers) use ($connection, $categorie, $valeur): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`, `migration_seed_started_at`)
             VALUES (:c, :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s, ' . ($reprise ? 'NOW()' : 'NULL') . ')',
            ['c' => $categorie($slug), 'u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u AND `title` = :t', ['u' => $auteur, 't' => $titre]);

        foreach ($valeurs as $group => $values) {
            foreach ($values as $value) {
                $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v)', ['t' => $id, 'v' => $valeur($slug, $group, $value)]);
            }
        }

        foreach ($fichiers as $position => $chemin) {
            $connection->execute('INSERT INTO `torrent_files` (`torrent_id`, `path`, `size_bytes`, `position`) VALUES (:t, :p, 1, :n)', ['t' => $id, 'p' => $chemin, 'n' => $position]);
        }

        return $id;
    };

    $fiche = ['resolution' => ['1080p'], 'source' => ['web-dl'], 'langue-audio' => ['vff-france']];

    $conforme = $poser("Brassic.S01.VFF.1080p.WEB-DL.{$suffixe}", 'series', $skin, true, 'active', $fiche, []);
    $serie = $poser("Brassic {$suffixe} Saison 3", 'series', $skin, true, 'active', $fiche, ['Brassic.S03E01.1080p.mkv']);
    $film = $poser("Heat {$suffixe} (1995)", 'films', $skin, true, 'active', $fiche, ['Heat.1995.1080p.mkv']);
    $douteuse = $poser("Heat 2 {$suffixe} (1999)", 'films', $skin, true, 'active', ['source' => ['web-dl']], ['Heat.2.720p.mkv']);
    $retiree = $poser("Retiree {$suffixe} Saison 1", 'series', $skin, true, 'removed', $fiche, []);
    $ordinaire = $poser("Ordinaire {$suffixe} Saison 1", 'series', $skin, false, 'active', $fiche, []);
    $avecCodecs = $poser("Codecs{$suffixe} Saison 1", 'series', $autre, true, 'active', $fiche + ['codec-video' => ['x265-hevc'], 'codec-audio' => ['aac']], []);
    $dAutrui = $poser("Autrui {$suffixe} Saison 1", 'series', $autre, true, 'active', $fiche, []);
    $restauree = $poser("Restauree {$suffixe} Saison 2", 'series', $autre, false, 'pending', $fiche, []);

    $connection->execute(
        'INSERT INTO `moderation_log` (`staff_id`, `action`, `target_type`, `target_id`, `detail`) VALUES (NULL, \'torrent.title_normalized\', \'torrent\', :t, :d)',
        ['t' => $serie, 'd' => 'Ancien titre de la serie'],
    );

    $avant = (int) $connection->scalar('SELECT COUNT(*) FROM `torrents`') . '|' . (string) $connection->scalar('SELECT MD5(GROUP_CONCAT(`title` ORDER BY `id`)) FROM `torrents`');

    try {
        $apercu = $service->preview($skin);
        $parId = [];

        foreach ($apercu['rows'] as $ligne) {
            $parId[$ligne['id']] = $ligne;
        }

        $test->same('seules les fiches reprises encore en ligne du membre', [$conforme, $serie, $film, $douteuse], array_keys($parId));
        $test->same('titre conforme : gardé', 'conforme', $parId[$conforme]['status']);
        $test->same('série : titre proposé', 'a_corriger', $parId[$serie]['status']);
        $test->same('série : le titre proposé suit la convention', "Brassic.{$suffixe}.S03.VFF.1080p.WEB-DL", $parId[$serie]['proposed']);
        $test->same('film : nom à parenthèses, titre proposé', 'a_corriger', $parId[$film]['status']);
        $test->same('fiche douteuse : à vérifier', 'a_verifier', $parId[$douteuse]['status']);
        $test->same('la raison est donnée', 'résolution de la fiche vide (fichiers : 720p)', $parId[$douteuse]['reason']);
        $test->same('colonnes du CSV : catégorie, fiche, fichiers', ['films', '', '720p'], [$parId[$douteuse]['category'], $parId[$douteuse]['sheet'], $parId[$douteuse]['files']]);
        $test->same('une fiche lisible par ses fichiers est comptée à part', 1, $apercu['readable']);
        $test->same('et la raison ne porte pas l\'indice', [1], array_values($apercu['reasons']));
        $test->same('les compteurs suivent', [1, 2, 1], array_values($apercu['counts']));
        $test->same('le journal repère la fiche déjà corrigée', 1, $apercu['changed']);
        $test->same('et donne l\'avant / après', [$serie, 'Ancien titre de la serie', "Brassic {$suffixe} Saison 3"], [$apercu['examples'][0]['id'], $apercu['examples'][0]['before'], $apercu['examples'][0]['after']]);

        $apres = (int) $connection->scalar('SELECT COUNT(*) FROM `torrents`') . '|' . (string) $connection->scalar('SELECT MD5(GROUP_CONCAT(`title` ORDER BY `id`)) FROM `torrents`');
        $test->same('rien n\'est modifié en base', $avant, $apres);
        $test->same('les codecs de la fiche finissent le titre proposé', "Codecs{$suffixe}.S01.VFF.1080p.WEB-DL.AAC.x265", array_column($service->preview($autre)['rows'], 'proposed', 'id')[$avecCodecs]);
        $test->same('membre sans fiche reprise : aperçu vide', 0, count($service->preview($autre + 100000)['rows']));

        $parIds = $service->previewIds([$restauree, $ordinaire, $retiree, $restauree, 999999999]);
        $test->same('--ids : les fiches non reprises sont lues, les retirées et les inconnues ignorées', [$ordinaire, $restauree], array_column($parIds['rows'], 'id'));
        $test->same('--ids : la fiche restaurée en attente reçoit un titre proposé', "Restauree.{$suffixe}.S02.VFF.1080p.WEB-DL", array_column($parIds['rows'], 'proposed', 'id')[$restauree]);
        $test->same('--ids : même analyse que l\'aperçu par membre', $parId[$serie]['proposed'], array_column($service->previewIds([$serie])['rows'], 'proposed', 'id')[$serie]);
        $test->same('--ids : sans identifiant, aucun résultat', 0, count($service->previewIds([])['rows']));
        $test->same('la marque de reprise reste nécessaire pour l\'aperçu par membre', false, in_array($restauree, array_column($service->preview($autre)['rows'], 'id'), true));
        $test->same('--ids : rien n\'est modifié en base', $avant, (int) $connection->scalar('SELECT COUNT(*) FROM `torrents`') . '|' . (string) $connection->scalar('SELECT MD5(GROUP_CONCAT(`title` ORDER BY `id`)) FROM `torrents`'));

        $tous = $service->preview($skin, false);
        $test->same('--tous : les fiches déposées sur le site sont lues aussi, les retirées non', [$conforme, $serie, $film, $douteuse, $ordinaire], array_column($tous['rows'], 'id'));
        $test->same('--tous : même analyse que pour les fiches reprises', $parId[$serie]['proposed'], array_column($tous['rows'], 'proposed', 'id')[$serie]);
        $test->same('--tous : une fiche en attente non reprise est lue', [$avecCodecs, $dAutrui, $restauree], array_column($service->preview($autre, false)['rows'], 'id'));
        $test->same('--tous : membre sans fiche, aperçu vide', 0, count($service->preview($autre + 100000, false)['rows']));
        $membres = $container->make(\AtlasTorrent\Repositories\MigratedTorrentRepository::class)->memberIdsWithMigratedTorrents(false);
        $test->same('--tous : les membres listés viennent de tout le catalogue', [true, true], [in_array($skin, $membres, true), in_array($autre, $membres, true)]);
        $test->same('--tous : rien n\'est modifié en base', $avant, (int) $connection->scalar('SELECT COUNT(*) FROM `torrents`') . '|' . (string) $connection->scalar('SELECT MD5(GROUP_CONCAT(`title` ORDER BY `id`)) FROM `torrents`'));
    } finally {
        $connection->execute('DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` = :t', ['t' => $serie]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` IN (:a, :b)', ['a' => $skin, 'b' => $autre]);
        $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $skin, 'b' => $autre]);
    }

    unset($retiree, $ordinaire, $dAutrui);
};
