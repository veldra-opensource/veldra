<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\MigratedTitleCatchUp;

/**
 * Rattrapage des titres des fiches reprises : conforme, à corriger, à vérifier.
 */
return static function (TestRunner $test): void {
    $test->suite('Rattrapage des titres : états');

    $fiche = ['resolution' => ['1080p'], 'source' => ['web-dl'], 'langue-audio' => ['vff-france']];
    $etat = static fn (string $titre, string $categorie, array $groupes, ?string $mesure = null, array $fichiers = []): array => MigratedTitleCatchUp::classify($titre, $categorie, $groupes, $mesure, $fichiers);

    $test->same('déjà à la convention : conforme', ['status' => 'conforme', 'proposed' => null, 'reason' => null], $etat('Brassic.S03.VFF.1080p.WEB-DL', 'series', $fiche));
    $test->same('film déjà à la convention : conforme', 'conforme', $etat('Heat.1995.1080p.BluRay', 'films', $fiche)['status']);
    $test->same('titre à espaces : pas conforme', 'a_corriger', $etat('Brassic Saison 3', 'series', $fiche)['status']);
    $test->same('série : titre proposé', 'Brassic.S03.VFF.1080p.WEB-DL', $etat('Brassic Saison 3', 'series', $fiche)['proposed']);
    $test->same('film : titre proposé', 'Heat.1995.VFF.1080p.WEB-DL', $etat('Heat (1995)', 'films', $fiche)['proposed']);

    $test->suite('Rattrapage des titres : à vérifier');

    $sansResolution = $etat('Brassic Saison 3', 'series', ['source' => ['web-dl']], null, ['Brassic.S03E01.720p.mkv', 'Brassic.S03E02.720p.mkv']);
    $test->same('résolution absente de la fiche : à vérifier', 'a_verifier', $sansResolution['status']);
    $test->same('la raison cite les fichiers', 'résolution de la fiche vide (fichiers : 720p)', $sansResolution['reason']);
    $test->same('aucun titre proposé dans ce cas', null, $sansResolution['proposed']);

    $autreResolution = $etat('Brassic Saison 3', 'series', $fiche, null, ['Brassic.S03E01.720p.mkv']);
    $test->same('fichiers en 720p, fiche en 1080p : à vérifier', 'noms de fichiers : 720p ; fiche : 1080p', $autreResolution['reason']);
    $test->same('4K des fichiers lu comme 2160p', 'a_corriger', $etat('Dark Saison 2', 'series', ['resolution' => ['4k-2160p']], null, ['Dark.S02E01.4K.mkv'])['status']);

    $autreSaison = $etat('Brassic Saison 3', 'series', $fiche, null, ['Brassic.S02E01.1080p.mkv', 'Brassic.S02E02.1080p.mkv']);
    $test->same('fichiers de la saison 2 pour un titre « Saison 3 »', 'noms de fichiers : saison 2 ; titre : saison 3', $autreSaison['reason']);
    $test->same('fichiers de la bonne saison : corrigé', 'a_corriger', $etat('Brassic Saison 3', 'series', $fiche, null, ['Brassic.S03E01.1080p.mkv'])['status']);

    $autreAnnee = $etat('Heat (1995)', 'films', $fiche, null, ['Heat.1996.1080p.mkv']);
    $test->same('fichiers d\'une autre année : à vérifier', 'noms de fichiers : année 1996 ; titre : 1995', $autreAnnee['reason']);
    $test->same('1920x1080 n\'est pas une année', 'a_corriger', $etat('Heat (1995)', 'films', $fiche, null, ['Heat 1920x1080.mkv'])['status']);
    $test->same('année du titre retrouvée dans les fichiers : corrigé', 'a_corriger', $etat('Heat (1995)', 'films', $fiche, null, ['Heat.1995.1080p.mkv'])['status']);

    $test->same('NFO contradictoire : à vérifier avec la raison', 'résolution du NFO (720p) différente de la fiche (1080p)', $etat('Heat (1995)', 'films', $fiche, '720p')['reason']);
    $test->same('forme inconnue : à vérifier', 'forme du titre non reconnue', $etat('Kaamelott Premier volet', 'series', $fiche)['reason']);
    $test->same('titre vide : à vérifier', 'a_verifier', $etat('', 'series', $fiche)['status']);

    $test->suite('Rattrapage des titres : fiches en SD');

    $sd = ['resolution' => ['sd'], 'source' => ['dvdrip'], 'langue-audio' => ['vff-france']];

    $test->same('série SD : titre proposé', 'Brassic.S03.VFF.DVDRip', $etat('Brassic Saison 3', 'series', $sd)['proposed']);
    $test->same('SD : des fichiers en 720p contredisent la fiche', 'noms de fichiers : 720p ; fiche : SD', $etat('Brassic Saison 3', 'series', $sd, null, ['Brassic.S03E01.720p.mkv'])['reason']);
    $test->same('SD sans source : à vérifier', 'a_verifier', $etat('Brassic Saison 3', 'series', ['resolution' => ['sd']])['status']);
    $test->same('titre SD déjà à la convention : conforme', 'conforme', $etat('Brassic.S03.VFF.DVDRip', 'series', $sd)['status']);

    $test->suite('Rattrapage des titres : conformité');

    $test->same('points, résolution et saison : conforme', true, MigratedTitleCatchUp::isConventional('Brassic.S03.720p'));
    $test->same('points, résolution et année : conforme', true, MigratedTitleCatchUp::isConventional('Heat.1995.1080p'));
    $annote = $etat('A.Story.of.Derry.2026.MULTi.VFF.1080p.WEB (non précisé) (auto, nom).H265-FRQC', 'films', $fiche);
    $test->same('annotations automatiques : titre proposé sans elles', ['a_corriger', 'A.Story.of.Derry.2026.MULTi.VFF.1080p.WEB.H265-FRQC'], [$annote['status'], $annote['proposed']]);
    $test->same('annotation (auto, pack) retirée aussi', 'Alvin.2007.MULTi.1080p.BluRay.REMUX', $etat('Alvin.2007.MULTi.1080p.BluRay.REMUX (auto, pack)', 'films', $fiche)['proposed']);
    $sansFiche = $etat('Baghead (2023) 2160p', 'films', []);
    $test->same('année entre parenthèses : plus de parenthèse dans le titre proposé', ['a_corriger', 'Baghead.2023.2160p'], [$sansFiche['status'], $sansFiche['proposed']]);
    $test->same('titre à plusieurs mots', 'American.Nightmare.5.Sans.Limites.2021.2160p', $etat('American Nightmare 5 Sans Limites (2021) 2160p', 'films', [])['proposed']);
    $test->same('INTEGRALE tient lieu de saison', true, MigratedTitleCatchUp::isConventional('Heroes.INTEGRALE.MULTi.1080p.BluRay.x265'));
    $test->same('INTEGRALE sans résolution ni source : pas conforme', false, MigratedTitleCatchUp::isConventional('Heroes.INTEGRALE.MULTi'));
    $test->same('avec un espace : pas conforme', false, MigratedTitleCatchUp::isConventional('Heat.1995.1080p BluRay'));
    $test->same('sans résolution ni source : pas conforme', false, MigratedTitleCatchUp::isConventional('Brassic.S03'));
    $test->same('SD : la source tient lieu de résolution', true, MigratedTitleCatchUp::isConventional('Brassic.S03.VFF.DVDRip'));
    $test->same('sans saison ni année : pas conforme', false, MigratedTitleCatchUp::isConventional('Brassic.1080p'));

    $test->suite('Rattrapage des titres : nom de release avec espaces');
    $dmc = 'Devil May Cry S02 MULTi 1080p WEBRiP x265-BATGirl';
    $test->same('rangé sans perte', 'Devil.May.Cry.S02.MULTi.1080p.WEBRip.x265-BATGirl', $etat($dmc, 'series', [])['proposed']);
    $test->same('« Saison 2 » redondant retiré', 'Devil.May.Cry.S02.MULTi.1080p.WEBRip.x265-BATGirl', $etat($dmc . ' Saison 2', 'series', [])['proposed']);
    $test->same('à corriger', 'a_corriger', $etat($dmc . ' Saison 2', 'series', [])['status']);
    $test->same('« Saison 3 » qui contredit S02 : à vérifier', 'a_verifier', $etat($dmc . ' Saison 3', 'series', [])['status']);
    $test->same('titre inconnu : à vérifier', 'a_verifier', $etat('Un titre sans rien', 'series', [])['status']);
    $test->same('noms de fichiers d\'une autre saison : à vérifier', 'a_verifier', $etat($dmc . ' Saison 2', 'series', [], null, ['Devil.May.Cry.S03E01.mkv'])['status']);
};
