<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api\Mobile;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Services\Mobile\MobileAdminPresenter;
use AtlasTorrent\Services\Mobile\MobileGuard;
use AtlasTorrent\Services\Mobile\MobilePresenter;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\ReportService;
use AtlasTorrent\Services\Staff\AdminUserService;
use AtlasTorrent\Services\Staff\StaffNoteService;
use AtlasTorrent\Services\Staff\UserNoteService;
use AtlasTorrent\Services\Staff\WarningService;
use AtlasTorrent\Services\Torrent\PendingQueueService;
use AtlasTorrent\Services\Torrent\SwarmRefreshService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentBrowser;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

/**
 * Modération mobile : file des torrents, signalements, avertissements,
 * dossiers des membres.
 *
 * Mêmes services et mêmes permissions que les écrans du site ; chaque action
 * passe par MobileGuard::requireAdmin() (jeton, permission, code secret
 * ressaisi). La suppression définitive d'un compte reste sur le site.
 */
final class MobileModerationController
{
    public function __construct(
        private readonly MobileGuard $guard,
        private readonly MobileAdminPresenter $present,
        private readonly PendingQueueService $queue,
        private readonly TorrentValidationService $validation,
        private readonly TorrentActionService $actions,
        private readonly SwarmRefreshService $swarm,
        private readonly ReportService $reports,
        private readonly StaffNoteService $reportNotes,
        private readonly WarningService $warnings,
        private readonly AdminUserService $users,
        private readonly UserNoteService $userNotes,
        private readonly TorrentBrowser $browser,
        private readonly MobilePresenter $catalog,
        private readonly NotificationService $notifications,
    ) {
    }

    // ── Torrents en attente ─────────────────────────────────────────────

    public function torrents(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('torrent.validate');
        $this->notifications->markQueueSeen($staffId, 'torrent.submitted');
        $this->notifications->markQueueSeen($staffId, 'torrent.possible_duplicate');
        $this->notifications->markQueueSeen($staffId, 'torrent.correction_done');

        return new JsonResponse($this->present->clean($this->queue->page(max(1, (int) $request->query('page', 1)), 25)));
    }

    /**
     * Tout ce que l'auteur a fourni pour un torrent en attente : description,
     * NFO, attributs, étiquettes, captures, identifiants TMDB/IMDb, fichiers.
     * L'auteur est toujours nommé ici, même anonyme sur le site : le staff
     * qui valide doit savoir qui publie.
     */
    public function torrent(Request $request): Response
    {
        $this->guard->requireAdmin('torrent.validate');
        $detail = $this->browser->pending((int) $request->route('id'));
        $t = $detail['torrent'];

        return new JsonResponse([
            'torrent' => $this->catalog->torrentDetail($detail + ['comments' => []]) + [
                'uploader' => (string) ($t['uploader_name'] ?? ''),
                'tvdb_id' => $t['tvdb_id'] ?? null,
                'category_path' => array_values(array_map(static fn (array $c): string => (string) $c['name'], $detail['categoryChain'] ?? [])),
                'nfo' => $detail['nfo']['nfo'] ?? null,
            ],
        ]);
    }

    /**
     * Mise en ligne : même enchaînement que le site (validation, inscription
     * au tracker, relevé de l'essaim). Le service refuse un torrent sans
     * preuve de seed.
     */
    public function approve(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('torrent.validate');
        $torrentId = (int) $request->route('id');

        $this->validation->approve($torrentId, $staffId);
        $this->actions->registerWithTracker($torrentId);
        $this->swarm->refreshForTorrent($torrentId);

        return new JsonResponse(['ok' => true]);
    }

    public function reject(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('torrent.validate');
        $data = Validator::make($request->all(), ['reason' => 'nullable|string|max:500'])->validate();
        $this->validation->reject((int) $request->route('id'), $staffId, (string) ($data['reason'] ?? ''));

        return new JsonResponse(['ok' => true]);
    }

    // ── Signalements ────────────────────────────────────────────────────

    public function reports(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('moderation.view_reports');
        $this->notifications->markQueueSeen($staffId, 'report.submitted');

        return new JsonResponse($this->present->clean([
            'queue' => $this->reports->queue($request->string('statut', 'open'), max(1, (int) $request->query('page', 1))),
            'reasons' => ReportService::REASONS,
        ]));
    }

    public function report(Request $request): Response
    {
        $this->guard->requireAdmin('moderation.view_reports');
        $id = (int) $request->route('id');

        return new JsonResponse($this->present->clean([
            'report' => $this->reports->detail($id),
            'notes' => $this->guard->can('moderation.notes') ? $this->reportNotes->forReport($id) : [],
            'reasons' => ReportService::REASONS,
            'can_handle' => $this->guard->can('moderation.handle_reports'),
        ]));
    }

