<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Community\ContentRequestCommunityService;
use AtlasTorrent\Services\Community\ContentRequestService;
use AtlasTorrent\Services\Community\RequestBountyService;

/**
 * Demandes de contenu : création, qualité, anonymat, remplissage réel.
 *
 * Aucune demande de test ne porte de lien TMDB : la création ne sort donc
 * jamais vers le réseau.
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
        $test->suite('Demandes de contenu (ignoré — base injoignable)');

        return;
    }

    $test->suite('Demandes de contenu');

    $service = $container->make(ContentRequestService::class);
    $social = $container->make(ContentRequestCommunityService::class);

    $creerCompte = static function () use ($connection): int {
        $username = 'demande_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = :r))',
            [
                'u' => $username,
                'c' => UserRepository::canonicalize($username),
                'p' => password_hash('x', PASSWORD_DEFAULT),
                's' => password_hash('x', PASSWORD_DEFAULT),
                'k' => bin2hex(random_bytes(32)),
                'r' => 'member',
            ],
        );

        return (int) $connection->scalar(
            'SELECT `id` FROM `users` WHERE `username_canonical` = :c',
            ['c' => UserRepository::canonicalize($username)],
        );
    };

    $categorie = (int) $connection->scalar('SELECT `id` FROM `torrent_categories` ORDER BY `id` LIMIT 1');
    $poser = static function (int $auteur, string $statut) use ($connection, $categorie): int {
        $connection->execute(
            "INSERT INTO `torrents`
                (`category_id`, `uploader_id`, `title`, `info_hash`, `description`, `description_rendered`, `status`)
             VALUES (:cat, :up, :titre, :hash, 'd', '<p>d</p>', :statut)",
            [
                'cat' => $categorie, 'up' => $auteur, 'titre' => 'Demande.Test.2020.1080p-T',
                'hash' => bin2hex(random_bytes(20)), 'statut' => $statut,
            ],
        );

        return $connection->lastInsertId();
    };

    $auteur = $creerCompte();
    $staff = $creerCompte();
    $autre = $creerCompte();
    $torrents = [];

    try {
        $champs = [
            'title' => 'Un film de test', 'description' => null, 'category_id' => null,
            'year' => 2020, 'reference_url' => null, 'resolution' => '1080p', 'anonymous' => true,
        ];
        $id = $service->create($auteur, $champs);
        $detail = $service->detail($id);

        $test->same('qualité enregistrée', '1080p', $detail['resolution'] ?? null);
        $test->same('anonymat enregistré', 1, (int) ($detail['anonymous'] ?? 0));
        $test->assert('sans lien TMDB, pas de fiche', array_key_exists('sheet', $detail) && $detail['sheet'] === null);

        $invalide = $service->create($auteur, ['resolution' => '8k', 'anonymous' => false] + $champs);
        $ligne = $service->detail($invalide);
        $test->assert(
            'une qualité inconnue est ignorée',
            is_array($ligne) && array_key_exists('resolution', $ligne) && $ligne['resolution'] === null,
        );

        $brouillon = $poser($auteur, 'pending');
        $torrents[] = $brouillon;
        $test->same(
            'un torrent non publié ne remplit pas',
            ContentRequestService::BAD_TORRENT,
            $service->fill($id, $brouillon, $staff),
        );
        $test->same(
            'un torrent inexistant ne remplit pas',
            ContentRequestService::BAD_TORRENT,
            $service->fill($id, 2147483000, $staff),
        );
        $test->same('la demande reste ouverte', 'open', $service->detail($id)['status'] ?? null);

        $publie = $poser($autre, 'active');
        $torrents[] = $publie;
        $test->same('un torrent publié remplit', ContentRequestService::FILLED, $service->fill($id, $publie, $staff));

        $rempli = $service->detail($id);
        $test->same('le torrent est lié', $publie, (int) ($rempli['torrent_id'] ?? 0));
        $test->same('le remplisseur est gardé', $staff, (int) ($rempli['filled_by'] ?? 0));
        $test->same(
            'le pseudo de l’uploader est fourni',
            $connection->scalar(
                'SELECT u.`username` FROM `torrents` t JOIN `users` u ON u.`id` = t.`uploader_id` WHERE t.`id` = :id',
                ['id' => $publie],
            ),
            $rempli['torrent_uploader'] ?? null,
        );
        $test->same(
            'le demandeur est prévenu',
            1,
            (int) $connection->scalar(
                "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'request.filled' AND `subject_id` = :s",
                ['u' => $auteur, 's' => $id],
            ),
        );
        $test->same(
            'on ne remplit qu\'une fois',
            ContentRequestService::NOT_OPEN,
            $service->fill($id, $publie, $staff),
        );
        $test->same(
            'demande inconnue',
            ContentRequestService::NOT_FOUND,
            $service->fill(2147483000, $publie, $staff),
        );

        $test->assert('un membre ne peut pas supprimer la demande', !$service->cancel($invalide, false));
        $test->assert('le staff peut la supprimer', $service->cancel($invalide, true));

        // --- Prime en points -------------------------------------------------
        $solde = static fn (int $compte): float => (float) $connection->scalar(
            'SELECT COALESCE(SUM(`delta`), 0) FROM `bonus_events` WHERE `user_id` = :u',
            ['u' => $compte],
        );
        $crediter = static function (int $compte, float $points) use ($connection): void {
            $connection->execute(
                "INSERT INTO `bonus_events` (`user_id`, `delta`, `reason`) VALUES (:u, :d, 'grant')",
                ['u' => $compte, 'd' => $points],
            );
            $connection->execute('UPDATE `users` SET `bonus_points` = :p WHERE `id` = :u', ['p' => $points, 'u' => $compte]);
        };
        $crediter($auteur, 1000);

        $test->same(
            'prime hors bornes refusée',
            ContentRequestService::BOUNTY_INVALID,
            $service->addBounty($id2 = $service->create($auteur, $champs), $auteur, 5),
        );
        $test->same(
            'prime sans solde suffisant refusée',
            ContentRequestService::BOUNTY_FUNDS,
            $service->addBounty($id2, $auteur, 5000),
        );
        $test->same('rien n\'est retiré en cas de refus', 1000.0, $solde($auteur));
        $test->same(
            'un autre membre ne peut pas primer',
            ContentRequestService::BOUNTY_REFUSED,
            $service->addBounty($id2, $autre, 100),
        );
        $test->same('prime posée', ContentRequestService::BOUNTY_SET, $service->addBounty($id2, $auteur, 300));
        $test->same('points mis de côté', 700.0, $solde($auteur));
        $test->same(
            'une seule prime par demande',
            ContentRequestService::BOUNTY_REFUSED,
            $service->addBounty($id2, $auteur, 100),
        );

        $refusee = false;
        try {
            $service->create($auteur, ['bounty' => 5000] + $champs);
        } catch (DomainException) {
            $refusee = true;
        }
        $test->assert('création avec prime impayable : refusée', $refusee);
        $test->same(
            'et aucune demande n\'est créée',
            2,
            (int) $connection->scalar('SELECT COUNT(*) FROM `content_requests` WHERE `user_id` = :u', ['u' => $auteur]),
        );

        $publie2 = $poser($autre, 'active');
        $torrents[] = $publie2;
        $test->same('remplissage avec prime', ContentRequestService::FILLED, $service->fill($id2, $publie2, $staff));
        $test->same('l\'uploader touche la prime', 300.0, $solde($autre));
        $test->same('le demandeur ne récupère rien', 700.0, $solde($auteur));
        $test->same(
            'pas de double versement',
            ContentRequestService::NOT_OPEN,
            $service->fill($id2, $publie2, $staff),
        );
        $test->same('solde de l\'uploader inchangé', 300.0, $solde($autre));

        $id3 = $service->create($auteur, ['bounty' => 200] + $champs);
        $test->same('prime posée à la création', 500.0, $solde($auteur));
        $test->assert('suppression par le staff', $service->cancel($id3, true));
        $test->same('prime rendue à la suppression', 700.0, $solde($auteur));

        $id4 = $service->create($auteur, ['bounty' => 100] + $champs);
        $propre = $poser($auteur, 'active');
        $torrents[] = $propre;
        $service->fill($id4, $propre, $staff);
        $test->same('auto-remplissage : prime rendue', 700.0, $solde($auteur));

        $id5 = $service->create($auteur, ['bounty' => 100] + $champs);
        $test->assert('un membre ne supprime pas', !$service->cancel($id5, false));
        $test->assert('le staff supprime une demande', $service->cancel($id5, true));
        $test->same('la prime revient au demandeur', 700.0, $solde($auteur));
        $test->assert('le staff supprime aussi une demande remplie', $service->cancel($id4, true));

        // --- Votes et commentaires -------------------------------------------
        $id6 = $service->create($auteur, $champs);
        $test->assert('on ne vote pas pour sa propre demande', $social->toggleVote($id6, $auteur) === null);
        $test->same('premier vote', ['voted' => true, 'count' => 1], $social->toggleVote($id6, $autre));
        $test->same('deuxième membre', ['voted' => true, 'count' => 2], $social->toggleVote($id6, $staff));
        $test->assert('le vote est mémorisé', $social->hasVoted($id6, $autre));
        $test->same('retrait du vote', ['voted' => false, 'count' => 1], $social->toggleVote($id6, $autre));

        $test->assert('commentaire vide refusé', !$social->addComment($id6, $autre, '   '));
        $test->assert('commentaire trop long refusé', !$social->addComment($id6, $autre, str_repeat('a', 2001)));
        $test->assert('commentaire accepté', $social->addComment($id6, $autre, 'Dispo en 4K chez moi'));
        $test->same('le demandeur est prévenu', 1, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'request.comment'",
            ['u' => $auteur],
        ));
        $test->assert('l\'auteur se commente sans notification', $social->addComment($id6, $auteur, 'Merci'));
        $test->same('une seule notification', 1, (int) $connection->scalar(
            "SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :u AND `type` = 'request.comment'",
            ['u' => $auteur],
        ));
        $liste = $social->comments($id6);
        $test->same('deux commentaires listés', 2, count($liste));
        $premier = (int) $liste[0]['id'];
        $test->assert('un tiers ne supprime pas', !$social->deleteComment($premier, $id6, $staff, false));
        $test->assert('l\'auteur supprime le sien', $social->deleteComment($premier, $id6, $autre, false));
        $test->assert('le staff supprime n\'importe lequel', $social->deleteComment((int) $liste[1]['id'], $id6, $staff, true));

        $id7 = $service->create($auteur, $champs);
        $service->fill($id7, $publie, $staff);
        $test->assert('pas de nouveau vote sur une demande remplie', $social->toggleVote($id7, $autre) === null);

        // --- Torrent déposé pour répondre à une demande ----------------------
        $solde0 = $solde($autre);
        $id8 = $service->create($auteur, ['bounty' => 100] + $champs);
        $pose = $poser($autre, 'pending');
        $torrents[] = $pose;
        $connection->execute('UPDATE `torrents` SET `request_id` = :r WHERE `id` = :t', ['r' => $id8, 't' => $pose]);
        $service->fulfillFromTorrent($pose, $staff);
        $test->same('un torrent en attente ne remplit rien', 'open', $service->detail($id8)['status'] ?? null);
        $connection->execute("UPDATE `torrents` SET `status` = 'active' WHERE `id` = :t", ['t' => $pose]);

        $test->same('sans fiche TMDB, correspondance inconnue', null, $service->matches($id8, $pose));
        $service->fulfillFromTorrent($pose, $staff);
        $test->same('sans fiche comparable, la demande reste ouverte', 'open', $service->detail($id8)['status'] ?? null);

        $connection->execute("UPDATE `content_requests` SET `tmdb_id` = 603, `tmdb_type` = 'movie' WHERE `id` = :r", ['r' => $id8]);
        $connection->execute("UPDATE `torrents` SET `tmdb_id` = 604, `tmdb_type` = 'movie' WHERE `id` = :t", ['t' => $pose]);
        $test->same('autre fiche : pas de correspondance', false, $service->matches($id8, $pose));
        $service->fulfillFromTorrent($pose, $staff);
        $test->same('autre fiche, la demande reste ouverte', 'open', $service->detail($id8)['status'] ?? null);
        $test->same('le staff voit le torrent proposé', 1, count($service->proposals($id8)));

        $connection->execute("UPDATE `torrents` SET `tmdb_id` = 603 WHERE `id` = :t", ['t' => $pose]);
        $test->same('même fiche : correspondance', true, $service->matches($id8, $pose));
        $service->fulfillFromTorrent($pose, $staff);
        $test->same('même fiche : la demande est remplie', 'filled', $service->detail($id8)['status'] ?? null);
        $test->same('le lien est posé', $pose, (int) ($service->detail($id8)['torrent_id'] ?? 0));
        $test->same('la prime va à l\'uploader', $solde0 + 100.0, $solde($autre));
        $service->fulfillFromTorrent($pose, $staff);
        $test->same('rejouer ne paie pas deux fois', $solde0 + 100.0, $solde($autre));
        $test->assert('la demande remplie n\'est plus proposée', !$service->isOpen($id8));
        $test->assert('une demande ouverte est proposée', $service->isOpen($id6));

        // Retrait après remplissage : la prime a déjà été versée, rien n'est rendu.
        $crediter($auteur, 1000.0);
        $id9 = $service->create($auteur, ['bounty' => 100] + $champs);
        $soldeAuteur = $solde($auteur);
        $service->fill($id9, $publie, $staff);
        $test->assert('une demande remplie se supprime', $service->cancel($id9, true));
        $test->same('aucun remboursement après versement', $soldeAuteur, $solde($auteur));
        $test->assert('demande inconnue : rien à retirer', !$service->cancel(999999999, true));

        $test->same(
            'bornes cohérentes',
            true,
            RequestBountyService::MIN < RequestBountyService::MAX,
        );
    } finally {
        foreach ($torrents as $torrent) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $torrent]);
        }
        foreach ([$auteur, $staff, $autre] as $compte) {
            $connection->execute('DELETE FROM `bonus_events` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `notifications` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `content_requests` WHERE `user_id` = :id', ['id' => $compte]);
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $compte]);
        }
    }
};
