<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\PublishedSheetAuditService;

/**
 * « Fiches à vérifier » : les torrents en ligne dont le titre contredit la
 * fiche sont listés, filtrables par auteur, et la Source se corrige avec trace.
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
        $test->suite('Contrôle des fiches en ligne (ignoré — base injoignable)');

        return;
    }

    $test->suite('Contrôle des fiches en ligne');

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
    $s = bin2hex(random_bytes(3));
    $creer = static function (string $nom) use ($connection): int {
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` ORDER BY `id` LIMIT 1))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => password_hash('x', PASSWORD_DEFAULT), 's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :n', ['n' => $nom]);
    };
    $auteurA = $creer("fa_{$s}");
    $auteurB = $creer("fb_{$s}");
    $moderateur = $creer("fm_{$s}");

    $poser = static function (int $auteur, string $titre, string $statut, int $source) use ($connection, $categorie, $p1080): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES (:c, :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s)',
            ['c' => $categorie, 'u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );
        $id = (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
        $connection->execute('INSERT INTO `torrent_attributes` (`torrent_id`, `value_id`) VALUES (:t, :v), (:t2, :w)', ['t' => $id, 'v' => $source, 't2' => $id, 'w' => $p1080]);

        return $id;
    };
    $sources = static fn (int $id): array => array_column($connection->select(
        'SELECT v.`name` FROM `torrent_attributes` ta
         JOIN `torrent_attribute_values` v ON v.`id` = ta.`value_id`
         JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
         WHERE ta.`torrent_id` = :t AND g.`name` = \'Source\'',
        ['t' => $id],
    ), 'name');

    $enLigneA = $poser($auteurA, "Film.A.{$s}.2019.MULTi.VFF.1080p.BluRay.HDLight.x265-GRP", 'active', $remux);
    $accordA = $poser($auteurA, "Film.B.{$s}.2019.MULTi.VFF.1080p.BluRay.HDLight.x265-GRP", 'active', $bluray);
    $enLigneB = $poser($auteurB, "Film.C.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", 'active', $remux);
    $ambigu = $poser($auteurB, "Film.D.{$s}.2019.1080p.Remux.HDLight.x264-GRP", 'active', $bluray);
    $attente = $poser($auteurA, "Film.E.{$s}.2019.MULTi.VFF.1080p.BluRay.HDLight.x265-GRP", 'pending', $remux);

    $service = $container->make(PublishedSheetAuditService::class);
    $ids = static fn (array $page): array => array_map(static fn (array $i): int => $i['id'], $page['items']);

    $tous = $service->page(1, 500);
    $vus = $ids($tous);
    $test->assert('liste les torrents en ligne qui divergent', in_array($enLigneA, $vus, true) && in_array($enLigneB, $vus, true));
    $test->assert('ne liste pas un torrent d\'accord', !in_array($accordA, $vus, true));
    $test->assert('ne liste pas une publication encore en attente', !in_array($attente, $vus, true));

    $pageA = $service->page(1, 500, "fa_{$s}");
    $test->same('filtre par auteur', [$enLigneA], $ids($pageA));
    $test->same('le nombre d\'auteurs ne dépend pas du filtre', true, count($pageA['authors']) >= 2);

    $ambiguItem = array_values(array_filter($service->page(1, 500, "fb_{$s}")['items'], static fn (array $i): bool => $i['id'] === $ambigu));
    $test->same('titre ambigu : pas de divergence à signaler', [], $ambiguItem);

    $pagine = $service->page(1, 1, "fa_{$s}");
    $test->same('pagination : une ligne par page', [1, 1], [count($pagine['items']), $pagine['pages']]);

    $bilan = $service->alignMany([$enLigneA, $accordA, $attente, 999999999], $moderateur);
    $test->same('bilan : une seule fiche corrigée', ['aligned' => 1, 'nothing' => 3], $bilan);
    $test->same('la source passe à BluRay', ['BluRay'], $sources($enLigneA));
    $test->same('l\'autre torrent n\'est pas touché', ['BluRay Remux'], $sources($enLigneB));
    $test->same('une publication en attente n\'est pas touchée', ['BluRay Remux'], $sources($attente));

    $trace = (string) $connection->scalar(
        'SELECT `detail` FROM `moderation_log` WHERE `action` = \'torrent.sheet_source_aligned\' AND `target_id` = :t AND `staff_id` = :s',
        ['t' => $enLigneA, 's' => $moderateur],
    );
    $test->same('l\'ancienne valeur est journalisée', 'BluRay Remux → BluRay', $trace);

    $apres = $ids($service->page(1, 500, "fa_{$s}"));
    $test->same('le torrent corrigé quitte la liste', [], $apres);

    // Texte collé après le groupe : signalé même quand la fiche est juste, et renommage journalisé.
    $collee = $poser($auteurA, "Film.F.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP.Un.Autre.Titre", 'active', $bluray);
    $page = $service->page(1, 500, "fa_{$s}");
    $ligne = array_values(array_filter($page['items'], static fn (array $i): bool => $i['id'] === $collee))[0] ?? null;
    $test->assert('texte après le groupe : signalé', $ligne !== null && str_contains(implode(' ', $ligne['mismatches']), 'Un.Autre.Titre'));
    $test->same('le titre proposé retire la suite', "Film.F.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", $ligne['title_suggestion'] ?? null);

    $propre = "Film.F.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP";
    $ancien = "Film.F.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP.Un.Autre.Titre";
    $test->same('renommage', PublishedSheetAuditService::RENAMED, $service->rename($collee, $ancien, $propre, $moderateur));
    $test->same('le titre est changé', $propre, (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :i', ['i' => $collee]));
    $test->same('le titre précédent est journalisé', $ancien . ' → ' . $propre, (string) $connection->scalar(
        'SELECT `detail` FROM `moderation_log` WHERE `action` = \'torrent.title_renamed\' AND `target_id` = :t',
        ['t' => $collee],
    ));
    $test->same('le torrent renommé quitte la liste', false, in_array($collee, $ids($service->page(1, 500, "fa_{$s}")), true));
    $test->same('titre vide refusé', PublishedSheetAuditService::INVALID, $service->rename($enLigneB, "Film.C.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", '   ', $moderateur));
    $test->same('titre déjà pris refusé', PublishedSheetAuditService::TAKEN, $service->rename($enLigneB, "Film.C.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", $propre, $moderateur));
    $test->same('titre identique : rien à faire', PublishedSheetAuditService::UNCHANGED, $service->rename($enLigneB, "Film.C.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", "Film.C.{$s}.2019.MULTi.VFF.1080p.BluRay.x265-GRP", $moderateur));
    $test->same('titre changé entre-temps : rien n\'est écrasé', PublishedSheetAuditService::STALE, $service->rename($enLigneB, 'ancien titre périmé', "Film.C2.{$s}.2019.1080p.BluRay.x265-GRP", $moderateur));
    $test->same('une publication en attente ne se renomme pas ici', PublishedSheetAuditService::GONE, $service->rename($attente, "Film.E.{$s}.2019.MULTi.VFF.1080p.BluRay.HDLight.x265-GRP", 'Autre', $moderateur));

    $repete = $poser($auteurB, "Romeo.R.{$s}.1996.MULTi.1080p.BluRay.x265.Romeo.R.{$s}-GRP", 'active', $bluray);
    $ligne = array_values(array_filter($service->page(1, 500, "fb_{$s}")['items'], static fn (array $i): bool => $i['id'] === $repete))[0] ?? null;
    $test->assert('nom répété : signalé', $ligne !== null && str_contains(implode(' ', $ligne['mismatches']), 'répété'));
    $test->same('le titre proposé retire la reprise', "Romeo.R.{$s}.1996.MULTi.1080p.BluRay.x265-GRP", $ligne['title_suggestion'] ?? null);

    // Récapitulatif envoyé à l'auteur du filtre.
    $messagesDe = static fn (int $auteur): array => $connection->select(
        'SELECT m.`content` FROM `messages` m
         JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id`
         WHERE cm.`user_id` = :u AND m.`sender_id` <> :u2',
        ['u' => $auteur, 'u2' => $auteur],
    );
    $envoi = $service->recap($moderateur, "fb_{$s}", 'Coucou');
    $test->same('récapitulatif envoyé', [PublishedSheetAuditService::SENT], [$envoi['status']]);
    $recu = (string) ($messagesDe($auteurB)[0]['content'] ?? '');
    $test->assert('le message liste les titres et les écarts', str_contains($recu, "Film.C.{$s}") && str_contains($recu, 'Source :') && str_starts_with($recu, 'Coucou'));
    $test->same('l\'autre auteur ne reçoit rien', [], $messagesDe($auteurA));
    $test->same('l\'envoi est journalisé', '1', (string) ((int) $connection->scalar(
        'SELECT COUNT(*) FROM `moderation_log` WHERE `action` = \'torrent.sheet_recap_sent\' AND `target_id` = :u',
        ['u' => $auteurB],
    )));
    $test->same('auteur sans torrent à vérifier : rien à envoyer', PublishedSheetAuditService::NOTHING, $service->recap($moderateur, "fa_{$s}", '')['status']);

    $container->make(AtlasTorrent\Services\PreferenceService::class)->set($auteurB, 'privacy.messages_from', 'none');
    $test->same('messagerie fermée : signalé, rien envoyé', PublishedSheetAuditService::BLOCKED, $service->recap($moderateur, "fb_{$s}", '')['status']);

    // Les torrents actifs laissés derrière rallongent les passes de normalisation
    // des titres des autres tests : on range ce qu'on a créé.
    foreach ([$auteurA, $auteurB] as $auteur) {
        $connection->execute('DELETE FROM `torrent_attributes` WHERE `torrent_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` = :u)', ['u' => $auteur]);
        $connection->execute('DELETE FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
    }
    $connection->execute('DELETE FROM `moderation_log` WHERE `staff_id` = :s', ['s' => $moderateur]);
    $connection->execute('DELETE FROM `conversations` WHERE `id` IN (SELECT `conversation_id` FROM `conversation_members` WHERE `user_id` IN (:a, :b))', ['a' => $auteurA, 'b' => $auteurB]);
    $connection->execute('DELETE FROM `notifications` WHERE `user_id` IN (:a, :b)', ['a' => $auteurA, 'b' => $auteurB]);
};
