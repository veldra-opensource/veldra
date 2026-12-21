<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TitleCompleter;

/**
 * Complétion d'un titre avec la langue et la source de la fiche.
 *
 * L'important est ce qu'elle refuse : une étiquette fausse vaut moins qu'un
 * titre incomplet, et rien de ce que le titre disait ne doit bouger.
 */
return static function (TestRunner $test): void {
    $test->suite('Titres complétés depuis la fiche');

    $c = new TitleCompleter();

    $test->same(
        'saison : langue avant la résolution, source après',
        'From.S03.2024.VFF.2160p.WEB-DL.H265',
        $c->complete('From.S03.2024.2160p.H265', ['VFF (France)'], ['WEB-DL']),
    );

    // Le contrôle de nommage tient « NF » pour une source : la plateforme seule
    // suffit, on n'y ajoute que la langue.
    $test->same(
        'plateforme présente : seule la langue est ajoutée',
        'Serie.S02E03.MULTi.1080p.NF.x265-GRP',
        $c->complete('Serie.S02E03.1080p.NF.x265-GRP', ['MULTi'], ['WEB-DL']),
    );

    $test->same(
        'MULTi et VFF ensemble donnent MULTi.VFF',
        'Film.2020.MULTi.VFF.1080p.BluRay.x264-GRP',
        $c->complete('Film.2020.1080p.x264-GRP', ['MULTi', 'VFF (France)'], ['BluRay']),
    );

    $test->same(
        'seule la langue manque : la source du titre est gardée',
        'Film.2020.VOSTFR.1080p.BluRay.x264-GRP',
        $c->complete('Film.2020.1080p.BluRay.x264-GRP', ['VOSTFR'], ['WEB-DL']),
    );

    $test->same(
        'seule la source manque',
        'Film.2020.VFQ.1080p.WEBRip.x265',
        $c->complete('Film.2020.VFQ.1080p.x265', ['VFQ (Québec)'], ['WEBRip']),
    );

    $test->same(
        'groupe collé à la résolution',
        'Film.2020.VFF.1080p.WEB-DL-GRP',
        $c->complete('Film.2020.1080p-GRP', ['VFF (France)'], ['WEB-DL']),
    );

    // Les refus.
    $test->same('titre déjà complet', null, $c->complete('Film.2020.MULTi.1080p.BluRay.x264-GRP', ['VFF (France)'], ['WEB-DL']));
    $test->same('fiche sans langue ni source', null, $c->complete('Film.2020.1080p.x264', [], []));
    $test->same('deux langues sans MULTi : ambigu', null, $c->complete('Film.2020.1080p.WEB-DL', ['VFF (France)', 'VO'], []));
    $test->same('langue inconnue de la convention', null, $c->complete('Film.2020.1080p.WEB-DL', ['VFI'], []));
    $test->same('muet : aucune étiquette', null, $c->complete('Film.2020.1080p.WEB-DL', ['Muet'], []));
    $test->same('deux sources : ambigu', null, $c->complete('Film.2020.VFF.1080p.x264', [], ['WEB-DL', 'BluRay']));
    $test->same('remux : l\'étiquette perdrait « remux »', null, $c->complete('Film.2020.VFF.1080p.x264', [], ['BluRay Remux']));
    $test->same('titre sans résolution : pas de place sûre', null, $c->complete('Serie.S01E02', ['VFF (France)'], ['WEB-DL']));
    $test->same('titre écrit avec des espaces : laissé au rangement', null, $c->complete('Film 2020 1080p x264', ['VFF (France)'], ['WEB-DL']));
    $test->same('résolution collée au titre', null, $c->complete('Film2020.1080pX', ['VFF (France)'], []));
    $test->same('titre vide', null, $c->complete('', ['VFF (France)'], ['WEB-DL']));
};
