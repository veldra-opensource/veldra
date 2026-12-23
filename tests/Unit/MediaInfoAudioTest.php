<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\MediaInfoReader;

/** Codec audio lu dans le rapport MediaInfo d'un NFO : sûr ou rien. */
return static function (TestRunner $test): void {
    $test->suite('MediaInfoReader : codec audio');

    $nfo = static fn (string ...$blocks): string => "General\nFormat : Matroska\n\n" . implode("\n\n", $blocks) . "\n";

    $test->same('AAC', ['aac'], MediaInfoReader::audioCodecSlugs($nfo("Audio\nFormat : AAC LC\nChannel(s) : 2 channels")));
    $test->same('AC-3', ['ac3-dd'], MediaInfoReader::audioCodecSlugs($nfo("Audio #1\nFormat : AC-3\nChannel(s) : 6 channels")));
    $test->same('E-AC-3', ['e-ac3-dd'], MediaInfoReader::audioCodecSlugs($nfo("Audio\nFormat : E-AC-3\nChannel(s) : 6 channels")));
    $test->same('deux pistes différentes', ['ac3-dd', 'aac'], MediaInfoReader::audioCodecSlugs($nfo("Audio #1\nFormat : AC-3", "Audio #2\nFormat : AAC LC")));
    $test->same('deux pistes identiques : un seul slug', ['aac'], MediaInfoReader::audioCodecSlugs($nfo("Audio #1\nFormat : AAC LC", "Audio #2\nFormat : AAC LC")));
    $test->same('DTS-HD MA', ['dts-hd-ma'], MediaInfoReader::audioCodecSlugs($nfo("Audio\nFormat : DTS\nFormat profile : MA / Core")));
    $test->same('DTS simple', ['dts'], MediaInfoReader::audioCodecSlugs($nfo("Audio\nFormat : DTS\nBit rate : 1 509 kb/s")));
    $test->same('une piste inconnue : on ne devine pas', [], MediaInfoReader::audioCodecSlugs($nfo("Audio #1\nFormat : AC-3", "Audio #2\nFormat : Vorbis")));
    $test->same('pas de rapport : rien', [], MediaInfoReader::audioCodecSlugs('Un simple texte'));
    $test->same('NFO vide : rien', [], MediaInfoReader::audioCodecSlugs(''));
};
