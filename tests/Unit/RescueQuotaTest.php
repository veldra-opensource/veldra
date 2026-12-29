<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\RescueQuota;

return static function (TestRunner $test): void {
    $test->suite('Plafond du freeleech automatique de sauvetage');

    $test->same('5 % de 3131 torrents', 156, RescueQuota::limit(3131, 5));
    $test->same('un petit catalogue garde au moins une place', 1, RescueQuota::limit(10, 5));
    $test->same('0 % : sans plafond', null, RescueQuota::limit(3131, 0));
    $test->same('au-delà de 100 % : tout le catalogue', 200, RescueQuota::limit(200, 500));

    $enDanger = [10 => 2, 11 => 1, 12 => 2, 13 => 1, 14 => 2];

    $test->same(
        'les moins seedés d\'abord, puis l\'identifiant croissant',
        [11, 13, 10],
        array_keys(RescueQuota::select($enDanger, 3)),
    );
    $test->same('sans limite, tous sont retenus', [11, 13, 10, 12, 14], array_keys(RescueQuota::select($enDanger, null)));
    $test->same('le résultat ne dépend pas de l\'ordre d\'entrée', array_keys(RescueQuota::select($enDanger, 3)), array_keys(RescueQuota::select(array_reverse($enDanger, true), 3)));
    $test->same('aucun torrent en danger : rien de retenu', [], RescueQuota::select([], 5));
};
