<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyConventionTitle;
use AtlasTorrent\Services\Migration\LegacyReleaseAttributes;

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
    $test->same('résolution sans équivalent (variable) : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['variable']]));
    $test->same('deux langues : aucune étiquette de langue', 'Brassic.S03.1080p', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'langue-audio' => ['vff-france', 'vo']]));
    $test->same('langue sans équivalent exact : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'langue-audio' => ['vfi']]));
    $test->same('source sans équivalent exact : ignorée', 'Brassic.S03.1080p', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['1080p'], 'source' => ['bluray-remux']]));

    $test->same('nom déjà en release (Devil May Cry) : titre gardé', null, LegacyConventionTitle::build('Devil May Cry S01 MULTi 1080p WEBRiP x265-BATGirl Saison 1', 'series', $complet));
    $test->same('un nom qui contient S1 ou 720 à part entière : titre gardé', null, LegacyConventionTitle::build('Serie 720p Saison 1', 'series', $complet));
    $test->same('résolution mesurée identique : convertie', 'Brassic.S03.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Brassic Saison 3', 'series', $complet, '1080p'));
    $test->same('résolution mesurée différente (Simpson 2160p / 480p) : titre gardé', null, LegacyConventionTitle::build('Les Simpson Saison 4', 'series', ['resolution' => ['4k-2160p']], '480p'));
    $test->same('mesurée en SD pour une fiche 1080p : titre gardé', null, LegacyConventionTitle::build('South Park Saison 21', 'series', ['resolution' => ['1080p']], 'sd'));
    $test->same('un nom comme Overwatch ou Websters n\'est pas pris pour une étiquette', 'Websters.S01.720p', LegacyConventionTitle::build('Websters Saison 1', 'series', ['resolution' => ['720p']]));

    $test->same('virgule dans le nom', 'Fais.pas.ci.Fait.pas.ca.S03.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Fais pas ci, Fait pas ca Saison 3', 'series', $complet));
    $test->same('Saison12 collée', 'Supernatural.S12.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Supernatural Saison12', 'series', $complet));
    $test->same('& devient and (film)', 'Fast.and.Furious.6.2013.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Fast & Furious 6 (2013)', 'films', $complet));
    $test->same('& au milieu : Hobbs and Shaw', 'Fast.and.Furious.Hobbs.and.Shaw.2019.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Fast & Furious Hobbs & Shaw (2019)', 'films', $complet));
    $test->same('& entre deux nombres : plusieurs œuvres, titre gardé', null, LegacyConventionTitle::build('Films 1 & 2 (2010)', 'films', $complet));

    foreach (['Drugs Inc Saison 1, 2, 3 et 4', 'Serie Saison 1 & 2', 'Resident Evil Vendetta (2017)', 'Serie Saison complète', 'Serie Saison 2 (2019)'] as $titre) {
        $test->same("« {$titre} » : titre gardé", null, LegacyConventionTitle::build($titre, 'series', $complet));
    }

    foreach (['plusieurs-saisons', 'serie-complete', 'episode'] as $decoupage) {
        $test->same("découpage {$decoupage} : titre gardé", null, LegacyConventionTitle::build('Brassic Saison 3', 'series', $complet + ['decoupage' => [$decoupage]]));
    }

    $test->same('saison complète : convertie', 'Brassic.S03.VFF.1080p.WEB-DL', LegacyConventionTitle::build('Brassic Saison 3', 'series', $complet + ['decoupage' => ['saison-complete']]));
    $test->same('hors séries : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'films', $complet));

    $test->same('intégrale : INTEGRALE à la place de la saison', 'Kaamelott.INTEGRALE.VFF.1080p.WEB-DL', LegacyConventionTitle::build('kaamelott L\'integrale', 'series', $complet));
    $test->same('intégrale : nom déjà en majuscules gardé', 'Les.Simpson.INTEGRALE.480p.DVDRip', LegacyConventionTitle::build('Les Simpson Intégrale', 'series', ['resolution' => ['480p'], 'source' => ['dvdrip']]));
    $test->same('intégrale : découpage série complète accepté', 'Dark.INTEGRALE.1080p', LegacyConventionTitle::build('Dark Integrale', 'series', ['resolution' => ['1080p'], 'decoupage' => ['serie-complete']]));
    $test->same('intégrale : fiche en saison complète, titre gardé', null, LegacyConventionTitle::build('Dark Integrale', 'series', ['resolution' => ['1080p'], 'decoupage' => ['saison-complete']]));
    $test->same('intégrale : fiche en épisode, titre gardé', null, LegacyConventionTitle::build('Dark Integrale', 'series', ['resolution' => ['1080p'], 'decoupage' => ['episode']]));
    $test->same('intégrale d\'un film : titre gardé', null, LegacyConventionTitle::build('Heat Integrale', 'films', ['resolution' => ['1080p']]));
    $test->same('nom en minuscules : une majuscule par mot', 'Brassic.Park.S03.720p', LegacyConventionTitle::build('brassic park Saison 3', 'series', ['resolution' => ['720p']]));

    $test->suite('Titre à la convention : année et source lues dans la description');

    $descFilm = "[Titre]\nTitre : Kaamelott\nPremiere : 2021\nPays : FR\n";
    $filmSansAnnee = ['resolution' => ['1080p'], 'source' => ['bluray'], 'langue-audio' => ['vff-france']];
    $annee = static fn (string $titre, string $categorie, array $fiche, string $desc): ?string => LegacyConventionTitle::diagnose($titre, $categorie, $fiche, null, $desc)['title'];

    $test->same('film sans année : l\'année de la description', 'Kaamelott.Premier.volet.2021.VFF.1080p.BluRay', $annee('Kaamelott Premier volet', 'films', $filmSansAnnee, $descFilm));
    $test->same('film sans année ni description : titre gardé', null, $annee('Kaamelott Premier volet', 'films', $filmSansAnnee, ''));
    $test->same('description sans « Première » : titre gardé', null, $annee('Kaamelott Premier volet', 'films', $filmSansAnnee, "Titre : Kaamelott\nPays : FR\n"));
    $test->same('année hors siècle : ignorée', null, $annee('Kaamelott Premier volet', 'films', $filmSansAnnee, "Premiere : 1492\n"));
    $test->same('série : l\'année de la description ne sert pas', null, $annee('Kaamelott Premier volet', 'series', $filmSansAnnee, $descFilm));
    $test->same('titre avec parenthèses : titre gardé', null, $annee('Kaamelott (Premier) volet', 'films', $filmSansAnnee, $descFilm));

    $sd = ['resolution' => ['sd'], 'source' => ['dvdrip', 'webrip'], 'langue-audio' => ['vff-france']];

    $test->same('SD à deux sources : celle de la description', 'Soda.S01.VFF.WEBRip', $annee('Soda Saison 1', 'series', $sd, "Source : WEBRip\nQualite : DVDRip (480p)\n"));
    $test->same('SD à deux sources : WEB-DL écrit avec tiret', 'Soda.S01.VFF.WEB-DL', $annee('Soda Saison 1', 'series', ['resolution' => ['sd'], 'source' => ['web-dl', 'hdtv']] + $sd, "Source : WEB-DL\n"));
    $test->same('SD à deux sources, description muette : refusée', 'fiche en SD sans source unique pour nommer la version', LegacyConventionTitle::diagnose('Soda Saison 1', 'series', $sd, null, '')['reason']);
    $test->same('SD : source de la description non cochée sur la fiche, refusée', 'fiche en SD sans source unique pour nommer la version', LegacyConventionTitle::diagnose('Soda Saison 1', 'series', $sd, null, "Source : HDTV\n")['reason']);
    $test->same('SD : source de la description inconnue, refusée', 'fiche en SD sans source unique pour nommer la version', LegacyConventionTitle::diagnose('Soda Saison 1', 'series', $sd, null, "Source : Cassette\n")['reason']);

    $test->suite('Titre à la convention : films « Nom (année) »');

    $film = ['resolution' => ['1080p'], 'source' => ['bluray'], 'langue-audio' => ['multi']];

    $test->same('film : nom, année, langue, résolution, source', 'Le.Parrain.1972.MULTi.1080p.BluRay', LegacyConventionTitle::build('Le Parrain (1972)', 'films', $film));
    $test->same('film sans langue ni source', 'Heat.1995.720p', LegacyConventionTitle::build('Heat (1995)', 'films', ['resolution' => ['720p']]));
    $test->same('film : le tiret du nom devient un point', 'Spider.Man.2002.1080p', LegacyConventionTitle::build('Spider-Man (2002)', 'films', ['resolution' => ['1080p']]));
    $test->same('film sans résolution : titre gardé', null, LegacyConventionTitle::build('Heat (1995)', 'films', ['source' => ['bluray']]));
    $test->same('film : NFO contradictoire, titre gardé', null, LegacyConventionTitle::build('Heat (1995)', 'films', ['resolution' => ['1080p']], '720p'));
    $test->same('film sans année : titre gardé', null, LegacyConventionTitle::build('Heat', 'films', $film));
    $test->same('une année absurde n\'est pas reconnue', null, LegacyConventionTitle::build('Heat (3021)', 'films', $film));
    $test->same('« Saison N » n\'est pas un titre de film', null, LegacyConventionTitle::build('Heat Saison 1', 'films', $film));
    $test->same('« (année) » n\'est pas un titre de série', null, LegacyConventionTitle::build('Heat (1995)', 'series', $film));

    $test->suite('Titre à la convention : fiches en SD');

    $sd = ['resolution' => ['sd'], 'source' => ['dvdrip'], 'langue-audio' => ['vff-france']];

    $test->same('série SD : pas de résolution, la source reste', 'Brassic.S03.VFF.DVDRip', LegacyConventionTitle::build('Brassic Saison 3', 'series', $sd));
    $test->same('film SD : pas de résolution, la source reste', 'Heat.1995.VFF.DVDRip', LegacyConventionTitle::build('Heat (1995)', 'films', $sd));
    $test->same('SD sans source : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['sd']]));
    $test->same('SD avec deux sources : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['sd'], 'source' => ['dvdrip', 'hdtv']]));
    $test->same('SD et NFO en SD : convertie', 'Brassic.S03.DVDRip', LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['sd'], 'source' => ['dvdrip']], 'sd'));
    $test->same('SD mais NFO en 720p : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', $sd, '720p'));
    $test->same('SD et plusieurs résolutions : titre gardé', null, LegacyConventionTitle::build('Brassic Saison 3', 'series', ['resolution' => ['sd', '720p'], 'source' => ['dvdrip']]));
    $test->same('raison : SD sans source', 'fiche en SD sans source unique pour nommer la version', LegacyConventionTitle::diagnose('Brassic Saison 3', 'series', ['resolution' => ['sd']])['reason']);

    $test->suite('Titre à la convention : raison du refus');

    $test->same('titre proposé : aucune raison', null, LegacyConventionTitle::diagnose('Heat (1995)', 'films', $film)['reason']);
    $test->same('catégorie non reprise', 'catégorie non reprise (ni série ni film)', LegacyConventionTitle::diagnose('Heat (1995)', 'musique', $film)['reason']);
    $test->same('forme inconnue', 'forme du titre non reconnue', LegacyConventionTitle::diagnose('Heat', 'films', $film)['reason']);
    $test->same('résolution absente', 'résolution de la fiche vide', LegacyConventionTitle::diagnose('Heat (1995)', 'films', [])['reason']);
    $test->same('plusieurs résolutions cochées', 'plusieurs résolutions cochées dans la fiche (720p, 1080p)', LegacyConventionTitle::diagnose('Heat (1995)', 'films', ['resolution' => ['720p', '1080p']])['reason']);
    $test->same('résolution sans équivalent', 'résolution « variable » de la fiche sans équivalent pour un titre', LegacyConventionTitle::diagnose('Heat (1995)', 'films', ['resolution' => ['variable']])['reason']);
    $test->same('NFO contradictoire', 'résolution du NFO (720p) différente de la fiche (1080p)', LegacyConventionTitle::diagnose('Heat (1995)', 'films', $film, '720p')['reason']);
    $test->same('découpage contradictoire', 'découpage de la fiche contradictoire avec « Saison N »', LegacyConventionTitle::diagnose('Brassic Saison 3', 'series', $film + ['decoupage' => ['episode']])['reason']);

    $test->suite('Remarque : résolution de la fiche contre NFO');

    $test->same('même résolution : aucune remarque', null, LegacyReleaseAttributes::resolutionNote(['resolution' => ['1080p']], '1080p'));
    $test->same('NFO illisible : aucune remarque', null, LegacyReleaseAttributes::resolutionNote(['resolution' => ['1080p']], null));
    $test->same('fiche sans résolution : aucune remarque', null, LegacyReleaseAttributes::resolutionNote([], '1080p'));
    $test->same('écart : la remarque cite les deux valeurs', true, str_contains((string) LegacyReleaseAttributes::resolutionNote(['resolution' => ['4k-2160p']], '1080p'), '4K / 2160p ; mesurée dans le NFO : 1080p'));
    $test->same('SD est nommée proprement', true, str_contains((string) LegacyReleaseAttributes::resolutionNote(['resolution' => ['1080p']], 'sd'), 'NFO : SD'));

    $test->suite('Titre à la convention : suffixe [BLURAY] et entités HTML');

    $test->same('[BLURAY] tient lieu de source', 'Beetlejuice.1988.1080p.BluRay', LegacyConventionTitle::build('Beetlejuice (1988) [BLURAY]', 'films', ['resolution' => ['1080p']]));
    $test->same('[BLURAY] avec la même source dans la fiche', 'Beetlejuice.1988.VFF.1080p.BluRay', LegacyConventionTitle::build('Beetlejuice (1988) [BLURAY]', 'films', ['resolution' => ['1080p'], 'source' => ['bluray'], 'langue-audio' => ['vff-france']]));
    $test->same('[BLURAY] contredit par la fiche (WEB-DL) : titre gardé', null, LegacyConventionTitle::build('Beetlejuice (1988) [BLURAY]', 'films', ['resolution' => ['1080p'], 'source' => ['web-dl']]));
    $test->same('[BLURAY] contredit par la fiche (remux) : titre gardé', null, LegacyConventionTitle::build('Beetlejuice (1988) [BLURAY]', 'films', ['resolution' => ['1080p'], 'source' => ['bluray-remux']]));
    $test->same('[BLURAY] sans résolution : titre gardé', null, LegacyConventionTitle::build('Beetlejuice (1988) [BLURAY]', 'films', []));
    $test->same('[REMUX] reste à la main : titre gardé', null, LegacyConventionTitle::build('Jeu d\'enfant (1988) [REMUX]', 'films', ['resolution' => ['1080p']]));
    $test->same('[BLURAY] n\'existe pas pour une série', null, LegacyConventionTitle::build('Brassic Saison 3 [BLURAY]', 'series', ['resolution' => ['1080p']]));
    $test->same('entité HTML décodée', 'Harry.Potter.et.lOrdre.du.Phenix.2007.1080p.BluRay', LegacyConventionTitle::build('Harry Potter et l&#039;Ordre du Phénix (2007) [BLURAY]', 'films', ['resolution' => ['1080p']]));
    $test->same('&amp; devient and', 'Fast.and.Furious.2009.1080p', LegacyConventionTitle::build('Fast &amp; Furious (2009)', 'films', ['resolution' => ['1080p']]));
};
