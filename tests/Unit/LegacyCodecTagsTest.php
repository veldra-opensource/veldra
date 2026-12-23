<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyCodecTags;
use AtlasTorrent\Services\Migration\LegacyConventionTitle;

/** Codecs ajoutés en fin de titre : écrits sur la fiche, ou rien. */
return static function (TestRunner $test): void {
    $test->suite('LegacyCodecTags');

    $test->same('vidéo et audio', 'Shameless.US.S01.VFF.WEBRip.XviD.MP3', LegacyCodecTags::append('Shameless.US.S01.VFF.WEBRip', ['xvid'], ['mp3']));
    $test->same('vidéo seule si l\'audio est absent', 'Film.2010.VFF.1080p.BluRay.x265', LegacyCodecTags::append('Film.2010.VFF.1080p.BluRay', ['x265-hevc'], []));
    $test->same('plusieurs codecs audio : vidéo seule', 'Film.2010.VFF.1080p.BluRay.x264', LegacyCodecTags::append('Film.2010.VFF.1080p.BluRay', ['x264-h-264'], ['ac3-dd', 'aac']));
    $test->same('E-AC3 devient DDP', 'Film.2010.1080p.WEB-DL.x265.DDP', LegacyCodecTags::append('Film.2010.1080p.WEB-DL', ['x265-hevc'], ['e-ac3-dd']));
    $test->same('pas de codec vidéo : rien', null, LegacyCodecTags::append('Film.2010.1080p.WEB-DL', [], ['aac']));
    $test->same('deux codecs vidéo : rien', null, LegacyCodecTags::append('Film.2010.1080p.WEB-DL', ['xvid', 'x264-h-264'], ['aac']));
    $test->same('codec déjà dans le titre : rien', null, LegacyCodecTags::append('Film.2010.1080p.WEB-DL.x265', ['x265-hevc'], ['aac']));
    $test->same('audio déjà dans le titre : rien', null, LegacyCodecTags::append('Film.2010.1080p.BluRay.AC3', ['x264-h-264'], ['ac3-dd']));

    $test->suite('Reprise : le titre proposé porte les codecs');

    $grouped = ['langue-audio' => ['vff-france'], 'source' => ['webrip'], 'resolution' => ['sd'], 'codec-video' => ['xvid'], 'codec-audio' => ['mp3']];
    $test->same('série SD', 'Shameless.US.S01.VFF.WEBRip.XviD.MP3', LegacyConventionTitle::build('Shameless US Saison 1', 'series', $grouped));
    $test->same('sans codec sur la fiche : titre court', 'Shameless.US.S01.VFF.WEBRip', LegacyConventionTitle::build('Shameless US Saison 1', 'series', array_diff_key($grouped, ['codec-video' => 1, 'codec-audio' => 1])));
};
