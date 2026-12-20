<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TitleConventionChecker;

/**
 * Avertissement de nommage : ce qui manque à un titre vidéo, sans rien refuser.
 */
return static function (TestRunner $test): void {
    $test->suite('Convention de nommage : avertissement');

    $test->same(
        'série sans langue, source ni groupe',
        ['langue', 'source', 'groupe'],
        TitleConventionChecker::missing('Game.of.thrones.S01.2011.2160p.H265'),
    );
    $test->same(
        'film complet : rien à signaler',
        [],
        TitleConventionChecker::missing('Mesrine.L.Instinct.de.mort.2008.VOF.1080p.BluRay.EAC3.5.1.x265-k7'),
    );
    $test->same(
        'WEB-DL et E-AC3 ne comptent pas pour un groupe',
        ['groupe'],
        TitleConventionChecker::missing('Titre.Serie.S02E05.MULTi.1080p.WEB-DL.E-AC3.x264'),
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
    $test->same('livre : pas une vidéo, aucun avertissement', [], TitleConventionChecker::missing('Auteur.Titre.2024.FRENCH.EPUB-GROUPE'));
    $test->same('musique : aucun avertissement', [], TitleConventionChecker::missing('Artiste - Album (2020) FLAC'));
    $test->same('titre vide', [], TitleConventionChecker::missing('  '));
    $test->same('phrase vide quand le nom est complet', '', TitleConventionChecker::sentence('Titre.2020.MULTi.1080p.BluRay.x264-GRP'));
    $test->same(
        'phrase lisible',
        'Nommage incomplet : il manque langue, source, groupe.',
        TitleConventionChecker::sentence('Game.of.thrones.S01.2011.2160p.H265'),
    );
};
