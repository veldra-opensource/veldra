<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;

/**
 * Page Hit & Run du membre : une obligation dont l'échéance est passée mais pas
 * encore évaluée ne doit plus annoncer un temps de seed « inatteignable ».
 */
return static function (TestRunner $test): void {
    $test->suite('Hit & Run : échéance dépassée, avant évaluation');

    $view = new View(dirname(__DIR__, 2) . '/views');
    $view->share('csrfToken', '');

    $ligne = static fn (string $echeance, bool $attente = false): array => [
        'awaiting_download' => $attente,
        'id' => 1,
        'torrent_id' => 5,
        'torrent_title' => 'Un.Film.2026',
        'torrent_size' => 1000000,
        'status' => 'pending',
        'seedtime_required_seconds' => 259200,
        'seedtime_current_seconds' => 0,
        'deadline_at' => $echeance,
        'grace_extended_at' => null,
        'sanction_level' => 0,
        'sanctioned_at' => null,
        'sanction_label' => '',
    ];

    $page = static fn (string $echeance, bool $attente = false): string => $view->render('settings.hit-and-run', [
        'data' => ['items' => [$ligne($echeance, $attente)], 'stats' => ['expired' => 0], 'total' => 1, 'pages' => 1],
        'page' => 1,
        'scope' => 'all',
        'requiredHours' => 72,
        'graceDays' => 7,
        'restrictionLevel' => 0,
        'restrictionSteps' => [4 => 1],
        'decayDays' => 30,
        'restrictionLevels' => [0 => 'Aucune', 1 => 'Niveau 1'],
        'restrictionDetails' => [],
        'schedule' => ['staff' => false, 'pending' => false, 'next_at' => null, 'next_level' => null, 'normal_at' => null],
        'displayPreferences' => ['chatSize' => 'max'],
    ]);

    $echue = $page(date('Y-m-d H:i:s', time() - 3600));
    $test->assert('échue : vérification annoncée', str_contains($echue, 'vérification au prochain passage'));
    $test->assert('échue : plus de « Reste … de seed »', !str_contains($echue, 'de seed</span>') && !str_contains($echue, 'Reste '));
    $test->assert('échue : plus de « Plus atteignable »', !str_contains($echue, 'Plus atteignable'));

    $encore = $page(date('Y-m-d H:i:s', time() + 86400 * 2));
    $test->assert('non échue : le reste de seed s’affiche', str_contains($encore, 'Reste 3 j de seed') || str_contains($encore, 'Reste '));
    $test->assert('non échue : pas de mention de vérification', !str_contains($encore, 'vérification au prochain passage'));

    $attente = $page(date('Y-m-d H:i:s', time() + 86400 * 2), true);
    $test->assert('rien téléchargé : attente annoncée', str_contains($attente, 'Rien téléchargé pour l'));
    $test->assert('rien téléchargé : plus de « Reste … de seed »', !str_contains($attente, 'Reste '));
    $test->assert('rien téléchargé : statut En attente', str_contains($attente, 'En attente'));
    $test->assert('rien téléchargé : pas « En cours »', !str_contains($attente, '>En cours<'));

    $attenteEchue = $page(date('Y-m-d H:i:s', time() - 3600), true);
    $test->assert('attente et échue : pas d’alarme', !str_contains($attenteEchue, 'Plus atteignable') && !str_contains($attenteEchue, 'vérification au prochain passage'));
};
