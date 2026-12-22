<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyReleaseAttributes;
use AtlasTorrent\Services\Migration\MediaInfoReader;

/**
 * Résolution lue dans un rapport MediaInfo : seulement quand c'est sûr.
 */
return static function (TestRunner $test): void {
    $test->suite('MediaInfo : résolution du NFO');

    $video = static fn (string $largeur, string $hauteur, string $extra = ''): string => "General\nComplete name : x.mkv\n\nVideo\nID : 1\nFormat : AVC\n"
        . "Width : {$largeur} pixels\nHeight : {$hauteur} pixels\n{$extra}\nAudio\nID : 2\nFormat : AAC\n";

    $test->same('640 × 360 : SD', 'sd', MediaInfoReader::resolutionSlug($video('640', '360', "Scan type : Progressive\n")));
    $test->same('1 920 × 1 080 avec espace des milliers : 1080p', '1080p', MediaInfoReader::resolutionSlug($video('1 920', '1 080')));
    $test->same('cinémascope 1920 × 800 : 1080p', '1080p', MediaInfoReader::resolutionSlug($video('1 920', '800')));
    $test->same('1280 × 720 : 720p', '720p', MediaInfoReader::resolutionSlug($video('1 280', '720')));
    $test->same('3840 × 2160 : 4K', '4k-2160p', MediaInfoReader::resolutionSlug($video('3 840', '2 160')));
    $test->same('720 × 576 : 576p', '576p', MediaInfoReader::resolutionSlug($video('720', '576')));
    $test->same('720 × 480 : 480p', '480p', MediaInfoReader::resolutionSlug($video('720', '480')));
    $test->same('1080 entrelacé : 1080i', '1080i', MediaInfoReader::resolutionSlug($video('1 920', '1 080', "Scan type : Interlaced\n")));
    $test->same('libellés français', '720p', MediaInfoReader::resolutionSlug("Vidéo\nID : 1\nLargeur : 1 280 pixels\nHauteur : 720 pixels\n"));

    $test->same('hauteur entre deux résolutions : on ne devine pas', null, MediaInfoReader::resolutionSlug($video('1 600', '900')));
    $test->same('pas de rapport MediaInfo', null, MediaInfoReader::resolutionSlug('Un NFO de texte libre en 1080p'));
    $test->same('NFO vide', null, MediaInfoReader::resolutionSlug(''));
    $test->same('deux pistes vidéo qui concordent', '720p', MediaInfoReader::resolutionSlug(
        $video('1 280', '720') . "\nVideo #2\nWidth : 1 280 pixels\nHeight : 720 pixels\n",
    ));
    $test->same('deux pistes vidéo qui divergent : silence', null, MediaInfoReader::resolutionSlug(
        $video('1 280', '720') . "\nVideo #2\nWidth : 640 pixels\nHeight : 360 pixels\n",
    ));
    $test->same('largeur sans hauteur : silence', null, MediaInfoReader::resolutionSlug("Video\nID : 1\nWidth : 640 pixels\n"));

    // --- Intégration : le NFO comble le vide, sans corriger le titre ---
    $test->suite('Fiches de l\'ancien site : résolution depuis le NFO');

    $nfo = $video('1 280', '720');
    $test->same(
        'titre sans résolution : le NFO la donne',
        ['720p'],
        LegacyReleaseAttributes::attributesFor('films', ['name' => 'Mon.Film.2010'], ['name' => 'Mon Film 2010', 'nfo' => $nfo])['resolution'] ?? null,
    );
    $test->same(
        'le titre garde la priorité sur le NFO',
        ['1080p'],
        LegacyReleaseAttributes::attributesFor('films', ['name' => 'Mon.Film.2010.1080p'], ['name' => 'Mon Film 2010 1080p', 'nfo' => $nfo])['resolution'] ?? null,
    );
    $test->same(
        'sans NFO exploitable : aucune résolution inventée',
        null,
        LegacyReleaseAttributes::attributesFor('films', ['name' => 'Mon.Film.2010'], ['name' => 'Mon Film 2010', 'nfo' => 'texte libre'])['resolution'] ?? null,
    );
};
