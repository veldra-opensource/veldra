<?php

declare(strict_types=1);

use AtlasTorrent\Core\Application;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Services\Torrent\SheetDivergenceService;

/**
 * Avertissement à l'envoi : le titre saisi est comparé aux cases de fiche
 * cochées, sans rien bloquer.
 */
return static function (TestRunner $test): void {
    /** @var Application $application */
    $application = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $container = (new ReflectionProperty($application, 'container'))->getValue($application);
    assert($container instanceof Container);

    $connection = $container->make(Connection::class);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Avertissement titre et fiche à l\'envoi (ignoré — base injoignable)');

        return;
    }

    $test->suite('Avertissement titre et fiche à l\'envoi');

    $service = $container->make(SheetDivergenceService::class);

    $valeur = static function (string $groupe, string $nom) use ($connection): int {
        return (int) $connection->scalar(
            'SELECT v.`id` FROM `torrent_attribute_values` v
             JOIN `torrent_attribute_groups` g ON g.`id` = v.`group_id`
             WHERE g.`name` = :g AND v.`name` = :n ORDER BY v.`id` LIMIT 1',
            ['g' => $groupe, 'n' => $nom],
        );
    };
    $remux = $valeur('Source', 'BluRay Remux');
    $bluray = $valeur('Source', 'BluRay');
    $p1080 = $valeur('Résolution', '1080p');

    if ($remux === 0 || $bluray === 0 || $p1080 === 0) {
        $test->assert('valeurs de fiche présentes dans le catalogue', false);

        return;
    }

    $titre = 'Hellboy.2019.MULTi.VFF.1080p.10bit.HDLight.BluRay.x265.AAC.7.1-QTZ';

    $test->same(
        'un titre HDLight avec une fiche « BluRay Remux » est signalé',
        1,
        count($service->mismatches($titre, [$remux, $p1080])),
    );
    $test->assert(
        'le message nomme la source du titre et celle de la fiche',
        str_contains($service->mismatches($titre, [$remux, $p1080])[0] ?? '', 'BluRay Remux'),
    );
    $test->same('titre et fiche d\'accord : rien à signaler', [], $service->mismatches($titre, [$bluray, $p1080]));
    $test->same('aucune case cochée : rien à signaler', [], $service->mismatches($titre, []));
    $test->same('titre vide : rien à signaler', [], $service->mismatches('  ', [$remux]));

    $test->same(
        'les cases du formulaire sont lues en nombres, le reste est ignoré',
        [12, 7],
        SheetDivergenceService::idsFromForm(['source' => ['12', 'abc', '-3'], 'resolution' => '7', 'x' => ['12']]),
    );
    $test->same('un champ qui n\'est pas une liste est ignoré', [], SheetDivergenceService::idsFromForm('oups'));
};
