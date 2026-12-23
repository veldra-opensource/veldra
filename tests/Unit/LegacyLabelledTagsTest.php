<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyLabelledTags;
use AtlasTorrent\Services\Migration\LegacyReleaseAttributes;
use AtlasTorrent\Services\Migration\MediaInfoReader;

/**
 * Source et résolution lues dans une description : seulement une ligne étiquetée.
 */
return static function (TestRunner $test): void {
    $test->suite('Description : lignes étiquetées');

    $test->same('« Source : WEBRip »', 'webrip', LegacyLabelledTags::source("Un résumé.\nSource : WEBRip\nAudio : français"));
    $test->same('balisage BBCode et gras ignorés', 'dvdrip', LegacyLabelledTags::source("[b]Source :[/b] DVDRip\n"));
    $test->same('balisage HTML et Markdown ignorés', 'bluray', LegacyLabelledTags::source("<p><strong>Source :</strong> BluRay</p>\n**Genre :** drame"));
    $test->same('« Qualité » n\'est pas une source', null, LegacyLabelledTags::source('Qualité : WEBRip'));
    $test->same('format réel : la ligne Source l\'emporte sur Qualité', 'webrip', LegacyLabelledTags::source("Source          : WEBRip\nQualite         : DVDRip (480p)"));
    $test->same('format réel : la ligne Qualité donne la résolution', '480p', LegacyLabelledTags::resolution("Source          : WEBRip\nQualite         : DVDRip (480p)"));
    $test->same('texte libre : rien', null, LegacyLabelledTags::source('Un film aussi disponible en BluRay sur un autre site.'));
    $test->same('deux lignes Source qui se contredisent : rien', null, LegacyLabelledTags::source("Source : WEBRip\nSource : DVDRip"));
    $test->same('deux lignes Source qui concordent', 'webrip', LegacyLabelledTags::source("Source : WEBRip\nSource : WEBRip"));
    $test->same('description vide', null, LegacyLabelledTags::source(''));
    $test->same('résolution étiquetée', '1080p', LegacyLabelledTags::resolution("Résolution : 1080p\n"));
    $test->same('résolution dans « Qualité »', '720p', LegacyLabelledTags::resolution('Qualité : 720p'));
    $test->same('une source n\'est pas une résolution', null, LegacyLabelledTags::resolution('Source : WEBRip'));

    $test->suite('NFO : nom de la release d\'origine');

    $nfo = "General\nComplete name : /x/Serie.S01E01.FRENCH.WEB-DL.x264-GRP.mkv\nFormat : Matroska\n\nVideo\nWidth : 1 280 pixels\nHeight : 720 pixels\n";
    $test->same('nom lu dans le bloc General', ['/x/Serie.S01E01.FRENCH.WEB-DL.x264-GRP.mkv'], MediaInfoReader::releaseNames($nfo));
    $test->same('un titre de piste n\'est pas le nom de la release', [], MediaInfoReader::releaseNames("Video\nTitle : French\n"));
    $test->same('NFO de texte libre : rien', [], MediaInfoReader::releaseNames('Un NFO sans rapport.'));

    $test->suite('Fiches de l\'ancien site : source');

    $film = static fn (array $legacy): array => LegacyReleaseAttributes::attributesFor('films', ['name' => 'Mon.Film.2010'], $legacy + ['name' => 'Mon Film 2010']);

    $test->same('la ligne « Source » de la description', ['webrip'], $film(['description' => "Résumé.\nSource : WEBRip"])['source'] ?? null);
    $test->same('le nom d\'origine du NFO', ['web-dl'], $film(['nfo' => $nfo])['source'] ?? null);
    $test->same('NFO et description concordent', ['web-dl'], $film(['nfo' => $nfo, 'description' => 'Source : WEB-DL'])['source'] ?? null);
    $test->same('NFO et description se contredisent : rien', null, $film(['nfo' => $nfo, 'description' => 'Source : WEBRip'])['source'] ?? null);
    $test->same('le titre garde la priorité', ['bluray'], LegacyReleaseAttributes::attributesFor('films', ['name' => 'Mon.Film.2010.BluRay'], ['name' => 'Mon Film 2010 BluRay', 'description' => 'Source : WEBRip'])['source'] ?? null);
    $test->same('fiche au format réel : source et résolution', [['webrip'], ['480p']], [
        $film(['description' => "Source          : WEBRip\nQualite         : DVDRip (480p)"])['source'] ?? null,
        $film(['description' => "Source          : WEBRip\nQualite         : DVDRip (480p)"])['resolution'] ?? null,
    ]);
    $test->same('résolution d\'une ligne étiquetée sans NFO', ['1080p'], $film(['description' => 'Résolution : 1080p'])['resolution'] ?? null);
};
