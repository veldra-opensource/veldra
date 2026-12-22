<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\Torrent\TorrentQueueController;
use AtlasTorrent\Core\Http\Request;

/**
 * Identifiants envoyés par la file : liste de cases cochées, ou chaîne « 12,15 »
 * du formulaire de refus groupé.
 */
return static function (TestRunner $test): void {
    $test->suite('File de validation : identifiants envoyés');

    $controleur = (new ReflectionClass(TorrentQueueController::class))->newInstanceWithoutConstructor();
    $lire = static function (mixed $valeur) use ($controleur): array {
        $methode = new ReflectionMethod($controleur, 'extractIds');

        return $methode->invoke($controleur, Request::create('POST', '/x', [], ['torrent_ids' => $valeur]));
    };

    $test->same('cases cochées', [3, 5], $lire(['3', '5']));
    $test->same('chaîne séparée par des virgules', [12, 15, 18], $lire('12,15,18'));
    $test->same('doublons et valeurs invalides écartés', [4, 9], $lire('4,abc,0,4,-2,9'));
    $test->same('vide', [], $lire(''));
    $test->same('absent', [], (new ReflectionMethod($controleur, 'extractIds'))->invoke($controleur, Request::create('POST', '/x')));
};
