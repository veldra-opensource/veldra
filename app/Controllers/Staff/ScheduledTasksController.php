<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Staff;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\Staff\ScheduledTaskStatus;

/**
 * État des tâches planifiées.
 *
 * Le cron peut s'arrêter sans que rien ne le dise : le site reste debout,
 * seules ses conséquences se voient, des jours plus tard, quand les points de
 * seed ne tombent plus ou qu'une sauvegarde manque. Cet écran rend la panne
 * visible en une seconde.
 */
final class ScheduledTasksController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly ScheduledTaskStatus $status,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        $rows = $this->status->rows();

        return $this->render('staff.tasks', [
            'title' => 'Tâches planifiées',
            'active' => 'staff-tasks',
            'rows' => $rows,
            'problems' => count(array_filter($rows, static fn (array $r): bool => $r['late'] || $r['error'] !== null)),
        ]);
    }
}