    public function closeReport(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('moderation.handle_reports');
        $data = Validator::make($request->all(), [
            'decision' => 'required|in:handled,rejected',
            'resolution' => 'nullable|string|max:255',
        ])->validate();

        $this->reports->close(
            (int) $request->route('id'),
            $staffId,
            (string) $data['decision'] === 'handled',
            ($data['resolution'] ?? null) === null ? null : (string) $data['resolution'],
        );

        return new JsonResponse(['ok' => true]);
    }

    public function addReportNote(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('moderation.notes');
        $data = Validator::make($request->all(), ['note' => 'required|string|max:2000'])->validate();
        $this->reportNotes->add((int) $request->route('id'), $staffId, (string) $data['note']);

        return new JsonResponse(['ok' => true]);
    }

    // ── Avertissements ──────────────────────────────────────────────────

    public function warnings(Request $request): Response
    {
        $this->guard->requireAdmin('moderation.warn');

        return new JsonResponse($this->present->clean([
            'data' => $this->warnings->overview($request->string('vue', 'active'), max(1, (int) $request->query('page', 1))),
            'levels' => WarningService::levels(),
        ]));
    }

    public function issueWarning(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('moderation.warn');
        $data = Validator::make($request->all(), [
            'username' => 'required|string|max:60',
            'level' => 'required|integer|in:1,2,3',
            'reason' => 'required|string|max:255',
            'expires_at' => 'nullable|date',
        ])->validate();

        $this->warnings->issue(
            $this->warnings->targetIdByUsername((string) $data['username']),
            (int) $data['level'],
            (string) $data['reason'],
            $staffId,
            ($data['expires_at'] ?? null) === null ? null : (string) $data['expires_at'],
        );

        return new JsonResponse(['ok' => true]);
    }

    public function revokeWarning(Request $request): Response
    {
        $this->warnings->revoke((int) $request->route('id'), $this->guard->requireAdmin('moderation.warn'));

        return new JsonResponse(['ok' => true]);
    }

    // ── Membres ─────────────────────────────────────────────────────────

    public function users(Request $request): Response
    {
        $this->guard->requireAdmin('admin.access');

        return new JsonResponse($this->present->clean(
            $this->users->list($request->string('q'), max(1, (int) $request->query('page', 1)), $request->string('etat')),
        ));
    }

    public function user(Request $request): Response
    {
        $this->guard->requireAdmin('admin.access');

        return new JsonResponse($this->present->clean([
            'dossier' => $this->users->dossier((int) $request->route('id')),
            'levels' => AdminUserService::RESTRICTION_LEVELS,
            'roles' => $this->users->roles(),
            'can_restrict' => $this->guard->can('user.restrict'),
            'can_manage_roles' => $this->guard->can('user.manage_roles'),
        ]));
    }

    public function restrict(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('user.restrict');
        $data = Validator::make($request->all(), [
            'level' => 'required|integer|in:0,1,2,3,4,5',
            'reason' => 'nullable|string|max:255',
        ])->validate();

        $this->users->setRestriction(
            (int) $request->route('id'),
            (int) $data['level'],
            $staffId,
            ($data['reason'] ?? null) === null ? null : (string) $data['reason'],
        );

        return new JsonResponse(['ok' => true]);
    }

    public function role(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('user.manage_roles');
        $data = Validator::make($request->all(), ['role_id' => 'required|integer'])->validate();
        $this->users->changeRole((int) $request->route('id'), (int) $data['role_id'], $staffId);

        return new JsonResponse(['ok' => true]);
    }

    public function moduleBan(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('admin.access');
        $data = Validator::make($request->all(), [
            'module' => 'required|string|in:forum,games,messages',
            'action' => 'required|in:ban,unban',
            'reason' => 'nullable|string|max:500',
        ])->validate();
        $id = (int) $request->route('id');

        if ($data['action'] === 'ban') {
            $this->users->setModuleBan($id, (string) $data['module'], ($data['reason'] ?? null) === null ? null : (string) $data['reason'], $staffId);
        } else {
            $this->users->removeModuleBan($id, (string) $data['module'], $staffId);
        }

        return new JsonResponse(['ok' => true]);
    }

    public function addUserNote(Request $request): Response
    {
        $staffId = $this->guard->requireAdmin('admin.access');
        $data = Validator::make($request->all(), ['note' => 'required|string|max:2000'])->validate();
        $this->userNotes->add((int) $request->route('id'), $staffId, (string) $data['note']);

        return new JsonResponse(['ok' => true]);
    }
}
