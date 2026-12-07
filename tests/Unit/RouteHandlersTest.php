<?php

declare(strict_types=1);

/**
 * Chaque route doit pointer vers une méthode qui existe.
 *
 * Une méthode supprimée par erreur ne se voit qu'à l'ouverture de la page
 * (erreur 500) ; ce test la fait échouer en CI.
 */
return static function (TestRunner $test): void {
    $test->suite('Routes → méthodes de contrôleur');

    $base = dirname(__DIR__, 2);
    $manquants = [];
    $total = 0;

    foreach (['routes/web.php', 'routes/api.php'] as $fichier) {
        $code = (string) file_get_contents($base . '/' . $fichier);

        $imports = [];
        preg_match_all('/^use\s+([\w\\\\]+?)(?:\s+as\s+(\w+))?;/m', $code, $m, PREG_SET_ORDER);
        foreach ($m as $u) {
            $court = $u[2] ?? substr(strrchr('\\' . $u[1], '\\'), 1);
            $imports[$court] = $u[1];
        }

        preg_match_all('/\[\s*(\w+)::class\s*,\s*\'(\w+)\'\s*\]/', $code, $routes, PREG_SET_ORDER);
        foreach ($routes as $r) {
            $total++;
            $classe = $imports[$r[1]] ?? $r[1];
            if (!class_exists($classe) || !method_exists($classe, $r[2])) {
                $manquants[] = $fichier . ' : ' . $r[1] . '::' . $r[2];
            }
        }
    }

    $test->same('des routes ont été analysées', true, $total > 100);
    $test->same('aucune route sans méthode : ' . implode(', ', $manquants), [], $manquants);
};
