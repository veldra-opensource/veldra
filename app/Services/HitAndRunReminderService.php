<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\HitAndRunRepository;

/**
 * Rappel envoyé avant l'échéance d'un Hit & Run.
 *
 * Sans lui, le membre n'apprend sa dette qu'une fois la sanction posée. Le
 * rappel est envoyé une seule fois par échéance (`reminded_at`) et seulement
 * pour une obligation encore en cours : la tâche l'appelle après l'évaluation,
 * qui a déjà clos celles dont le seed est suffisant.
 *
 * Pas de rappel quand le tracker n'a pas vu de vrai téléchargement (cross-seed,
 * .torrent seulement récupéré) : l'obligation sera levée à l'échéance, un
 * avertissement serait faux. Tracker muet : on s'abstient aussi, sans marquer,
 * pour retenter à la passe suivante.
 */
final class HitAndRunReminderService
{
    public function __construct(
        private readonly Config $config,
        private readonly HitAndRunRepository $hitAndRuns,
        private readonly NotificationService $notifications,
        private readonly TrackerClient $tracker,
        private readonly HitAndRunService $service,
    ) {
    }

    public function reminderHours(): int
    {
        return max(1, (int) $this->config->get('site.hr.reminder_hours', 24));
    }

    /**
     * @return int Nombre de rappels envoyés.
     */
    public function remindDue(): int
    {
        $sent = 0;
        /** @var array<int, array<int, array<string, mixed>>> $stats */
        $stats = [];

        foreach ($this->hitAndRuns->dueForReminder($this->reminderHours()) as $hr) {
            $userId = (int) $hr['user_id'];
            $stats[$userId] ??= $this->tracker->userTorrentStats($userId);
            $telecharge = (int) ($stats[$userId][(int) $hr['torrent_id']]['downloaded'] ?? 0);

            if ($telecharge < $this->service->downloadThreshold((int) ($hr['torrent_size'] ?? 0))) {
                continue;
            }

            // Marquer d'abord : en cas d'échec de la notification, on préfère
            // un rappel manquant à un rappel répété à chaque passe.
            if (!$this->hitAndRuns->markReminded((int) $hr['id'])) {
                continue;
            }

            $titre = (string) ($hr['torrent_title'] ?? '');
            $echeance = date('d/m/Y à H:i', (int) strtotime((string) $hr['deadline_at']));

            $this->notifications->notify(
                $userId,
                'torrent.hit_and_run',
                sprintf(
                    'Rappel Hit & Run%s — seed requis avant le %s (%s)',
                    $titre !== '' ? ' : « ' . $titre . ' »' : '',
                    $echeance,
                    $this->duree((int) $hr['seedtime_required_seconds']),
                ),
                '/torrents/' . (int) $hr['torrent_id'],
                null,
                'hit_and_run',
                (int) $hr['id'],
            );
            $sent++;
        }

        return $sent;
    }

    private function duree(int $seconds): string
    {
        $heures = max(1, intdiv($seconds, 3600));

        return $heures . ' h de seed au total';
    }
}
