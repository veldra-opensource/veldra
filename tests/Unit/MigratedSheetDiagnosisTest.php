<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\MigratedSheetDiagnosis;

/**
 * Diagnostic des fiches reprises : ce qui se contredit, avec son niveau de confiance.
 */
return static function (TestRunner $test): void {
    $test->suite('Diagnostic des fiches reprises');

    $ligne = static fn (array $valeurs, string $description, string $statut = 'a_verifier', ?string $raison = null, string $mesure = '', string $categorie = 'series', string $dimensions = ''): array => [
        'category' => $categorie,
        'title' => 'Titre',
        'status' => $statut,
        'reason' => $raison,
        'nfo' => $mesure,
        'values' => $valeurs,
        'description' => $description,
        'dimensions' => $dimensions,
    ];
    $constats = static fn (array $row): array => array_map(static fn (array $f): string => $f['type'] . ':' . $f['from'] . '>' . $f['to'] . ':' . $f['confidence'], MigratedSheetDiagnosis::findings($row));

    $test->same(
        'source « dvd » non nommable, description WEBRip : à confirmer',
        ['source:dvd>webrip:à confirmer'],
        $constats($ligne(['resolution' => ['sd'], 'source' => ['dvd']], "Source : WEBRip\nQualite : DVDRip (480p)\n")),
    );
    $test->same(
        'fiche SD et description 480p : d\'accord',
        [],
        $constats($ligne(['resolution' => ['sd'], 'source' => ['webrip']], "Source : WEBRip\nQualite : DVDRip (480p)\n", 'a_corriger')),
    );
    $test->same(
        'fiche 576p, description 480p : à confirmer',
        ['résolution:576p>480p:à confirmer'],
        $constats($ligne(['resolution' => ['576p'], 'source' => ['webrip']], "Source : WEBRip\nQualite : DVDRip (480p)\n", 'a_corriger')),
    );
    $test->same(
        'MediaInfo contre la fiche : sûr',
        ['résolution:1080p>720p:sûr'],
        $constats($ligne(['resolution' => ['1080p'], 'source' => ['web-dl']], '', 'a_verifier', 'x', '720p', 'series', '1280x720')),
    );
    $test->same(
        'fiche sans résolution, description 720p HD : probable',
        ['résolution:>720p:probable'],
        $constats($ligne(['source' => ['bluray']], "Qualite : 720p HD\n")),
    );
    $test->same(
        'fiche sans source, description WEB-DL : probable',
        ['source:>web-dl:probable'],
        $constats($ligne(['resolution' => ['1080p']], "Source : WEB-DL\n")),
    );
    $test->same(
        'film sans année, « Première » dans la description : probable',
        ['année:>2021:probable'],
        $constats($ligne(['resolution' => ['720p'], 'source' => ['webrip']], "Premiere : 2021\nSource : WEBRip\n", 'a_verifier', 'forme du titre non reconnue', '', 'films')),
    );
    $test->same(
        'film sans année ni « Première » : à la main',
        ['année:>:à la main'],
        $constats($ligne(['resolution' => ['720p'], 'source' => ['webrip']], "Source : WEBRip\n", 'a_verifier', 'forme du titre non reconnue', '', 'films')),
    );
    $test->same(
        'rien d\'exploitable : à la main avec la raison',
        ['titre:Titre>:à la main'],
        $constats($ligne(['resolution' => ['1080p'], 'source' => ['webrip']], '', 'a_verifier', 'catégorie non reprise')),
    );
    $test->same(
        'fiche conforme à la description : aucun constat',
        [],
        $constats($ligne(['resolution' => ['1080p'], 'source' => ['bluray']], "Source : BluRay\nQualite : 1080p Full HD\n", 'a_corriger')),
    );
};
