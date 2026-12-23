<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\LegacyReleaseAttributes;
use AtlasTorrent\Services\Migration\LegacySeriesSplit;

/**
 * Découpage d'une série : les certitudes d'un côté, la saison « proposée » de l'autre.
 */
return static function (TestRunner $test): void {
    $test->suite('Découpage des séries de l\'ancien site');

    $episodes = static fn (int $saison, int $de, int $a): array => array_map(
        static fn (int $n): string => sprintf('Serie.S%02dE%02d.mkv', $saison, $n),
        range($de, $a),
    );

    $test->same('un seul fichier S01E03 : épisode', ['slug' => 'episode', 'proposed' => false], LegacySeriesSplit::detect('Serie S01E03', '', ['Serie.S01E03.mkv']));
    $test->same('« Saison complète » dans le titre', ['slug' => 'saison-complete', 'proposed' => false], LegacySeriesSplit::detect('Serie Saison complète', '', $episodes(1, 1, 3)));
    $test->same('« Série complète » dans le titre', ['slug' => 'serie-complete', 'proposed' => false], LegacySeriesSplit::detect('Serie Série complète', '', $episodes(1, 1, 3)));
    $test->same('« L\'intégrale » sans saison, même sans SxxExx', ['slug' => 'serie-complete', 'proposed' => false], LegacySeriesSplit::detect('Kaamelott L\'intégrale', '', ['Kaamelott - 001.avi']));
    $test->same('« Saison 2 intégrale » n\'est pas la série entière', null, LegacySeriesSplit::detect('Serie Saison 2 intégrale', '', $episodes(2, 1, 3)));
    $test->same('deux saisons dans les fichiers', ['slug' => 'plusieurs-saisons', 'proposed' => false], LegacySeriesSplit::detect('Serie Saisons 1 et 2', '', [...$episodes(1, 1, 3), ...$episodes(2, 1, 3)]));
    foreach (['Drugs Inc Saison 1, 2, 3 et 4', 'Soda Saison 1, 2 et 3', 'Serie Saisons 1 à 3', 'Serie Saison 1 & 2', 'Serie Saison 1 - 2'] as $titre) {
        $test->same("« {$titre} » : plusieurs saisons d'après le titre", ['slug' => 'plusieurs-saisons', 'proposed' => false], LegacySeriesSplit::detect($titre, '', ['x.mkv', 'y.mkv']));
    }
    $test->same('une seule saison nommée dans le titre : pas plusieurs', null, LegacySeriesSplit::detect('Serie Saison 4', '', ['x.mkv', 'y.mkv']));
    $test->same('un nombre qui n\'est pas une saison : rien', null, LegacySeriesSplit::detect('Serie Saison 4 (2018) 1080p', '', ['x.mkv', 'y.mkv']));
    $test->same('douze épisodes contigus de la saison du titre : proposée', ['slug' => 'saison-complete', 'proposed' => true], LegacySeriesSplit::detect('Shameless US Saison 1', '', $episodes(1, 1, 12)));
    $test->same('épisodes doubles (E01E02) comptés', ['slug' => 'saison-complete', 'proposed' => true], LegacySeriesSplit::detect('Serie Saison 3', '', [...array_map(static fn (int $n): string => sprintf('Serie.S03E%02dE%02d.mkv', $n, $n + 1), [1, 3, 5]), ...$episodes(3, 7, 8)]));
    $test->same('un trou dans les épisodes : rien', null, LegacySeriesSplit::detect('Serie Saison 1', '', [...$episodes(1, 1, 5), ...$episodes(1, 7, 9)]));
    $test->same('ne commence pas à E01 : rien', null, LegacySeriesSplit::detect('Serie Saison 1', '', $episodes(1, 3, 12)));
    $test->same('moins de six épisodes : rien', null, LegacySeriesSplit::detect('Serie Saison 1', '', $episodes(1, 1, 5)));
    $test->same('saison du titre différente de celle des fichiers : rien', null, LegacySeriesSplit::detect('Serie Saison 2', '', $episodes(1, 1, 12)));
    $test->same('titre sans numéro de saison : rien', null, LegacySeriesSplit::detect('Serie', '', $episodes(1, 1, 12)));
    $test->same('champ « épisode » de l\'ancien site', ['slug' => 'episode', 'proposed' => false], LegacySeriesSplit::detect('Serie', '4', []));
    $test->same('champ « épisode » et un seul fichier : épisode', ['slug' => 'episode', 'proposed' => false], LegacySeriesSplit::detect('Serie', '4', ['Serie.mkv']));
    $test->same('champ « épisode » rempli mais huit épisodes dans les fichiers : saison proposée', ['slug' => 'saison-complete', 'proposed' => true], LegacySeriesSplit::detect('Fallout Saison 1', '8', $episodes(1, 1, 8)));
    $test->same('champ « épisode » et deux fichiers seulement : rien n\'est deviné', null, LegacySeriesSplit::detect('Serie Saison 1', '2', $episodes(1, 1, 2)));

    $test->suite('Séries : attributs et mention');

    $files = array_map(static fn (string $nom): array => ['path' => "Dossier/{$nom}"], $episodes(1, 1, 12));
    $meta = ['name' => 'Shameless.US.S01', 'files' => $files];
    $legacy = ['name' => 'Shameless US Saison 1'];

    $test->same('le découpage est proposé', ['saison-complete'], LegacyReleaseAttributes::attributesFor('series', $meta, $legacy)['decoupage'] ?? null);
    $test->same('avec la mention à vérifier', 1, count(LegacyReleaseAttributes::notesFor('series', $meta, $legacy)));
    $test->same('pas de mention quand le titre le dit', [], LegacyReleaseAttributes::notesFor('series', $meta, ['name' => 'Shameless US Saison complète']));
    $test->same('pas de mention hors séries', [], LegacyReleaseAttributes::notesFor('films', $meta, $legacy));
    $trailer = ['name' => 'Trailer.Park.Boys.S01', 'files' => array_map(static fn (int $n): array => ['path' => sprintf('TPB/Trailer Park Boys S01E%02d.mkv', $n)], range(1, 10))];
    $test->same('« Trailer » dans le nom de la série : les fichiers sont gardés', ['saison-complete'], LegacyReleaseAttributes::attributesFor('series', $trailer, ['name' => 'Trailer Park Boys Saison 1', 'episode' => '10'])['decoupage'] ?? null);
    $withSample = ['name' => 'Serie.S01', 'files' => [...array_map(static fn (string $nom): array => ['path' => "D/{$nom}"], $episodes(1, 1, 7)), ['path' => 'D/Sample/serie-sample.mkv']]];
    $test->same('un vrai sample reste écarté', ['saison-complete'], LegacyReleaseAttributes::attributesFor('series', $withSample, ['name' => 'Serie Saison 1'])['decoupage'] ?? null);
    $test->same('Kaamelott : série complète sans numéros d\'épisodes', ['serie-complete'], LegacyReleaseAttributes::attributesFor('series', ['name' => 'Kaamelott', 'files' => [['path' => 'K/Kaamelott - 001.avi']]], ['name' => 'Kaamelott L\'intégrale'])['decoupage'] ?? null);
};
