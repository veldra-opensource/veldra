<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\PendingQueueService;
use AtlasTorrent\Services\Torrent\SwarmRefreshService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentValidationService;

/**
 * File de validation des publications en attente.
 *
 * Contrepartie indispensable de l'ouverture de la publication à tous les
 * membres : sans un endroit où les publications sont examinées, elles
 * resteraient invisibles pour toujours.
 */
final class TorrentQueueController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentValidationService $validation,
        private readonly TorrentActionService $actions,
        private readonly ModerationLogService $log,
        private readonly PendingQueueService $queue,
        private readonly SwarmRefreshService $swarm,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        // Les publications dont l'auteur seede passent en tête : ce sont les
        // seules que le staff peut mettre en ligne tout de suite.
        $filter = $request->query('seed', '');
        $file = $this->queue->page(
            max(1, (int) $request->query('page', 1)),
            self::PER_PAGE,
            is_string($filter) ? $filter : '',
        );

        // La file est ouverte : toutes les alertes « torrent à valider »,
        // qui menaient ici, sont vues.
        $this->notifications->markQueueSeen((int) $this->auth->id(), 'torrent.submitted');

        return $this->render('moderation.torrents', [
            'title' => 'Torrents en attente',
            'active' => 'torrent-queue',
            'items' => $file['items'],
            'seeds' => $file['seeds'],
            'reminders' => $file['reminders'],
            'page' => $file['page'],
            'pages' => $file['pages'],
            'total' => $file['total'],
            'seedCounts' => $file['seedCounts'],
            'seedFilter' => $file['filter'],
            // Les décisions récentes accompagnent la file plutôt que l'accueil
            // de la modération : c'est ici qu'on tranche, c'est donc ici que
            // savoir ce qui vient d'être tranché sert à quelque chose.
            'recent' => $this->log->recent(8),
        ]);
    }

    public function approve(Request $request): Response
    {
        $torrentId = (int) $request->route('id');

        try {
            $this->validation->approve($torrentId, (int) $this->auth->id());
        } catch (ForbiddenException $refus) {
            // « Soit tu seed, soit on valide pas » : le service refuse tant
            // qu'aucun seed de l'auteur n'est visible sur le tracker.
            $this->flash('error', $refus->getMessage());

            return $this->redirect('/moderation/torrents');
        }

        // Le tracker connaissait déjà le torrent (en attente, pour la preuve
        // de seed) : on re-synchronise pour qu'il voie les flags à jour —
        // notamment `is_public` et `is_freeleech`, qui changent de sens une
        // fois la publication en ligne.
        $this->actions->registerWithTracker($torrentId);

        // La fiche devient publique : ses compteurs d'essaim doivent être
        // justes dès cet instant — pairs du tracker interne (le seed prouvé de
        // l'auteur) et, si la publication vient d'un tracker public, relevé
        // immédiat de ses seedeurs d'origine.
        $this->swarm->refreshForTorrent($torrentId);

        $this->flash('success', 'Torrent mis en ligne.');

        return $this->redirect('/moderation/torrents');
    }

    public function reject(Request $request): Response
    {
        $this->validation->reject(
            (int) $request->route('id'),
            (int) $this->auth->id(),
            (string) $request->string('reason'),
        );
        $this->flash('success', 'Torrent refusé.');

        return $this->redirect('/moderation/torrents');
    }

    /**
     * Validation en masse : approuve tous les torrents sélectionnés qui ont
     * une preuve de seed. Ceux qui échouent sont comptés séparément.
     */
    public function bulkApprove(Request $request): Response
    {
        $ids = $this->extractIds($request);
        $staffId = (int) $this->auth->id();

        if ($ids === []) {
            $this->flash('error', 'Aucun torrent sélectionné.');
            return $this->redirect('/moderation/torrents');
        }

        $approved = 0;
        $skipped = 0;

        foreach ($ids as $torrentId) {
            try {
                $this->validation->approve($torrentId, $staffId);
                $this->actions->registerWithTracker($torrentId);
                $this->swarm->refreshForTorrent($torrentId);
                $approved++;
            } catch (ForbiddenException) {
                $skipped++;
            }
        }

        if ($approved > 0 && $skipped > 0) {
            $this->flash('success', sprintf('%d mis en ligne, %d ignoré(s) sans seed.', $approved, $skipped));
        } elseif ($approved > 0) {
            $this->flash('success', sprintf('%d torrent(s) mis en ligne.', $approved));
        } else {
            $this->flash('error', 'Aucun torrent n\'a pu être validé (preuve de seed manquante).');
        }

        return $this->redirect('/moderation/torrents');
    }

    /**
     * Refus en masse : rejette tous les torrents sélectionnés avec un motif
     * commun transmis à chaque auteur.
     */
    public function bulkReject(Request $request): Response
    {
        $ids = $this->extractIds($request);
        $staffId = (int) $this->auth->id();
        $reason = trim((string) $request->string('reason'));

        if ($ids === []) {
            $this->flash('error', 'Aucun torrent sélectionné.');
            return $this->redirect('/moderation/torrents');
        }

        $count = 0;
        foreach ($ids as $torrentId) {
            $this->validation->reject($torrentId, $staffId, $reason);
            $count++;
        }

        $this->flash('success', sprintf('%d torrent(s) refusé(s).', $count));

        return $this->redirect('/moderation/torrents');
    }

    /**
     * Extrait les identifiants de torrents depuis le formulaire.
     *
     * @return array<int, int>
     */
    private function extractIds(Request $request): array
    {
        $raw = $request->input('torrent_ids');
        $ids = [];

        if (is_array($raw)) {
            foreach ($raw as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
