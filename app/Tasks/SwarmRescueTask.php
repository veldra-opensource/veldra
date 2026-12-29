<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\SwarmRescueService;

/**
 * Secourt les essaims en difficulté et alerte ceux qui les suivent.
 *
 * Passe après `SwarmHistoryTask` dans l'ordre du planificateur : le sauvetage
 * se décide en partie sur l'historique, autant qu'il soit du jour.
 */
final class SwarmRescueTask implements Task
{
    public function __construct(private readonly SwarmRescueService $rescue)
    {
    }

    public function name(): string
    {
        return 'swarm-rescue';
    }

    /**
     * Toutes les six heures. Un essaim ne s'effondre pas en dix minutes, et
     * poser puis lever un freeleech trop souvent rendrait le catalogue
     * illisible.
     */
    public function interval(): int
    {
        return 360;
    }

    public function run(): string
    {
        $bilan = $this->rescue->run();

        if ($bilan['ignore']) {
            return 'Tracker injoignable : aucune décision prise.';
        }

        return sprintf(
            '%d freeleech posé(s), %d levé(s) dont %d hors plafond, %d alerte(s) aux suiveurs, %d auteur(s) prévenu(s).',
            $bilan['secourus'],
            $bilan['leves'],
            $bilan['hors_quota'],
            $bilan['alertes'],
            $bilan['auteurs'],
        );
    }
}
