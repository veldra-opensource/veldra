<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\TitleList;

/**
 * Lecture d'une liste « id;titre » pour l'application de titres voulus.
 */
return static function (TestRunner $test): void {
    $test->suite('Liste de titres « id;titre »');

    $liste = TitleList::parse("\xEF\xBB\xBF# commentaire\n2839;Taxi.2.2000.VFF.1080p.BluRay\n\n 2840 ; Criminal.Squad.2018.1080p.BluRay \r\n");
    $test->same('lignes lues, BOM, commentaires et espaces ignorés', [2839 => 'Taxi.2.2000.VFF.1080p.BluRay', 2840 => 'Criminal.Squad.2018.1080p.BluRay'], $liste['titles']);
    $test->same('aucune erreur', [], $liste['errors']);

    $test->same('le titre est tout ce qui suit le premier point-virgule', 'A;B', TitleList::parse("12;A;B")['titles'][12]);
    $test->same('ligne mal formée refusée', ['ligne 2 : attendu « id;titre »'], TitleList::parse("1;Ok.2000.1080p\nsans separateur")['errors']);
    $test->same('titre vide refusé', 1, count(TitleList::parse("5;")['errors']));
    $test->same('identifiant répété refusé', ['ligne 2 : identifiant 7 déjà présent'], TitleList::parse("7;A.2000.1080p\n7;B.2000.1080p")['errors']);
    $test->same('liste vide refusée', ['liste vide'], TitleList::parse("# rien\n\n")['errors']);
};
