<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Staff;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Services\HitAndRunSeedProgress;
use AtlasTorrent\Services\HitAndRunService;

/**
 * Hit & Run vu du staff.
 *
 * La page liste les obligations de tout le site, filtrables par statut et par
 * membre, et
 * permet de lever (waive) un H&R expiré — l'outil de réhabilitation prévu par
 * ANTI_ABUSE.md. Les décisions relèvent de la permission `moderation.warn`.
 */
final class HitAndRunStaffController extends Controller
{
    public const TOUS = 'tous';

    private const STATUTS = [
        HitAndRunRepository::STATUS_PENDING,
        HitAndRunRepository::STATUS_CLEARED,
        HitAndRunRepository::STATUS_EXPIRED,
        HitAndRunRepository::STATUS_WAIVED,
        HitAndRunRepository::STATUS_CANCELLED,
    ];

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly HitAndRunService $hitAndRuns,
        private readonly Config $config,
        private readonly HitAndRunSeedProgress $seedProgress,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        // Vue par défaut : les infractions (H&R expirés) et leur sanction.
        // « Tous » reste accessible pour l'historique complet.
        $statut = $request->string('statut', HitAndRunRepository::STATUS_EXPIRED);

        // « Tous » a sa propre valeur : sans paramètre, c'est la vue par
        // défaut (les infractions) qui s'affiche.
        if (!in_array($statut, self::STATUTS, true)) {
            $statut = self::TOUS;
        }

        // Pseudo (ou début de pseudo) du membre à isoler ; vide = tout le site.
        $membre = mb_substr(trim($request->string('membre', '')), 0, 32);

        $perPage = (int) $this->config->get('site.pagination.hit_and_runs', 15);
        $page = max(1, $request->integer('page', 1) ?? 1);

        $data = $this->hitAndRuns->staffOverview(
            $statut === self::TOUS ? null : $statut,
            $page,
            max(1, $perPage),
            $membre === '' ? null : $membre,
        );
        $data['items'] = $this->seedProgress->enrich($data['items']);

        return $this->render('staff.hit-runs.index', [
            'title' => 'Hit & Run',
            'active' => 'hr-staff',
            'page' => $page,
            'data' => $data,
            'statut' => $statut,
            'membre' => $membre,
            'statuts' => self::STATUTS,
        ]);
    }

    public function waive(Request $request): Response
    {
        $result = $this->hitAndRuns->waive((int) $request->route('id'));

        if (!$result['ok']) {
            $message = $result['error'] === 'not_found'
                ? 'Ce Hit & Run n\'existe pas.'
                : 'Ce Hit & Run est déjà clôturé.';

            $this->flash('error', $message);

            return $this->backToList($request, '/moderation/hit-and-run');
        }

        $this->flash('success', 'Hit & Run levé : l\'obligation ne compte plus.');

        return $this->backToList($request, '/moderation/hit-and-run');
    }
}
