<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\ModerationLogRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\TitleCorrectionService;

/**
 * Correction du titre dans l'ordre de la convention : par un modérateur ou à
 * la publication. L'ancien titre est journalisé, rien d'autre ne bouge.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Correction du titre (ignoré — base injoignable)');

        return;
    }

    $test->suite('Correction du titre');

    $name = 'tc_' . bin2hex(random_bytes(3));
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

    $insert = static function (string $titre, string $statut) use ($connection, $categorieId, $userId): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`,
                 `description_rendered`, `size_bytes`, `file_count`, `status`)
             VALUES (:cat, :user, :titre, :hash, \'x\', \'<p>x</p>\', 1, 1, :statut)',
            ['cat' => $categorieId, 'user' => $userId, 'titre' => $titre, 'hash' => bin2hex(random_bytes(20)), 'statut' => $statut],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
    };

    $titreDe = static fn (int $id): string => (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $id]);
    $journal = static fn (int $id, string $action): int => (int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `target_id` = :i AND `action` = :a',
        ['i' => $id, 'a' => $action],
    );

    $service = new TitleCorrectionService(
        new TorrentRepository($connection),
        new ModerationLogService(new ModerationLogRepository($connection), $config),
    );

    $desordre = 'La.Chevre.1981.VOF.1080p.BluRay.HEVC.DTS.HD.MA.2.0-AZAZE';
    $range = 'La.Chevre.1981.VOF.1080p.BluRay.DTS.HD.MA.2.0.HEVC-AZAZE';

    try {
        $enAttente = $insert($desordre, 'pending');
        $test->same('modérateur : titre corrigé', TitleCorrectionService::APPLIED, $service->applyByModerator($enAttente, $userId));
        $test->same('modérateur : nouveau titre', $range, $titreDe($enAttente));
        $test->same('modérateur : correction journalisée', 1, $journal($enAttente, 'torrent.title_corrected'));
        $test->same('modérateur : déjà rangé, rien à faire', TitleCorrectionService::NOTHING, $service->applyByModerator($enAttente, $userId));

        $autreDesordre = 'Un.Autre.Film.1999.VOF.1080p.BluRay.HEVC.DTS.HD.MA.2.0-AZAZE';
        $enLigne = $insert($autreDesordre, 'active');
        $test->same('modérateur : refusé hors file d\'attente', TitleCorrectionService::GONE, $service->applyByModerator($enLigne, $userId));
        $test->same('modérateur : titre en ligne intact', $autreDesordre, $titreDe($enLigne));

        $auto = $insert($desordre, 'pending');
        $test->same('un autre torrent porte déjà ce titre : on ne touche pas', TitleCorrectionService::TAKEN, $service->applyByModerator($auto, $userId));
        $test->same('titre laissé tel quel', $desordre, $titreDe($auto));
        $connection->execute('DELETE FROM `torrents` WHERE `id` = :i', ['i' => $enAttente]);

        $resultat = $service->applyOnPublication($auto);
        $test->same('publication : ancien et nouveau titre rendus', ['from' => $desordre, 'to' => $range], $resultat);
        $test->same('publication : titre remis dans l\'ordre', $range, $titreDe($auto));
        $test->same('publication : journalisée sans auteur', 1, $journal($auto, 'torrent.title_auto_corrected'));
        $test->same('publication : plus rien à corriger', null, $service->applyOnPublication($auto));

        $test->assert('publication directe en ligne corrigée aussi', $service->applyOnPublication($enLigne) !== null);

        // Le bouton du modérateur remet aussi les points manquants ; le site seul ne touche pas aux espaces.
        $colle = $insert('Mistletoe.Murders.2024.S03E03.MULTi.VFF.1080p.WEBRip.DDP2.0x265-JTBC', 'pending');
        $test->same('bouton : point oublie avant le codec', TitleCorrectionService::APPLIED, $service->applyByModerator($colle, $userId));
        $test->same('bouton : titre corrige', 'Mistletoe.Murders.2024.S03E03.MULTi.VFF.1080p.WEBRip.DDP2.0.x265-JTBC', $titreDe($colle));

        $espacesBouton = $insert('Indochine - Arena Tour (2026) VFF 2160p UHD BluRay x265 10bit TrueHD Atmos 7.1-Tristanna', 'pending');
        $test->same('publication : titre a espaces laisse tel quel', null, $service->applyOnPublication($espacesBouton));
        $test->same('bouton : espaces remplaces par des points', TitleCorrectionService::APPLIED, $service->applyByModerator($espacesBouton, $userId));
        $test->same('bouton : titre a points', 'Indochine.Arena.Tour.2026.VFF.2160p.UHD.BluRay.x265.10bit.TrueHD.Atmos.7.1-Tristanna', $titreDe($espacesBouton));

        // Titre saisi à la main par un modérateur.
        $espaces = $insert('Indochine - Arena Tour 2026 VFF 2160p', 'pending');
        $voulu = 'Indochine.Arena.Tour.2026.VFF.2160p.UHD.BluRay-Tristanna';
        $test->same('renommer : titre vide refusé', TitleCorrectionService::INVALID, $service->renameByModerator($espaces, $titreDe($espaces), '   ', $userId));
        $test->same('renommer : titre trop long refusé', TitleCorrectionService::INVALID, $service->renameByModerator($espaces, $titreDe($espaces), str_repeat('a', 256), $userId));
        $test->same('renommer : identique, rien à faire', TitleCorrectionService::UNCHANGED, $service->renameByModerator($espaces, $titreDe($espaces), $titreDe($espaces), $userId));
        $test->same('renommer : titre vu périmé, rien écrasé', TitleCorrectionService::STALE, $service->renameByModerator($espaces, 'Autre titre', $voulu, $userId));
        $test->same('renommer : titre inchangé après refus', 'Indochine - Arena Tour 2026 VFF 2160p', $titreDe($espaces));
        $test->same('renommer : accepté', TitleCorrectionService::RENAMED, $service->renameByModerator($espaces, $titreDe($espaces), $voulu, $userId));
        $test->same('renommer : nouveau titre', $voulu, $titreDe($espaces));
        $test->same('renommer : journalisé', 1, $journal($espaces, 'torrent.title_renamed'));

        $jumeau = $insert('Autre.Titre.2026', 'pending');
        $test->same('renommer : titre déjà pris', TitleCorrectionService::TAKEN, $service->renameByModerator($jumeau, 'Autre.Titre.2026', $voulu, $userId));
        $test->same('renommer : hors file d\'attente refusé', TitleCorrectionService::GONE, $service->renameByModerator($enLigne, $titreDe($enLigne), 'Nouveau.Titre.2026', $userId));

        $retire = $insert('Film.Retire.2001.VOF.1080p.BluRay.HEVC.DTS.HD.MA.2.0-AZAZE', 'removed');
        $test->same('publication retirée : ignorée', null, $service->applyOnPublication($retire));
        $test->same('inconnu : ignoré', null, $service->applyOnPublication(0));
    } finally {
        $connection->execute(
            'DELETE FROM `moderation_log` WHERE `target_type` = \'torrent\' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :u)',
            ['u' => $userId],
        );
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $userId]);
        $connection->execute('DELETE FROM `users` WHERE `id` = :u', ['u' => $userId]);
    }
};
