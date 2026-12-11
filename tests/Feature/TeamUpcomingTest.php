<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Community\TeamUpcomingService;

/**
 * Sorties annoncées par une team : lues par tous, écrites par la team seule,
 * et oubliées quand elles ont trop vieilli.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);
    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT COUNT(*) FROM `team_upcoming`');
    } catch (DatabaseException) {
        $test->suite('Sorties annoncées par une team (ignorée — base absente)');

        return;
    }

    $test->suite('Sorties annoncées par une team');
    $hash = $container->make(Hash::class);
    $service = $container->make(TeamUpcomingService::class);

    $creerMembre = static function () use ($connection, $hash): int {
        $nom = 'up_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`, `passkey`, `primary_role_id`)
             VALUES (:u, :c, :p, :s, :k, (SELECT `id` FROM `roles` WHERE `name` = \'member\'))',
            [
                'u' => $nom, 'c' => UserRepository::canonicalize($nom),
                'p' => $hash->make('Une phrase de passe 42'), 's' => $hash->make('inutilise'),
                'k' => bin2hex(random_bytes(32)),
            ],
        );

        return (int) $connection->scalar('SELECT `id` FROM `users` WHERE `username` = :u', ['u' => $nom]);
    };

    $membre = $creerMembre();
    $etranger = $creerMembre();

    $slug = 'team-' . bin2hex(random_bytes(4));
    $connection->execute(
        'INSERT INTO `teams` (`name`, `slug`, `created_by`) VALUES (:n, :s, :c)',
        ['n' => 'Team ' . $slug, 's' => $slug, 'c' => $membre],
    );
    $teamId = (int) $connection->scalar('SELECT `id` FROM `teams` WHERE `slug` = :s', ['s' => $slug]);
    $connection->execute(
        'INSERT INTO `team_members` (`team_id`, `user_id`, `role`) VALUES (:t, :u, \'leader\')',
        ['t' => $teamId, 'u' => $membre],
    );

    // Écriture réservée à la team : l'annonce engage un travail que seuls
    // ses membres peuvent tenir.
    $refuse = false;

    try {
        $service->add($slug, $etranger, 'Sortie pirate', null, null);
    } catch (ForbiddenException) {
        $refuse = true;
    }

    $test->assert('un non-membre ne peut pas annoncer', $refuse);
    $test->same('rien n\'a été écrit', 0, count($service->forTeam($teamId)));

    $service->add($slug, $membre, 'Une série intégrale', 'VFF + VOSTFR', null);
    $annonces = $service->forTeam($teamId);
    $test->same('la team peut annoncer', 1, count($annonces));
    $test->same('titre conservé', 'Une série intégrale', $annonces[0]['title']);
    $test->same('précision conservée', 'VFF + VOSTFR', $annonces[0]['note']);

    // Une annonce trop vieille disparaît d'elle-même : une promesse de l'an
    // dernier vaut moins que pas d'annonce.
    $connection->execute(
        'UPDATE `team_upcoming` SET `created_at` = DATE_SUB(NOW(), INTERVAL 120 DAY) WHERE `team_id` = :t',
        ['t' => $teamId],
    );
    $test->same('annonce sans date oubliée après deux mois', 0, count($service->forTeam($teamId)));

    // Avec une date, elle reste un moment après l'échéance : une sortie glisse.
    $connection->execute(
        'UPDATE `team_upcoming` SET `planned_for` = DATE_SUB(CURDATE(), INTERVAL 3 DAY) WHERE `team_id` = :t',
        ['t' => $teamId],
    );
    $test->same('date tout juste dépassée : encore visible', 1, count($service->forTeam($teamId)));

    $connection->execute(
        'UPDATE `team_upcoming` SET `planned_for` = DATE_SUB(CURDATE(), INTERVAL 40 DAY) WHERE `team_id` = :t',
        ['t' => $teamId],
    );
    $test->same('date très dépassée : oubliée', 0, count($service->forTeam($teamId)));

    // Retrait : par la team, et seulement sur ses propres annonces.
    $id = (int) $connection->scalar('SELECT `id` FROM `team_upcoming` WHERE `team_id` = :t', ['t' => $teamId]);
    $refuse = false;

    try {
        $service->remove($slug, $etranger, $id);
    } catch (ForbiddenException) {
        $refuse = true;
    }

    $test->assert('un non-membre ne peut pas retirer', $refuse);
    $test->same('la team retire la sienne', true, $service->remove($slug, $membre, $id));
    $test->same('une annonce déjà retirée ne l\'est pas deux fois', false, $service->remove($slug, $membre, $id));

    $connection->execute('DELETE FROM `teams` WHERE `id` = :t', ['t' => $teamId]);
    $connection->execute('DELETE FROM `users` WHERE `id` IN (:a, :b)', ['a' => $membre, 'b' => $etranger]);
};
