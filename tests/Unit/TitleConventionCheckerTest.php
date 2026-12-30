<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TitleConventionChecker;

/**
 * Avertissement de nommage : ce qui manque à un titre vidéo, sans rien refuser.
 */
return static function (TestRunner $test): void {
    $test->suite('Convention de nommage : avertissement');

    $test->same(
        'série sans langue ni source',
        ['langue', 'source'],
        TitleConventionChecker::missing('Game.of.thrones.S01.2011.2160p.H265'),
    );
    $test->same(
        'film complet : rien à signaler',
        [],
        TitleConventionChecker::missing('Mesrine.L.Instinct.de.mort.2008.VOF.1080p.BluRay.EAC3.5.1.x265-k7'),
    );
    $test->same(
        'série complète : INTEGRALE tient lieu de saison, pas d\'année demandée',
        [],
        TitleConventionChecker::missing('Ash.vs.Evil.Dead.INTEGRALE.MULTi.1080p.WEB.H265-FW'),
    );
    $test->same(
        'INTEGRALE n\'excuse pas la langue ni la source',
        ['langue', 'source'],
        TitleConventionChecker::missing('Ash.vs.Evil.Dead.INTEGRALE.1080p.H265-FW'),
    );
    $test->same(
        'le groupe est facultatif : son absence ne déclenche rien',
        [],
        TitleConventionChecker::missing('Titre.Serie.S02E05.MULTi.1080p.WEB-DL.E-AC3.x264'),
    );
    $test->same(
        'groupe écrit « -.QTZ » : aucun avertissement',
        [],
        TitleConventionChecker::missing('Rambo.First.Blood.Part.II.1985.MULTi.VFI.2160p.10bit.4KLight.HDR.BluRay.x265.AAC.5.1.-.QTZ'),
    );
    $test->same(
        'groupe présent derrière un codec avec tiret',
        [],
        TitleConventionChecker::missing('Titre.Serie.S02E05.MULTi.1080p.WEB-DL.DDP5.1.x264-GROUPE'),
    );
    $test->same(
        'film sans année',
        ['année'],
        TitleConventionChecker::missing('Dumb.and.Dumber.MULTi.1080p.BluRay.x264-GRP'),
    );
    $test->same(
        'saison complète : pas d\'année exigée',
        [],
        TitleConventionChecker::missing('Titre.Serie.S02.MULTi.1080p.WEB-DL.x264-GRP'),
    );
    $test->same(
        'extension de fichier collée au titre : le groupe est reconnu',
        [],
        TitleConventionChecker::missing('The.Institute.2025.S02E08.Final.Multi.Vff.1080P.Webrip.EAC3.5.1.x265-JTBC.mkv'),
    );
    // Bon sens : proposé seulement quand le titre peut être rangé sans rien perdre.
    $test->same(
        'ordre faux : le titre conseillé est donné',
        'Film.2020.MULTi.1080p.BluRay.x264-GRP',
        TitleConventionChecker::suggestion('Film.2020.1080p.MULTi.BluRay.x264-GRP'),
    );
    $test->same('titre déjà bien rangé : aucun conseil', null, TitleConventionChecker::suggestion('Film.2020.MULTi.1080p.BluRay.x264-GRP'));
    $test->same('livre : aucun conseil', null, TitleConventionChecker::suggestion('Auteur.Titre.2024.FRENCH.EPUB-GROUPE'));
    $test->same('film sans codec vidéo', ['codec vidéo'], TitleConventionChecker::missing('Maudits.2025.VFF.1080p.WEB-DL'));
    $test->same('film sans année ni codec vidéo', ['année', 'codec vidéo'], TitleConventionChecker::missing('Malevil.VFF.1080p.WEBRip'));
    $test->same('codec audio seul : le codec vidéo manque toujours', ['codec vidéo'], TitleConventionChecker::missing('Film.2020.MULTi.1080p.BluRay.EAC3.5.1-GRP'));
    $test->same('H.264 et AV1 reconnus', [], TitleConventionChecker::missing('Film.2020.MULTi.1080p.WEB-DL.H.264-GRP'));
    $test->same('AV1 reconnu', [], TitleConventionChecker::missing('Film.2020.MULTi.2160p.WEB-DL.AV1-GRP'));
    $test->same('phrase avec le codec', 'Nommage incomplet : il manque codec vidéo.', TitleConventionChecker::sentence('Maudits.2025.VFF.1080p.WEB-DL'));
    $test->same('livre : pas une vidéo, aucun avertissement', [], TitleConventionChecker::missing('Auteur.Titre.2024.FRENCH.EPUB-GROUPE'));
    $test->same('musique : aucun avertissement', [], TitleConventionChecker::missing('Artiste - Album (2020) FLAC'));
    $test->same('titre vide', [], TitleConventionChecker::missing('  '));
    $test->same('phrase vide quand le nom est complet', '', TitleConventionChecker::sentence('Titre.2020.MULTi.1080p.BluRay.x264-GRP'));
    $test->same(
        'phrase lisible',
        'Nommage incomplet : il manque langue, source.',
        TitleConventionChecker::sentence('Game.of.thrones.S01.2011.2160p.H265'),
    );
    $suite = TitleConventionChecker::trailingText('Retour.Vers.le.Futur.II.1989.MULTi.VFF.1080p.10bit.HDLight.BluRay.x265.HE-AAC.5.1-QTZ.Back.To.The.Future.Part.II');
    $test->same('texte collé après le groupe : détecté', ['Retour.Vers.le.Futur.II.1989.MULTi.VFF.1080p.10bit.HDLight.BluRay.x265.HE-AAC.5.1-QTZ', '.Back.To.The.Future.Part.II'], $suite === null ? null : [$suite['clean'], $suite['trailing']]);
    $test->same('titre normal : rien', null, TitleConventionChecker::trailingText('Film.2024.MULTi.1080p.WEB-DL.x264-GRP'));
    $test->same('groupe à point (E.T) : rien', null, TitleConventionChecker::trailingText('Invictus.2009.MULTi.VFF.1080p.Bluray.HE-AAC.5.1.x265-E.T'));
    $test->same('titre à tiret (Spider-Man) : rien', null, TitleConventionChecker::trailingText('Spider-Man.No.Way.Home.2021.MULTi.1080p.BluRay.x264-GRP'));
    $test->same('sans résolution : rien', null, TitleConventionChecker::trailingText('Un.livre.de.cuisine-Auteur.Et.Autres.Mots'));
    $rep = TitleConventionChecker::repeatedName('Romeo.+Juliette.1996.MULTi.1080p.BluRay.x265.Romeo.+Juliet-VMPP');
    $test->same('nom répété avant le groupe : détecté', ['Romeo.+Juliette.1996.MULTi.1080p.BluRay.x265-VMPP', 'Romeo.+Juliet'], $rep === null ? null : [$rep['clean'], $rep['repeated']]);
    $test->same('titre normal : pas de reprise', null, TitleConventionChecker::repeatedName('Film.Culte.2024.MULTi.1080p.WEB-DL.x264-GRP'));
    $test->same('nom court (Le, The) : on ne tranche pas', null, TitleConventionChecker::repeatedName('Le.Roi.2016.MULTi.1080p.BluRay.x265.Le.Roi-GRP'));
    $test->same('mot du nom dans le groupe : rien', null, TitleConventionChecker::repeatedName('Dracula.1992.MULTi.1080p.BluRay.x265-Dracula'));
    $test->same('mot du nom avant la résolution : rien', null, TitleConventionChecker::repeatedName('Dracula.Dracula.1992.MULTi.1080p.BluRay.x265-GRP'));

    $test->suite('Titre : corrections purement cosmétiques');
    $test->same(
        'MULTi mal écrit : corrigé',
        'Film.2020.MULTi.1080p.BluRay.x264-GRP',
        TitleConventionChecker::cosmeticFix('Film.2020.Multi.1080p.BluRay.x264-GRP'),
    );
    $test->same(
        'casse avec .mkv : on ne touche pas à l\'extension',
        null,
        TitleConventionChecker::cosmeticFix('Stick.2025.S02E04.Multi.VFF.1080p.WEBRip.AC3.5.1.x265-JTBC.mkv'),
    );
    $test->same(
        'mots déplacés : rien d\'automatique',
        null,
        TitleConventionChecker::cosmeticFix('Film.2020.1080p.MULTi.BluRay.x264-GRP'),
    );
    $test->same('titre déjà propre : rien', null, TitleConventionChecker::cosmeticFix('Film.2020.MULTi.1080p.BluRay.x264-GRP'));
    $test->same('livre : rien', null, TitleConventionChecker::cosmeticFix('Auteur.Titre.2024.FRENCH.EPUB-GROUPE'));

    $test->suite('Nommage : nom de site à la place du groupe');

    $test->same('Wawacity.red', 'Wawacity.red', TitleConventionChecker::siteAsGroup('Speak.No.Evil.2024.MULTi.1080p.WEB.x264-Wawacity.red'));
    $test->same('sans extension', 'WAWACITY', TitleConventionChecker::siteAsGroup('Film.2020.MULTi.1080p.BluRay.x264-WAWACITY'));
    $test->same('nom avec tiret', 'Zone-Telechargement', TitleConventionChecker::siteAsGroup('Film.2020.MULTi.1080p.BluRay.x264-Zone-Telechargement'));
    $test->same('vrai groupe : rien', null, TitleConventionChecker::siteAsGroup('Film.2020.MULTi.1080p.BluRay.x264-QTZ'));
    $test->same('site ailleurs que dans le groupe : rien', null, TitleConventionChecker::siteAsGroup('Wawacity.2020.MULTi.1080p.BluRay.x264-QTZ'));
    $test->same('mot qui commence comme un site : rien', null, TitleConventionChecker::siteAsGroup('Film.2020.MULTi.1080p.BluRay.x264-Wawacityfan'));
    $test->same('pas une vidéo : rien', null, TitleConventionChecker::siteAsGroup('Livre-Wawacity.red'));
    $test->assert(
        'phrase d\'avertissement',
        str_contains(TitleConventionChecker::sentence('Film.2020.MULTi.1080p.BluRay.x264-Wawacity.red'), 'Nom de site à la place du groupe : « Wawacity.red »'),
    );
    $test->same('titre correct : phrase vide', '', TitleConventionChecker::sentence('Film.2020.MULTi.1080p.BluRay.x264-QTZ'));
};
