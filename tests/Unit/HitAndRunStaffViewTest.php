<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;

/**
 * Vues Hit & Run du staff : encart du profil (historique) et page de
 * modération (filtre membre, seed réalisé sur les infractions).
 */
return static function (TestRunner $test): void {
    $test->suite('Hit & Run staff : vues');

    $view = new View(dirname(__DIR__, 2) . '/views');
    $view->share('csrfToken', 'jeton');

    $ligne = static fn (string $statut, int $niveau): array => [
        'id' => 1,
        'user_id' => 9,
        'user_name' => 'Membre',
        'torrent_id' => 5,
        'torrent_title' => 'Un.Film.2026',
        'torrent_size' => 1000000,
        'status' => $statut,
        'seedtime_required_seconds' => 259200,
        'deadline_at' => '2026-12-20 10:00:00',
        'grace_extended_at' => null,
        'sanction_level' => $niveau,
        'sanctioned_at' => $niveau > 0 ? '2026-12-20 10:05:00' : null,
        'sanction_label' => $niveau > 0 ? 'Restriction' : '',
    ];

    $user = new class {
        public int $id = 9;
        public string $username = 'Le Membre';
    };

    $encart = $view->render('profile.hit-and-run-staff', [
        'user' => $user,
        'hrHistory' => [
            'items' => [$ligne('expired', 4), $ligne('pending', 0)],
            'stats' => ['pending' => 1, 'cleared' => 0, 'expired' => 1, 'waived' => 0, 'cancelled' => 0],
            'total' => 2,
        ],
    ]);
    $test->assert('profil : le torrent est cité', str_contains($encart, 'Un.Film.2026'));
    $test->assert('profil : la sanction est affichée', str_contains($encart, 'Restriction'));
    $test->assert('profil : le compte d\'infractions est affiché', str_contains($encart, '1 infraction(s)'));
    $test->assert('profil : le lien filtre sur le membre, pseudo encodé', str_contains($encart, 'membre=Le%20Membre'));

    $vide = $view->render('profile.hit-and-run-staff', [
        'user' => $user,
        'hrHistory' => ['items' => [], 'stats' => ['pending' => 0, 'cleared' => 0, 'expired' => 0, 'waived' => 0, 'cancelled' => 0], 'total' => 0],
    ]);
    $test->assert('profil : message quand le membre n\'a aucun H&R', str_contains($vide, 'Aucun Hit'));

    $page = static fn (string $membre, array $items): string => $view->render('staff.hit-runs.index', [
        'data' => ['items' => $items, 'total' => count($items), 'pages' => 1],
        'statut' => 'expired',
        'membre' => $membre,
        'statuts' => ['pending', 'cleared', 'expired', 'waived', 'cancelled'],
        'page' => 1,
        'displayPreferences' => ['chatSize' => 'max'],
    ]);

    $infraction = $ligne('expired', 4);
    $infraction['seedtime_done_seconds'] = 7200;
    $html = $page('<b>x</b>', [$infraction]);
    $test->assert('staff : le champ membre est échappé', !str_contains($html, '<b>x</b>') && str_contains($html, '&lt;b&gt;x&lt;/b&gt;'));
    $test->assert('staff : le filtre membre est conservé dans les onglets', str_contains($html, 'statut=tous&amp;membre='));
    $test->assert('staff : le seed réalisé d\'une infraction est affiché', str_contains($html, 'seedé'));
    $test->assert('staff : lien pour revenir à tous les membres', str_contains($html, 'Tous les membres'));

    $sans = $page('', [$infraction]);
    $test->assert('staff : sans filtre, pas de lien « tous les membres »', !str_contains($sans, 'Tous les membres'));
};
