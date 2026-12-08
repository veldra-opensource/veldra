<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Staff;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\TitleNormalizer;
use AtlasTorrent\Services\Staff\AdminTorrentStats;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Administration du catalogue : chercher et agir sur n'importe quel torrent.
 *
 * La file de validation ne traite que les nouvelles publications. Passé ce
 * cap, un torrent en ligne n'était plus atteignable depuis l'administration :
 * corriger une catégorie ou retirer un contenu demandait du SQL.
 *
 * Les trois statuts sont visibles — en ligne, en attente, retiré. Un torrent
 * refusé par erreur doit pouvoir être retrouvé.
 */
final class AdminTorrentController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentRepository $torrents,
        private readonly TorrentPublishRepository $publications,
        private readonly PermissionService $permissions,
        private readonly ModerationLogService $log,
        private readonly TitleNormalizer $normalizer,
        private readonly TrackerSyncService $tracker,
        private readonly AdminTorrentStats $stats,
        private readonly \AtlasTorrent\Core\Database\Connection $connection,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $search = trim((string) $request->string('q'));
        $status = (string) $request->string('statut');
        $page = max(1, (int) $request->query('page', 1));
        $total = $this->torrents->adminCount($search, $status);

        return $this->render('admin.torrents.index', [
            'title' => 'Torrents',
            'active' => 'admin-torrents',
            'items' => $this->stats->hydrate($this->torrents->adminList(
                $search, $status, self::PER_PAGE, ($page - 1) * self::PER_PAGE,
            )),
            'search' => $search,
            'statut' => $status,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
            'peutCorrigerTitres' => $this->permissions->has((int) $this->auth->id(), 'torrent.edit_any'),
            'peutFreeleech' => $this->permissions->has((int) $this->auth->id(), 'torrent.freeleech'),
        ]);
    }

    public function titles(Request $request): Response
    {
        $this->requireTitlePermission();
        $search = trim($request->string('q'));
        $page = max(1, min(1000000, (int) $request->query('page', 1)));
        $items = $this->torrents->adminList($search, 'active', self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        foreach ($items as &$item) {
            $title = (string) $item['title'];
            $suggestion = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
            $suggestion = preg_replace('/\.(?:mkv|mp4|avi|m4v|webm|torrent)$/i', '', $suggestion) ?: $suggestion;
            // La proposition conforme quand elle ne perd ni n'invente rien,
            // sinon le titre nettoye : on ne propose jamais un titre douteux.
            $item['suggestion'] = $this->normalizer->propose($title) ?? $suggestion;
        }
        unset($item);

        return $this->render('admin.torrents.titles', [
            'title' => 'Corriger les titres',
            'items' => $items,
            'search' => $search,
            'page' => $page,
            'pages' => max(1, (int) ceil($this->torrents->adminCount($search, 'active') / self::PER_PAGE)),
        ]);
    }

    public function saveTitles(Request $request): Response
    {
        $staffId = $this->requireTitlePermission();
        $selected = $request->input('selected', []);
        $titles = $request->input('titles', []);
        $previousTitles = $request->input('previous', []);
        if (!is_array($selected) || count($selected) > self::PER_PAGE
            || !is_array($titles) || !is_array($previousTitles)) {
            throw new \AtlasTorrent\Core\Exceptions\HttpException(422, 'Sélection invalide.');
        }

        $changes = [];
        foreach ($selected as $id) {
            if (!is_string($id) || !ctype_digit($id) || (int) $id <= 0) {
                throw new \AtlasTorrent\Core\Exceptions\HttpException(422, 'Identifiant invalide.');
            }
            $previous = $previousTitles[$id] ?? null;
            $title = $titles[$id] ?? null;
            if (!is_string($previous) || !is_string($title)
                || mb_strlen($previous) > 255 || mb_strlen($title) > 255
                || preg_match('/[\x00-\x1F\x7F]/u', $title) !== 0 || trim($title) === '') {
                throw new \AtlasTorrent\Core\Exceptions\HttpException(422, 'Titre invalide.');
            }
            $title = trim($title);
            if ($title !== $previous) {
                $changes[(int) $id] = [$previous, $title];
            }
        }

        try {
            $this->connection->transaction(function () use ($changes, $staffId): void {
                foreach ($changes as $id => $change) {
                    $previous = $change[0];
                    $title = $change[1];
                    if (!$this->torrents->correctTitle($id, $previous, $title)) {
                        throw new \AtlasTorrent\Core\Exceptions\HttpException(409, 'Un titre a changé depuis l’aperçu. Rechargez la liste.');
                    }
                    $this->log->record($staffId, 'torrent.title_corrected', 'torrent', $id, $previous);
                }
            });
        } catch (\AtlasTorrent\Core\Exceptions\HttpException $error) {
            $this->flash('danger', $error->getMessage());
            return $this->back($request, '/administration/torrents/titres');
        }

        $this->flash('success', count($changes) . ' titre(s) corrigé(s).');
        return $this->back($request, '/administration/torrents/titres');
    }

    private function requireTitlePermission(): int
    {
        $staffId = (int) $this->auth->id();
        if (!$this->permissions->has($staffId, 'torrent.edit_any')) {
            throw new ForbiddenException('Vous ne pouvez pas corriger les titres du catalogue.');
        }
        return $staffId;
    }

    /**
     * Pose ou lève le freeleech d'un torrent.
     *
     * Le marquage n'existait qu'à la publication : la permission
     * `torrent.freeleech` était accordée sans qu'aucun écran ne s'en serve.
     */
    public function toggleFreeleech(Request $request): Response
    {
        $staffId = (int) $this->auth->id();

        if (!$this->permissions->has($staffId, 'torrent.freeleech')) {
            throw new ForbiddenException('Vous ne pouvez pas modifier le freeleech.');
        }

        $id = (int) $request->route('id');
        // Tous statuts : un torrent retiré doit rester administrable.
        $torrent = $this->publications->find($id) ?? throw new NotFoundException('Torrent introuvable.');

        $actif = (int) ($torrent['is_freeleech'] ?? 0) === 1;
        $this->torrents->setFreeleech($id, !$actif);

        // Le tracker décide seul à chaque annonce : sans cette poussée, le
        // marquage serait posé sur le site et sans effet sur les ratios.
        $this->tracker->registerTorrent(
            (string) $torrent['info_hash'],
            $id,
            !$actif,
            (int) ($torrent['is_public'] ?? 0) === 1,
        );

        $this->log->record(
            $staffId,
            $actif ? 'torrent.freeleech_off' : 'torrent.freeleech_on',
            'torrent',
            $id,
            sprintf('« %s »', (string) $torrent['title']),
        );

        $this->flash('success', $actif ? 'Freeleech retiré.' : 'Freeleech posé.');

        return $this->back($request, '/administration/torrents');
    }
}
