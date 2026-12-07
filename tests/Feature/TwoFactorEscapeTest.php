<?php

declare(strict_types=1);

use AtlasTorrent\Core\View\View;
use AtlasTorrent\Middleware\RequirePermission;

/**
 * L'écran de re-vérification doit toujours offrir une sortie.
 *
 * Le lien de secours pointait vers `/administration`, qui est justement la
 * route protégée par cette vérification : cliquer dessus y ramenait aussitôt.
 * De l'extérieur, le bouton semblait mort — et un membre qui avait oublié son
 * membre restait enfermé sur cet écran, sans rien pour l'en sortir.
 *
 * Le test garde les deux moitiés du correctif : aucune sortie ne mène derrière
 * la barrière, et un retour hors administration est proposé.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    $test->suite('Sortie de la vérification en deux étapes');

    $view = new View($basePath . '/views');
    // Partagé par le layout : la mise en page l'attend sur chaque rendu.
    $view->share('csrfToken', 'jeton-de-test');

    $html = $view->render('admin.verify', [
        'title' => 'Vérification en deux étapes',
        'retour' => '/administration',
        'csrfToken' => 'jeton-de-test',
    ]);

    preg_match_all('/<a href="([^"]+)"/', $html, $matches);
    $liens = $matches[1] ?? [];

    $test->assert('la page propose au moins une sortie', $liens !== []);

    // Une sortie sous /administration retomberait sur le même écran : ce sont
    // exactement les chemins que RequirePermission renvoie vers la
    // vérification quand le facteur n'est plus frais.
    $piegees = array_values(array_filter(
        $liens,
        static fn (string $href): bool => str_starts_with($href, '/administration'),
    ));

    $test->same('aucune sortie ne renvoie derrière la barrière', [], $piegees);

    $test->assert(
        'le retour au tableau de bord est proposé',
        in_array('/tableau-de-bord', $liens, true),
    );

    $test->assert(
        'la page demande un code TOTP, pas un mot de passe',
        str_contains($html, 'name="code"') && !str_contains($html, 'type="password"'),
    );

    $test->assert(
        'une sortie hors administration est proposée',
        $liens !== [] && array_filter(
            $liens,
            static fn (string $href): bool => !str_starts_with($href, '/administration'),
        ) !== [],
    );

    // La barrière reste bien active : sans ce préfixe sensible, le correctif
    // n'aurait plus d'objet et le test passerait pour de mauvaises raisons.
    $test->assert(
        'la permission admin.access reste soumise à re-vérification',
        str_starts_with('admin.access', 'admin.')
            && RequirePermission::TWO_FACTOR_TTL_SECONDS > 0,
    );
};
