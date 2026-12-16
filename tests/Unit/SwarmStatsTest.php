<?php

declare(strict_types=1);

use AtlasTorrent\Services\Torrent\SwarmStats;

/**
 * Vitrines de l'accueil : un torrent sans seedeur n'y est pas mis en avant,
 * mais rien n'est supprimé, et la section reste pleine tant qu'il y a de quoi.
 */
return static function (TestRunner $test): void {
    $test->suite('SwarmStats::keepSeeded');

    $items = [
        ['id' => 1, 'seeders' => 3],
        ['id' => 2, 'seeders' => 0],
        ['id' => 3, 'seeders' => 1],
        ['id' => 4, 'seeders' => 0],
        ['id' => 5, 'seeders' => 2],
    ];

    $ids = static fn (array $rows): array => array_map(static fn (array $r): int => $r['id'], $rows);

    $test->same('écarte les torrents à zéro seedeur', [1, 3, 5], $ids(SwarmStats::keepSeeded($items, 10)));
    $test->same('remplit jusqu\'à la limite avec les suivants', [1, 3], $ids(SwarmStats::keepSeeded($items, 2)));
    $test->same('garde l\'ordre reçu', [5, 3, 1], $ids(SwarmStats::keepSeeded(array_reverse($items), 3)));
    $test->same('compteur absent : traité comme zéro', [], SwarmStats::keepSeeded([['id' => 9]], 5));
    $test->same('liste vide', [], SwarmStats::keepSeeded([], 5));
};
