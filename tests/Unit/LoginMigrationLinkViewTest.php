<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;

/**
 * Page de connexion : le lien « Migrer mon ancien compte » n'apparaît que
 * quand une adresse de migration valide est configurée.
 */
return static function (TestRunner $test): void {
    $test->suite('Connexion : lien de migration');

    $view = new View(dirname(__DIR__, 2) . '/views');
    $view->share('csrfToken', 'jeton');

    $avec = $view->render('auth.login', ['migrationUrl' => 'https://migration.example.org/migration']);
    $sans = $view->render('auth.login', ['migrationUrl' => '']);
    $absent = $view->render('auth.login', []);

    $test->assert('lien affiché avec son adresse', str_contains($avec, 'href="https://migration.example.org/migration"'));
    $test->assert('libellé du lien', str_contains($avec, 'Migrer mon ancien compte'));
    $test->assert('lien sans fuite de référent', str_contains($avec, 'rel="noopener noreferrer"'));
    $test->assert('pas de lien sans adresse', !str_contains($sans, 'Migrer mon ancien compte'));
    $test->assert('pas de lien si la variable manque', !str_contains($absent, 'Migrer mon ancien compte'));
    $test->assert('le formulaire de connexion reste en place', str_contains($avec, 'action="/connexion"'));
};
