<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyConventionTitle;

/**
 * Titre à la convention pour une saison de série de l'ancien site.
 */
return static function (TestRunner $test): void {
    $test->suite('Titre à la convention (reprise des fiches)');

    $complet = ['resolution' => ['1080p'], 'source' => ['web-dl'], 'langue-audio' => ['vff-france']];

    $test->same('nom, saison, langue, résolution, source', 'Shameless.US.S01.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Shameless US Saison 1', 'series', $complet));
    $test->same('saison à deux chiffres', 'South.Park.S24.VFF.1080p.WEB-DL', LegacyConventionTitle::build('South Park Saison 24', 'series', $complet));
    $test->same('sans source ni langue : seulement ce que la fiche donne', 'Brassic.S03.720p', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['720p']]));
    $test->same('4K devient 2160p', 'Dark.S02.2160p.BluRay', LegacyConventionTitle::build('Dark Saison 2', 'series', ['resolution' => ['4k-2160p'], 'source' => ['bluray']]));
    $test->same('accents et apostrophes disparaissent', 'Fais.pas.ci.Fait.pas.ca.S02.480p.DVDRip', LegacyConventionTitle::build('Fais pas ci Fait pas ça Saison 2', 'series', ['resolution' => ['480p'], 'source' => ['dvdrip']]));

    $test->same('sans résolution : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['source' => ['web-dl']]));
    $test->same('résolution sans équivalent (sd) : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['sd']]));
    $test->same('deux langues : aucune étiquette de langue', 'Brassic.S03.1080p', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'langue-audio' => ['vff-france', 'vo']]));
    $test->same('langue sans équivalent exact : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'langue-audio' => ['vfi']]));
    $test->same('source sans équivalent exact : ignorée', 'Brassic.S03.1080p', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'source' => ['bluray-remux']]));

    foreach (['Drugs Inc Saison 1, 2, 3 et 4', 'Serie Saison 1 & 2', 'Kaamelott L\'integrale', 'Resident Evil Vendetta (2017)', 'Serie Saison complète', 'Serie Saison 2 (2019)'] as $titre) {
        $test->same("« {$titre} » : titre gardé", null, LegacyConventionTitle::build($titre, 'series', $complet));
    }

    foreach (['plusieurs-saisons', 'serie-complete', 'episode'] as $decoupage) {
        $test->same("découpage {$decoupage} : titre gardé", null, LegacyConventionTitle::build('Brassic Saison 3', 'series', $complet + ['decoupage' => [$decoupage]]));
    }

    $test->same('saison complète : convertie', 'Brassic.S03.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Brassic Saison 3', 'series', $complet + ['decoupage' => ['saison-complete']]));
    $test->same('hors séries : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'films', $complet));
};
