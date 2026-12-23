<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyReleaseAttributes;
use AtlasTorrent\Services\Migration\LegacySheetAttributes;
use AtlasTorrent\Services\Migration\MediaInfoReader;

/** Codec vidéo, sous-titres, genres et décennie lus sur l'ancien site : écrit ou rien. */
return static function (TestRunner $test): void {
    $test->suite('LegacySheetAttributes');

    $description = "[Titre]\nTitre : Steak\nAnnee : 2007\nGenre : Comédie, Science-Fiction\n\n[Infos techniques]\nSource : WEBRip\nEncodage : Xvid\nAudio : MP3\nSous-titres : Aucun\n";
    $found = LegacySheetAttributes::attributesFor('films', $description, '');

    $test->same('codec vidéo : ligne Encodage', ['xvid'], $found['codec-video'] ?? null);
    $test->same('sous-titres : Aucun', ['aucun'], $found['sous-titres'] ?? null);
    $test->same('genres : comédie et science-fiction', ['comedie', 'science-fiction'], $found['genre'] ?? null);
    $test->same('décennie des films', ['2000s'], $found['annee'] ?? null);
    $test->same('pas de décennie pour une série', null, LegacySheetAttributes::attributesFor('series', $description, '')['annee'] ?? null);

    $test->same('sous-titres français et anglais', ['francais', 'anglais'], LegacySheetAttributes::attributesFor('films', "Sous-titres : Français, Anglais", '')['sous-titres'] ?? null);
    $test->same('un mot inconnu fait taire la ligne', null, LegacySheetAttributes::attributesFor('films', "Sous-titres : Klingon", '')['sous-titres'] ?? null);
    $test->same('« Aucun » avec autre chose : contradictoire', null, LegacySheetAttributes::attributesFor('films', "Sous-titres : Aucun, Français", '')['sous-titres'] ?? null);
    $test->same('un genre inconnu est ignoré, les autres restent', ['drame'], LegacySheetAttributes::attributesFor('films', "Genre : Drame, Zzz", '')['genre'] ?? null);
    $test->same('horreur', ['epouvante-horreur'], LegacySheetAttributes::attributesFor('films', "Genre : Horreur", '')['genre'] ?? null);
    $test->same('année avant 1960', ['avant-1960'], LegacySheetAttributes::attributesFor('films', "Annee : 1954", '')['annee'] ?? null);
    $test->same('ligne répétée avec des valeurs différentes : rien', null, LegacySheetAttributes::attributesFor('films', "Genre : Drame\nGenre : Action", '')['genre'] ?? null);
    $test->same('le texte libre ne compte pas', [], LegacySheetAttributes::attributesFor('films', "Un film de genre drame sorti en 1999.", ''));

    $test->suite('MediaInfoReader : codec vidéo');

    $video = static fn (string $bloc): string => "General\nFormat : Matroska\n\n{$bloc}\n";

    $test->same('HEVC', 'x265-hevc', MediaInfoReader::videoCodecSlug($video("Video\nFormat : HEVC\nWidth : 1 920 pixels")));
    $test->same('AVC', 'x264-h-264', MediaInfoReader::videoCodecSlug($video("Video\nFormat : AVC\nFormat/Info : Advanced Video Codec")));
    $test->same('MPEG-4 Visual XviD', 'xvid', MediaInfoReader::videoCodecSlug($video("Video\nFormat : MPEG-4 Visual\nCodec ID : XVID")));
    $test->same('MPEG-4 Visual sans XviD : on ne devine pas', null, MediaInfoReader::videoCodecSlug($video("Video\nFormat : MPEG-4 Visual\nCodec ID : DIVX")));
    $test->same('deux pistes qui divergent : rien', null, MediaInfoReader::videoCodecSlug($video("Video #1\nFormat : HEVC\n\nVideo #2\nFormat : AVC")));
    $test->same('pas de rapport : rien', null, MediaInfoReader::videoCodecSlug('texte'));

    $test->suite('Reprise : attributs lus sur l\'ancien site');

    $legacy = ['name' => 'Steak', 'description' => $description, 'nfo' => ''];
    $grouped = LegacyReleaseAttributes::attributesFor('films', ['name' => 'Steak.2007'], $legacy);

    $test->same('la reprise pose le codec vidéo', ['xvid'], $grouped['codec-video'] ?? null);
    $test->same('et les genres', ['comedie', 'science-fiction'], $grouped['genre'] ?? null);
    $test->same('le nom de release garde la priorité sur la description', ['x264-h-264'], LegacyReleaseAttributes::attributesFor('films', ['name' => 'Steak.2007.x264'], $legacy)['codec-video'] ?? null);
};
