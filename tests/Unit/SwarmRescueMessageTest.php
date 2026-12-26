<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\SwarmRescueService;

/**
 * Avis à l'auteur dont une publication en ligne n'a plus de seedeur : un seul
 * avis par passage, qui nomme le torrent ou résume la liste.
 */
return static function (TestRunner $test): void {
    $test->suite('Alerte auteur sans seedeur');

    $un = SwarmRescueService::uploaderMessage(['Film.2026.1080p']);
    $test->assert('un torrent : son titre', str_contains($un, '« Film.2026.1080p »'));
    $test->assert('un torrent : invite à relancer le client', str_contains($un, 'relancez votre client'));

    $deux = SwarmRescueService::uploaderMessage(['A', 'B']);
    $test->assert('deux torrents : le compte', str_starts_with($deux, '2 de vos publications'));
    $test->assert('deux torrents : les deux titres, sans points de suspension', str_contains($deux, '« A », « B »)'));

    $cinq = SwarmRescueService::uploaderMessage(['A', 'B', 'C', 'D', 'E']);
    $test->assert('cinq torrents : trois titres puis …', str_contains($cinq, '« A », « B », « C »…)'));
    $test->assert('cinq torrents : le quatrième n\'est pas cité', !str_contains($cinq, '« D »'));
};
