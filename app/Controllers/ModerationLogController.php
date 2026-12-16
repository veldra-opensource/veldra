<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Historique des décisions du staff.
 *
 * Page de relecture : elle ne décide de rien et n'offre donc aucune action
 * de mutation. Les filtres (auteur, action, cible) permettent de suivre ce
 * que fait un membre du staff, ou ce qui est arrivé à un compte ; l'export
 * CSV sert aux demandes d'explication qui exigent un fichier.
 */
final class ModerationLogController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly ModerationLogService $log,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $staffId = $request->integer('staff');
        $action = $request->string('action');
        $cible = $request->string('cible');

        return $this->render('moderation.log', [
            'title' => 'Journal de modération',
            'active' => 'moderation-log',
            'data' => $this->log->history(
                max(1, $request->integer('page', 1) ?? 1),
                $staffId === null ? null : $staffId,
                $action === '' ? null : $action,
                $cible === '' ? null : $cible,
            ),
        ]);
    }

    /**
     * Activité agrégée par modérateur sur une période.
     */
    public function staffActivity(Request $request): Response
    {
        $days = $request->integer('jours', 30) ?? 30;
        $days = max(1, min(365, $days));

        return $this->render('moderation.staff-activity', [
            'title' => 'Activité du staff',
            'active' => 'moderation-log',
            'days' => $days,
            'staff' => $this->log->staffActivity($days),
        ]);
    }

    /**
     * Export CSV des décisions filtrées.
     *
     * Le fichier reprend les mêmes filtres que l'écran, sans pagination.
     */
    public function export(Request $request): Response
    {
        $staffId = $request->integer('staff');
        $action = $request->string('action');
        $cible = $request->string('cible');

        $rows = $this->log->export(
            $staffId === null ? null : $staffId,
            $action === '' ? null : $action,
            $cible === '' ? null : $cible,
        );

        $handle = fopen('php://temp', 'r+');
        // BOM UTF-8 : sans lui, Excel lit un CSV latin-1 et casse les accents.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['Date', 'Auteur', 'Action', 'Type de cible', 'ID cible', 'Détail'], ';');

        foreach ($rows as $row) {
            fputcsv($handle, [
                (string) $row['created_at'],
                \AtlasTorrent\Support\ModerationActor::name($row['staff_name'], (string) $row['action']),
                (string) $row['action'],
                (string) ($row['target_type'] ?? ''),
                (string) ($row['target_id'] ?? ''),
                (string) ($row['detail'] ?? ''),
            ], ';');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="journal-moderation.csv"',
        ]);
    }
}
