<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\HitAndRunReminderService;
use AtlasTorrent\Services\HitAndRunService;

/**
 * Évalue les obligations Hit & Run en attente.
 *
 * Relit le seed cumulé de chaque membre concerné auprès du tracker et clôt
 * les obligations : remplies avant l'échéance → « cleared », échues → «
 * expired » + notification au membre ; envoie aussi le rappel avant
 * échéance. L'intervalle suit la configuration
 * `site.hr.evaluate_minutes`.
 */
final class HitAndRunTask implements Task
{
    public function __construct(
        private readonly HitAndRunService $hitAndRuns,
        private readonly HitAndRunReminderService $reminders,
    ) {
    }

    public function name(): string
    {
        return 'hit-and-run';
    }

    public function interval(): int
    {
        // Le planificateur compte en minutes.
        return $this->hitAndRuns->evaluateMinutes();
    }

    public function run(): string
    {
        // Évaluer d'abord : les obligations remplies sont closes avant que le
        // rappel ne parte pour celles qui restent en cours.
        $resume = $this->hitAndRuns->evaluatePending();

        return $resume . sprintf(' ; %d rappel(s) avant échéance', $this->reminders->remindDue());
    }
}
