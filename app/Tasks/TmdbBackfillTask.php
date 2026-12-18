<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\TmdbBackfillService;

/**
 * Reprend les publications parties sans fiche TMDB.
 *
 * Par petits lots, pour rester loin du plafond d'appels de TMDB : le
 * catalogue se complète tout seul sur quelques heures, sans que personne
 * n'ait à republier ni à lancer de commande.
 *
 * Idempotente : une publication qui a sa fiche n'est plus examinée, et une
 * œuvre introuvable sera retentée à la passe suivante — sans frais, la
 * réponse de TMDB étant en cache.
 */
final class TmdbBackfillTask implements Task
{
    public function __construct(
        private readonly TmdbBackfillService $backfill,
    ) {
    }

    public function name(): string
    {
        return 'tmdb-backfill';
    }

    public function interval(): int
    {
        return 10;
    }

    public function run(): string
    {
        $compte = $this->backfill->run(10);

        return sprintf(
            '%d examinée(s), %d complétée(s), %d affiche(s) ajoutée(s), %d nature(s) retrouvée(s), %d affiche(s) rattrapée(s), %d genre(s) posé(s)',
            $compte['examinees'],
            $compte['completees'],
            $compte['affiches'],
            $compte['natures'],
            $compte['affiches_rattrapees'],
            $compte['genres'],
        );
    }
}
