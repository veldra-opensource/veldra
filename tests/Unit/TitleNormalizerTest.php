<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TitleNormalizer;

/**
 * Mise à la convention des titres.
 *
 * Ce qui compte ici n'est pas tant ce que l'outil corrige que ce qu'il
 * refuse de toucher : un titre est ce par quoi un membre retrouve une
 * publication, et une passe automatique ne se rattrape pas.
 */
return static function (TestRunner $test): void {
    $test->suite('Titres à la convention');

    $n = new TitleNormalizer();

    // Remise en ordre, sans rien perdre : la piste audio et le groupe restent.
    $test->same(
        'film : etiquettes rangees, rien perdu',
        'L.offre.indecente.2025.VFF.1080p.WEB-DL.DDP5.1.H265-Sect0r',
        $n->propose('L.offre.indecente.2025.VFF.1080P.WEB-DL.DDP5.1.H265-Sect0r'),
    );

    $test->same(
        'espaces remplaces par des points',
        'Le.Grand.Bleu.1988.MULTi.1080p.BluRay.x264-TEAM',
        $n->propose('Le Grand Bleu 1988 MULTi 1080p BluRay x264-TEAM'),
    );

    $test->same(
        'serie : SxxEyy sur deux chiffres, plateforme apres la resolution',
        'Serie.S02E03.1080p.NF.WEB-DL.DD5.1.x265-GRP',
        $n->propose('Serie.S02E03.NF.WEB-DL.1080p.DD5.1.x265-GRP'),
    );

    // Le tiret fait partie du nom de la piste : il ne devient pas un point.
    $test->same(
        'DTS-HD garde son tiret',
        'Un.Film.2020.VOSTFR.1080p.BluRay.DTS-HD.MA.7.1.x264-AAA',
        $n->propose('Un.Film.2020.1080p.VOSTFR.BluRay.DTS-HD.MA.7.1.x264-AAA'),
    );

    $test->same(
        'saison : conserve le groupe et le codec',
        'Serie.S02.MULTi.1080p.WEB-DL.x264-GRP',
        $n->propose('Serie S02 MULTi WEB-DL 1080p x264-GRP'),
    );
    $test->same(
        'profondeur et audio : conserve 10bits et DDP5.1',
        'Bad.Day.2026.MULTi.VFF.1080p.WEBRip.10bits.DDP5.1.x265-JTBC',
        $n->propose('Bad.Day.2026.Multi.VFF.1080p.WEBRip.10bits.DDP5.1.x265-JTBC.mkv'),
    );
    $test->same(
        'resolution repetee : aucun faux groupe',
        'Serie.S02.MULTi.1080p.BluRay.AC3.x265',
        $n->propose('Serie.S02.MULTi.1080p.BluRay.AC3.x265-1080p'),
    );
    $test->same('etiquette inconnue conservee', null, $n->propose('Serie S02 MULTi 1080p BluRay HDR10 x265-GRP'));

    // --- Ce qu'on ne touche pas -------------------------------------------
    $test->same('titre deja conforme : rien a faire', null, $n->propose('Le.Grand.Bleu.1988.MULTi.1080p.BluRay.x264-TEAM'));
    $test->same('sans annee ni episode : on ne sait pas ou finit le titre', null, $n->propose('Un.film.sans.annee.FRENCH.1080p'));
    $test->same('annee entre parentheses : elle serait perdue', null, $n->propose('Kaamelott (2005) 1x07 FRENCH 720p WEB-DL h 264'));
    $test->same('titre vide', null, $n->propose(''));

    // Rangement impossible sans perte (« Final » serait perdu) : seule l'extension part.
    $test->same(
        'extension retiree quand le reste ne peut pas etre range',
        'The.Institute.2025.S02E08.Final.Multi.Vff.1080P.Webrip.EAC3.5.1.x265-JTBC',
        $n->propose('The.Institute.2025.S02E08.Final.Multi.Vff.1080P.Webrip.EAC3.5.1.x265-JTBC.mkv'),
    );
    $test->same(
        'point-tiret-point devant le groupe : ponctuation corrigee, rien deplace',
        'Rambo.First.Blood.Part.II.1985.MULTI.VFI.2160p.10bit.4KLight.HDR.BluRay.x265.AAC.5.1-QTZ',
        $n->propose('Rambo.First.Blood.Part.II.1985.MULTI.VFI.2160p.10bit.4KLight.HDR.BluRay.x265.AAC.5.1.-.QTZ'),
    );
    $test->same(
        'points en double corriges (et ordre remis)',
        'Un.Film.2020.MULTi.1080p.BluRay.x264-GRP',
        $n->propose('Un..Film.2020.1080p.MULTi.BluRay.x264-GRP'),
    );
    $test->same('un tiret dans le titre n\'est pas touche', null, $n->propose('Spider-Man.2002.MULTi.1080p.BluRay.x264-GRP'));
    $test->same('sans extension ni rangement possible : rien', null, $n->propose('Titre.Bizarre.Sans.Annee-GRP'));
    $test->same('titre reduit a une extension : rien', null, $n->propose('.mkv'));

    $test->same('XviD et MP3 reconnus, audio avant video', 'Shameless.US.S01.VFF.WEBRip.MP3.XviD', $n->propose('Shameless US S01 VFF WEBRip XviD MP3'));

    // --- La regle de sûreté, prise isolement -------------------------------
    $test->same('rien perdu, rien invente', true, $n->safe('Film.2020.1080p-GRP', 'Film.2020.1080p-GRP'));
    $test->same('une etiquette perdue disqualifie', false, $n->safe('Film.2020.1080p.VOSTFR-GRP', 'Film.2020.1080p-GRP'));
    $test->same('une etiquette inventee disqualifie', false, $n->safe('Film.2020.1080p-GRP', 'Film.2020.1080p.VOSTFR-GRP'));
    $test->same('accents et ponctuation ne comptent pas', true, $n->safe('L’offre indécente 2025', 'L.offre.indecente.2025'));
    $test->same('titre trop long pour la base', false, $n->safe(str_repeat('a', 300), str_repeat('a', 300)));

    // Point oublié avant le codec : le codec était invisible, le nom passait pour incomplet.
    $test->same(
        'point oublie entre l audio et le codec',
        'Mistletoe.Murders.2024.S03E03.MULTi.VFF.1080p.WEBRip.DDP2.0.x265-JTBC',
        $n->propose('Mistletoe.Murders.2024.S03E03.MULTi.VFF.1080p.WEBRip.DDP2.0x265-JTBC'),
    );

    // Version réservée au modérateur : espaces, tiret séparateur et
    // parenthèses deviennent des points, sans rien déplacer ni retirer.
    $test->same(
        'modérateur : espaces, tiret et parentheses remplaces par des points',
        'Indochine.Arena.Tour.2026.VFF.2160p.UHD.BluRay.x265.10bit.TrueHD.Atmos.7.1-Tristanna',
        $n->dotted('Indochine - Arena Tour (2026) VFF 2160p UHD BluRay x265 10bit TrueHD Atmos 7.1-Tristanna'),
    );
    $test->same(
        'modérateur : tiret devant le groupe, le groupe reste un groupe',
        'Film.Sans.Rien.2020.1080p.x264-GRP',
        $n->dotted('Film Sans Rien 2020 1080p x264 - GRP'),
    );
    $test->same('modérateur : titre sans espace, rien a faire', null, $n->dotted('Le.Grand.Bleu.1988.MULTi.1080p.BluRay.x264-TEAM'));
    $test->same('le site seul ne touche pas a un titre a espaces ambigu', null, $n->propose('Kaamelott (2005) 1x07 FRENCH 720p WEB-DL h 264'));
    $test->same(
        'titre conforme : rien a corriger',
        null,
        $n->propose('Mistletoe.Murders.2024.S03E03.MULTi.VFF.1080p.WEBRip.DDP2.0.x265-JTBC'),
    );
};
