<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;

/**
 * Sélecteur de catégories de l'accueil : cochée = visible, décochée = masquée.
 */
return static function (TestRunner $test): void {
    $test->suite('Accueil : sélecteur de catégories');

    $view = new View(dirname(__DIR__, 2) . '/views');
    $view->share('csrfToken', '');

    $categories = [
        ['id' => 1, 'name' => 'Films'],
        ['id' => 2, 'name' => 'Livres'],
        ['id' => 3, 'name' => 'Séries <b>'],
    ];
    $rendu = static fn (array $masquees): string => $view->render('partials.home-categories', [
        'categories' => $categories,
        'hiddenCategoryIds' => $masquees,
    ]);

    $rien = $rendu([]);
    $test->assert('rien de masqué : trois cases cochées', substr_count($rien, 'checked') === 3);
    $test->assert('rien de masqué : pas de compteur', !str_contains($rien, 'masquée'));

    $un = $rendu([2]);
    $test->assert('une masquée : deux cases cochées', substr_count($un, 'checked') === 2);
    $test->assert('une masquée : compteur au singulier', str_contains($un, '(1 masquée)'));
    $test->assert('la case de Livres n’est pas cochée', (bool) preg_match('/value="2"\s*>/', $un));

    $deux = $rendu([1, 3]);
    $test->assert('deux masquées : compteur au pluriel', str_contains($deux, '(2 masquées)'));
    $test->assert('nom échappé', str_contains($deux, 'Séries &lt;b&gt;') && !str_contains($deux, '<b>'));
    $test->assert('bouton Appliquer présent', str_contains($deux, 'data-home-categories-apply'));
};
