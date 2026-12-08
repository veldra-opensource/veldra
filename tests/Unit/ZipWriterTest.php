<?php

declare(strict_types=1);

use AtlasTorrent\Support\ZipWriter;

/**
 * Archive ZIP produite sans extension PHP : elle doit s'ouvrir partout.
 */
return static function (TestRunner $test): void {
    $test->suite('Archive ZIP');

    $archive = new ZipWriter();
    $test->same('vide au départ', true, $archive->isEmpty());

    $archive->add('Film.2020.torrent', 'd8:announce4:teste');
    $archive->add('Film.2020.torrent', 'autre contenu');
    $archive->add('../../ailleurs.torrent', 'abc');
    $archive->add('Série accentuée.torrent', 'été');

    $test->same('plus vide après ajout', false, $archive->isEmpty());

    $octets = $archive->build();
    $fichier = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($fichier, $octets);

    $test->same('signature ZIP', 'PK', substr($octets, 0, 2));
    $test->same('fin de catalogue présente', true, str_contains($octets, "PK\x05\x06"));
    $test->same('nom en double renommé', true, str_contains($octets, 'Film.2020 (2).torrent'));
    $test->same('remontée de dossier neutralisée', false, str_contains($octets, '../../ailleurs'));
    $test->same('contenu conservé', true, str_contains($octets, 'autre contenu'));

    // Relecture par un outil extérieur quand il est disponible : seule preuve
    // que l'archive s'ouvre vraiment ailleurs que dans nos propres yeux.
    if (class_exists(\ZipArchive::class)) {
        $lecture = new \ZipArchive();
        $test->same('archive ouvrable', true, $lecture->open($fichier) === true);
        $test->same('quatre entrées', 4, $lecture->numFiles);
        $test->same('accents préservés', 'été', $lecture->getFromName('Série accentuée.torrent'));
        $lecture->close();
    }

    unlink($fichier);
};
