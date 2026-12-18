<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\PreferenceService;

/**
 * Petite pochette des cartes du catalogue et réglage qui la masque.
 */
return static function (TestRunner $test): void {
    $test->suite('Pochette dans la liste');

    $view = new View(dirname(__DIR__, 2) . '/views');
    $view->share('csrfToken', '');

    $torrent = static fn (?string $image): array => [
        'id' => 7,
        'title' => 'Child\'s.Play.3.1991.MULTi.VFF.1080p',
        'preview_filename' => $image,
        'poster_filename' => $image,
        'created_at' => '2026-12-18 14:40:00',
        'team_name' => null,
        'team_slug' => null,
        'team_color' => null,
        'uploader_name' => 'sect0r',
        'uploader_retired_at' => null,
        'show_uploader' => 1,
        'is_exclusive' => 0,
        'category_parent_name' => 'Films',
        'category_name' => 'Films',
        'size_bytes' => 1024,
        'file_count' => 1,
        'attribute_labels' => [],
        'seeders' => 1,
        'leechers' => 0,
        'times_completed' => 0,
        'has_nfo' => 0,
    ];
    $rendre = static fn (?string $image, string $mode) => $view->include('partials.torrent-item', [
        'torrent' => $torrent($image),
        'mode' => $mode,
    ]);

    $avec = $rendre('abc.webp', 'cartes');
    $test->assert('cartes : pochette cliquable', str_contains($avec, 'class="torrent__poster"') && str_contains($avec, 'data-cover-open'));
    $test->assert('cartes : image de la capture', str_contains($avec, 'src="/captures/abc.webp"'));
    $test->assert('cartes : pochette décrite pour les lecteurs d’écran', str_contains($avec, 'aria-label="Agrandir la pochette de'));
    $test->assert('cartes : la carte passe en grille à pochette', str_contains($avec, 'torrent--poster'));

    $sans = $rendre(null, 'cartes');
    $test->assert('cartes sans image : cadre en pointillés', str_contains($sans, 'torrent__poster--empty'));
    $test->assert('cartes sans image : catégorie rappelée', str_contains($sans, 'torrent__poster-label">Films<'));
    $test->assert('cartes sans image : rien à agrandir', !str_contains($sans, 'data-cover-open'));

    // Une capture en largeur n'est pas une pochette : seul poster_filename compte.
    $capture = $view->include('partials.torrent-item', [
        'torrent' => ['preview_filename' => 'scene.webp', 'poster_filename' => null] + $torrent('scene.webp'),
        'mode' => 'cartes',
    ]);
    $test->assert('cartes : une capture en largeur ne sert pas de pochette', str_contains($capture, 'torrent__poster--empty') && !str_contains($capture, 'data-cover-open'));
    $test->assert('cartes : le survol garde la capture', str_contains($capture, 'data-preview-url="/captures/scene.webp"'));

    $test->assert('liste : inchangée', !str_contains($rendre('abc.webp', 'liste'), 'torrent__poster'));
    $test->assert('galerie : inchangée', !str_contains($rendre('abc.webp', 'galerie'), 'torrent__poster'));

    // Le réglage pose un attribut sur la racine ; absent, la pochette s'affiche.
    $page = static fn (array $prefs): string => $view->render('errors.generic', [
        'title' => 'Accueil',
        'status' => 404,
        'message' => 'Page introuvable.',
        'trace' => null,
        'displayPreferences' => $prefs,
    ]);
    $test->assert('réglage absent : pochette masquée (affichage d’origine)', str_contains($page(['chatSize' => 'max']), 'data-no-list-covers'));
    $test->assert('réglage désactivé : attribut posé', str_contains($page(['chatSize' => 'max', 'listCovers' => false]), 'data-no-list-covers'));
    $test->assert('réglage activé : pas d’attribut', !str_contains($page(['chatSize' => 'max', 'listCovers' => true]), 'data-no-list-covers'));
    $test->assert('la fenêtre d’agrandissement est dans la page', str_contains($page(['chatSize' => 'max']), 'data-cover-viewer'));

    $catalogue = (new ReflectionClassConstant(PreferenceService::class, 'CATALOG'))->getValue();
    $test->same('par défaut, les pochettes sont masquées', '0', $catalogue['display.list_covers']['default']);
    $test->same('le réglage est un interrupteur', 'bool', $catalogue['display.list_covers']['type']);
};
