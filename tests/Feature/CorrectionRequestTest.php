<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\CorrectionRequestService;
use AtlasTorrent\Services\Torrent\PendingQueueService;

/**
 * Demande de correction groupée : un message par auteur, publications laissées
 * en attente, rien d'envoyé quand il n'y a rien à dire.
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
        $test->suite('Demande de correction groupée (ignoré — base injoignable)');

        return;
    }

    $test->suite('Demande de correction groupée');

    $creer = static function () use ($connection): int {
        $nom = 'cr_' . bin2hex(random_bytes(3));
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
    $staff = $creer();
    $auteurA = $creer();
    $auteurB = $creer();
    $auteurC = $creer();
    $utilisateurs = [$staff, $auteurA, $auteurB, $auteurC];

    $poser = static function (int $auteur, string $titre, string $statut = 'pending') use ($connection): int {
        $connection->execute(
            'INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`,
                 `size_bytes`, `file_count`, `status`)
             VALUES ((SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1), :u, :t, :h, \'x\', \'<p>x</p>\', 1, 1, :s)',
            ['u' => $auteur, 't' => $titre, 'h' => bin2hex(random_bytes(20)), 's' => $statut],
        );

        return (int) $connection->scalar('SELECT MAX(`id`) FROM `torrents` WHERE `uploader_id` = :u', ['u' => $auteur]);
    };
    $messagesDe = static fn (int $auteur): array => $connection->select(
        'SELECT m.`content` FROM `messages` m
         JOIN `conversation_members` cm ON cm.`conversation_id` = m.`conversation_id`
         WHERE cm.`user_id` = :u AND m.`sender_id` <> :v',
        ['u' => $auteur, 'v' => $auteur],
    );
    $statut = static fn (int $id): string => (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :id', ['id' => $id]);

    $service = $container->make(CorrectionRequestService::class);
    $s = bin2hex(random_bytes(3));

    try {
        // Deux publications à reprendre chez A, une propre chez B, une en ligne chez C.
        $a1 = $poser($auteurA, "Film.Un.{$s}.1080p.x265-GRP");
        $a2 = $poser($auteurA, "Film.Deux.{$s}.720p.x264-GRP");
        $b1 = $poser($auteurB, "Film.Propre.{$s}.2026.MULTi.VFF.1080p.WEB-DL.x265-GRP");
        $c1 = $poser($auteurC, "Film.Actif.{$s}.1080p.x265-GRP", 'active');

        $bilan = $service->send($staff, [$a1, $a2, $b1, $c1], '');

        $test->same('un message pour A seulement', [1, 2], [$bilan['authors'], $bilan['torrents']]);
        $test->same('B (rien à dire) et C (en ligne) écartés', 2, $bilan['skipped']);
        $recus = $messagesDe($auteurA);
        $test->same('A reçoit un seul message', 1, count($recus));
        $texte = (string) ($recus[0]['content'] ?? '');
        $test->assert('le message liste les deux torrents', str_contains($texte, "Film.Un.{$s}") && str_contains($texte, "Film.Deux.{$s}"));
        $test->assert('le message dit ce qui manque', str_contains($texte, 'Il manque dans le titre'));
        $test->same('B ne reçoit rien', [], $messagesDe($auteurB));
        $test->same('C ne reçoit rien', [], $messagesDe($auteurC));
        $test->same('les publications restent en attente', ['pending', 'pending'], [$statut($a1), $statut($a2)]);
        $test->same('l\'action est journalisée', 2, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `moderation_log` WHERE `action` = 'torrent.correction_requested' AND `target_id` IN (:a, :b)",
            ['a' => $a1, 'b' => $a2],
        ));

        // La file distingue ce qui attend l'auteur de ce qui attend le staff.
        $marque = static fn (int $id): bool => $connection->scalar('SELECT `correction_requested_at` FROM `torrents` WHERE `id` = :id', ['id' => $id]) !== null;
        $test->same('A1 et A2 marqués, B1 non', [true, true, false], [$marque($a1), $marque($a2), $marque($b1)]);
        $file = $container->make(PendingQueueService::class);
        $idsDe = static fn (array $page): array => array_map(static fn (array $i): int => (int) $i['id'], $page['items']);
        $correction = $file->page(1, 500, 'correction');
        $test->assert('filtre « correction » : A1 et A2, pas B1', in_array($a1, $idsDe($correction), true) && in_array($a2, $idsDe($correction), true) && !in_array($b1, $idsDe($correction), true));
        $principale = $idsDe($file->page(1, 500, ''));
        $test->assert('liste principale (Tous) : ni A1 ni A2, mais B1', !in_array($a1, $principale, true) && !in_array($a2, $principale, true) && in_array($b1, $principale, true));
        $test->assert('« Prêts à valider » ne contient plus A1 ni A2', array_intersect([$a1, $a2], $idsDe($file->page(1, 500, 'seed')) + $idsDe($file->page(1, 500, 'unknown')) + $idsDe($file->page(1, 500, 'no_seed'))) === []);
        $test->assert('la date de demande est donnée à la vue', ($correction['items'][0]['correction_requested_at'] ?? null) !== null);

        // Avec un mot du staff, B (rien d'anormal) reçoit quand même le message.
        $bilan = $service->send($staff, [$b1], 'Peux-tu vérifier la fiche ?');
        $test->same('mot du staff : B reçoit un message', [1, 1], [$bilan['authors'], $bilan['torrents']]);
        $test->assert('le mot est en tête du message', str_starts_with((string) ($messagesDe($auteurB)[0]['content'] ?? ''), 'Peux-tu vérifier la fiche ?'));

        // Auteur qui n'accepte aucun message : compté, pas d'erreur.
        $container->make(AtlasTorrent\Services\PreferenceService::class)->set($auteurA, 'privacy.messages_from', 'none');
        $bilan = $service->send($staff, [$a1], '');
        $test->same('auteur injoignable : compté', [0, 1], [$bilan['authors'], $bilan['blocked']]);

        // Sélection vide ou inconnue.
        $test->same('publication inconnue : rien d\'envoyé', 0, $service->send($staff, [2000000000], 'x')['authors']);
    } finally {
        $liste = implode(',', array_map('intval', $utilisateurs));
        $connection->execute("DELETE FROM `moderation_log` WHERE `target_type` = 'torrent' AND `target_id` IN (SELECT `id` FROM `torrents` WHERE `uploader_id` IN ({$liste}))");
        $connection->execute("DELETE FROM `notifications` WHERE `user_id` IN ({$liste})");
        $connection->execute("DELETE FROM `conversations` WHERE `id` IN (SELECT `conversation_id` FROM `conversation_members` WHERE `user_id` IN ({$liste}))");
        $connection->execute("DELETE FROM `torrents` WHERE `uploader_id` IN ({$liste})");
        $connection->execute("DELETE FROM `users` WHERE `id` IN ({$liste})");
    }
};
