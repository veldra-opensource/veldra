<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\TitleSheetChecker;

/**
 * Contradictions entre le titre et la fiche cochée : seules les franches sont signalées.
 */
return static function (TestRunner $test): void {
    $test->suite('Titre et fiche : contradictions signalées');


    $fiche = static fn (array $source, array $resolution = ['1080p']): array => [
        ['group' => 'Résolution', 'values' => $resolution],
        ['group' => 'Source', 'values' => $source],
    ];
    $n = static fn (string $titre, array $f): int => count(TitleSheetChecker::mismatches($titre, $f));

    $test->same('HDLight coché Remux : divergence', 1, $n('101.Dalmatiens.2.2002.MULTi.1080p.BluRay.HDLight.x265-H4S5S', $fiche(['BluRay Remux'])));
    $test->same('HDLight coché BluRay : cohérent', 0, $n('Film.2002.MULTi.1080p.BluRay.HDLight.x265-G', $fiche(['BluRay'])));
    $test->same('Remux coché Remux : cohérent', 0, $n('Film.2002.MULTi.1080p.REMUX.BluRay-G', $fiche(['BluRay Remux'])));
    $test->same('WEB-DL du titre, fiche BluRay : divergence', 1, $n('Film.2024.FR.1080p.WEB-DL.x264-G', $fiche(['BluRay'])));
    $test->same('WEB-DL du titre, fiche « WEB (non précisé) » : cohérent', 0, $n('Film.2024.FR.1080p.WEB-DL.x264-G', $fiche(['WEB (non précisé)'])));
    $test->same('WEB seul, fiche WEBRip : cohérent', 0, $n('Film.2024.FR.1080p.WEB.x264-G', $fiche(['WEBRip'])));
    $test->same('UHD BluRay en fiche ne contredit ni BluRay ni Remux', 0, $n('Film.2024.FR.2160p.BluRay.x265-G', $fiche(['UHD BluRay'], ['4K / 2160p'])) + $n('Film.2024.FR.2160p.REMUX-G', $fiche(['UHD BluRay'], ['4K / 2160p'])));
    $test->same('titre à deux sources : on ne tranche pas', 0, $n('Film.2024.FR.1080p.BluRay.WEB-DL-G', $fiche(['BluRay Remux'])));
    $test->same('source du titre inconnue : rien', 0, $n('Film.2024.FR.1080p.x265-G', $fiche(['BluRay Remux'])));
    $test->same('valeur de fiche inconnue : rien', 0, $n('Film.2024.FR.1080p.WEB-DL-G', $fiche(['TS / CAM'])));
    $test->same('résolution divergente', 1, $n('Film.2024.FR.720p.WEB-DL-G', $fiche(['WEB-DL'], ['1080p'])));
    $test->same('2160p du titre, fiche « 4K / 2160p » : cohérent', 0, $n('Film.2024.FR.2160p.WEB-DL-G', $fiche(['WEB-DL'], ['4K / 2160p'])));
    $test->same('4K du titre, fiche « 4K / 2160p » : cohérent', 0, $n('Film.2024.FR.4K.WEB-DL-G', $fiche(['WEB-DL'], ['4K / 2160p'])));
    $test->same('fiche SD ou Variable : jamais contredite', 0, $n('Film.2024.FR.1080p.WEB-DL-G', $fiche(['WEB-DL'], ['Variable'])));
    $test->same('fiche vide : rien', 0, count(TitleSheetChecker::mismatches('Film.2024.FR.1080p.WEB-DL-G', [])));
    $test->same('titre sans résolution (hors vidéo) : rien', 0, $n('Un livre WEB', $fiche(['BluRay'])));
    $test->same('deux divergences à la fois', 2, $n('Film.2024.FR.720p.WEB-DL-G', $fiche(['BluRay Remux'], ['1080p'])));
    $test->same('groupe collé à la source (BluRay-GRP) reconnu', 1, $n('Film.2024.FR.1080p.BluRay-GRP', $fiche(['WEB-DL'])));
    $test->same('Blu-ray avec tiret reconnu', 0, $n('Film.2024.FR.1080p.Blu-ray.x264-GRP', $fiche(['BluRay'])));
    $m = TitleSheetChecker::mismatches('101.Dalmatiens.2.2002.MULTi.1080p.BluRay.HDLight.x265-H4S5S', $fiche(['BluRay Remux']))[0];
    $test->same('le message nomme les deux côtés', [true, true], [str_contains($m, 'HDLight'), str_contains($m, 'BluRay Remux')]);
    $fiche = static fn (string $source): array => [['group' => 'Source', 'values' => [$source]], ['group' => 'Résolution', 'values' => ['1080p']]];
    $titreHdlight = 'Hellboy.2019.MULTi.VFF.1080p.10bit.HDLight.BluRay.x265.AAC.7.1-QTZ';
    $test->same('source à corriger : le titre dit BluRay, la fiche Remux', 'BluRay', TitleSheetChecker::sourceFix($titreHdlight, $fiche('BluRay Remux')));
    $test->same('titre et fiche d\'accord : rien à corriger', null, TitleSheetChecker::sourceFix($titreHdlight, $fiche('BluRay')));
    $test->same('titre qui dit Remux et fiche BluRay : la fiche passe à Remux', 'BluRay Remux', TitleSheetChecker::sourceFix('Film.2020.MULTi.1080p.REMUX.AVC-GRP', $fiche('WEB-DL')));
    $test->same('titre ambigu : on ne tranche pas', null, TitleSheetChecker::sourceFix('Film.2020.1080p.Remux.HDLight.x264-GRP', $fiche('WEB-DL')));
    $test->same('fiche vide : rien à corriger', null, TitleSheetChecker::sourceFix($titreHdlight, []));
    $audio = static fn (array $codecs): array => [['group' => 'Source', 'values' => ['BluRay']], ['group' => 'Codec audio', 'values' => $codecs]];
    $a = static fn (string $titre, array $codecs): int => count(TitleSheetChecker::mismatches($titre, $audio($codecs)));
    $test->same('audio : le titre dit AAC, la fiche AC3 seul', 1, $a('Film.2009.MULTi.1080p.BluRay.AAC.5.1.x265-G', ['AC3 / DD']));
    $test->same('audio : HE-AAC et fiche AAC : cohérent', 0, $a('Invictus.2009.MULTi.VFF.1080p.Bluray.HE-AAC.5.1.x265-E.T', ['AAC']));
    $test->same('audio : plusieurs codecs dans le titre, fiche différente : on ne tranche pas', 0, $a('Film.2018.MULTi.2160p.BluRay.REMUX.DTS-HD.MA.AC3.HEVC-G', ['DTS']));
    $test->same('audio : titre TrueHD, fiche à plusieurs pistes : on ne tranche pas', 0, $a('Coco.2017.MULTi.2160p.BluRay.REMUX.HEVC.TRUEHD.Atmos-G', ['DTS', 'E-AC3 / DD+', 'AC3 / DD']));
    $test->same('audio : la fiche en coche plus que le titre', 0, $a('Film.2009.MULTi.1080p.BluRay.AAC.x265-G', ['AAC', 'AC3 / DD']));
    $test->same('audio : DDP5.1 et fiche AC3 : divergence', 1, $a('Film.2009.1080p.BluRay.DDP5.1.x265-G', ['AC3 / DD']));
    $test->same('audio : DTS du titre, fiche DTS-HD MA : cohérent', 0, $a('Film.2009.1080p.BluRay.DTS.x264-G', ['DTS-HD MA']));
    $test->same('audio : fiche sans codec audio : rien', 0, $a('Film.2009.1080p.BluRay.AAC.x265-G', []));
    $test->same('audio : « Magnum Opus » ne compte pas', 0, $a('Magnum.Opus.2009.1080p.BluRay.x265-G', ['AAC']));
    $test->same('audio : message nomme les deux côtés', [true, true], [str_contains(TitleSheetChecker::mismatches('Film.2009.1080p.BluRay.AAC.x265-G', $audio(['FLAC']))[0], 'AAC'), str_contains(TitleSheetChecker::mismatches('Film.2009.1080p.BluRay.AAC.x265-G', $audio(['FLAC']))[0], 'FLAC')]);
};
