<?php

declare(strict_types=1);

use AtlasTorrent\Services\Migration\MigrationLink;

/**
 * Lien « Migrer mon ancien compte » : seule une adresse HTTPS nette s'affiche.
 */
return static function (TestRunner $test): void {
    $test->suite('Lien de migration');

    $test->same('adresse HTTPS valide', 'https://migration.example.org/migration', MigrationLink::normalize('https://migration.example.org/migration'));
    $test->same('espaces autour ignorés', 'https://migration.example.org', MigrationLink::normalize("  https://migration.example.org \n"));
    $test->same('vide : pas de lien', '', MigrationLink::normalize(''));
    $test->same('HTTP refusé', '', MigrationLink::normalize('http://migration.example.org'));
    $test->same('schéma javascript refusé', '', MigrationLink::normalize('javascript:alert(1)'));
    $test->same('sans schéma refusé', '', MigrationLink::normalize('migration.example.org'));
    $test->same('identifiants dans l\'adresse refusés', '', MigrationLink::normalize('https://user:pass@migration.example.org'));
    $test->same('guillemet refusé', '', MigrationLink::normalize('https://migration.example.org/"onmouseover="x'));
    $test->same('espace au milieu refusé', '', MigrationLink::normalize('https://migration.example.org/a b'));
};
