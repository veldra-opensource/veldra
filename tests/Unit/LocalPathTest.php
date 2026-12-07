<?php

declare(strict_types=1);

use AtlasTorrent\Support\LocalPath;

/**
 * Destinations de retour : jamais hors du site.
 */
return static function (TestRunner $test): void {
    $test->suite('Chemin de retour local');

    $test->same('chemin du site accepté', '/administration', LocalPath::sanitize('/administration', '/'));
    $test->same('chemin avec requête accepté', '/forum?page=2', LocalPath::sanitize('/forum?page=2', '/'));
    $test->same('vide → repli', '/', LocalPath::sanitize('', '/'));
    $test->same('URL absolue refusée', '/', LocalPath::sanitize('https://evil.tld/x', '/'));
    $test->same('// refusé', '/', LocalPath::sanitize('//evil.tld', '/'));
    $test->same('/\\ refusé (traité comme //)', '/', LocalPath::sanitize('/\\evil.tld', '/'));
    $test->same('antislash au milieu refusé', '/', LocalPath::sanitize('/a\\b', '/'));
    $test->same('tabulation refusée', '/', LocalPath::sanitize("/\t/evil.tld", '/'));
    $test->same('retour à la ligne refusé', '/', LocalPath::sanitize("/ok\r\nLocation: https://evil.tld", '/'));
    $test->same('schéma dans le chemin refusé', '/', LocalPath::sanitize('/redirect?u=https://evil.tld', '/'));
    $test->same('relatif refusé', '/', LocalPath::sanitize('evil.tld', '/'));
    $test->same('longueur bornée', 255, strlen(LocalPath::sanitize('/' . str_repeat('a', 400), '/')));
};
