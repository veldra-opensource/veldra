<?php

declare(strict_types=1);

use AtlasTorrent\Support\TitleWords;

/**
 * Recherche par mots dans un titre de release.
 */
return static function (TestRunner $test): void {
    $test->suite('Recherche par mots (titres)');

    $test->same("l'apostrophe et les espaces séparent", ['est', 'la', 'famille'], TitleWords::of("c'est la famille"));
    $test->same('les points séparent aussi', ['Est', 'La', 'Famille', 'S08E01'], TitleWords::of('C.Est.La.Famille.S08E01'));
    $test->same('un mot seul', ['famille'], TitleWords::of('famille'));
    $test->same('lettres isolées seules : conservées', ['c', 'd'], TitleWords::of('c d'));
    $test->same('accents conservés', ['Scénario'], TitleWords::of('Scénario'));
    $test->same('rien de cherchable', [], TitleWords::of("' % _ ."));
    $test->same('au plus huit mots', 8, count(TitleWords::of('un deux trois quatre cinq six sept huit neuf dix')));

    [$conditions, $bindings] = TitleWords::conditions('t.`title`', "c'est la famille");

    $test->same('une condition par mot', 3, count($conditions));
    $test->same('motif LIKE du premier mot', '%est%', $bindings['word0']);
    $test->same('aucune condition sans mot', [[], []], TitleWords::conditions('t.`title`', '%%'));
};
