<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\Torrent\PendingQueueService;
use AtlasTorrent\Services\Torrent\TitleAndPublishService;
use AtlasTorrent\Services\Torrent\TitleCorrectionService;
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
        private readonly TitleCorrectionService $titles,
        private readonly TitleAndPublishService $titleAndPublish,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        // Les publications dont l'auteur seede passent en tête : ce sont les
        // seules que le staff peut mettre en ligne tout de suite.
        $filter = $request->query('seed', '');
        $auteur = $request->query('auteur', '');
        $file = $this->queue->page(
            max(1, (int) $request->query('page', 1)),
            self::PER_PAGE,
            is_string($filter) ? $filter : '',
            is_string($auteur) ? mb_substr(trim($auteur), 0, 50) : '',
        );

        // La file est ouverte : toutes les alertes « torrent à valider »,
        // qui menaient ici, sont vues.
        $this->notifications->markQueueSeen((int) $this->auth->id(), 'torrent.submitted');
        $this->notifications->markQueueSeen((int) $this->auth->id(), 'torrent.possible_duplicate');
        $this->notifications->markQueueSeen((int) $this->auth->id(), 'torrent.correction_done');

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
            'authorFilter' => $file['author'],
            'authors' => $file['authors'],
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

            return $this->backToList($request, '/moderation/torrents');
        }

        $this->afterPublication($torrentId);
        $this->flash('success', 'Torrent mis en ligne.');

        return $this->backToList($request, '/moderation/torrents');
    }

    /** Applique le titre conseillé puis met en ligne, en un seul geste. */
    public function applyTitleAndApprove(Request $request): Response
    {
        $torrentId = (int) $request->route('id');
        $resultat = $this->titleAndPublish->run($torrentId, (int) $this->auth->id());

        switch ($resultat['status']) {
            case TitleAndPublishService::PUBLISHED:
                $this->afterPublication($torrentId);
                $this->flash('success', 'Titre corrigé et torrent mis en ligne.');
                break;
            case TitleAndPublishService::TITLE_TAKEN:
                $this->flash('error', 'Un autre torrent porte déjà le titre conseillé : rien n’est publié, à corriger à la main.');
                break;
            case TitleAndPublishService::NOT_PUBLISHED:
                $this->flash('error', 'Titre corrigé, mais pas mis en ligne : ' . (string) $resultat['detail']);
                break;
            case TitleAndPublishService::GONE:
                $this->flash('error', 'Cette publication n’est plus en attente.');
                break;
            default:
                $this->flash('error', 'Le titre n’a pas pu être corrigé : il a changé ou n’a plus besoin de l’être. Rien n’est publié.');
        }

        return $this->backToList($request, '/moderation/torrents');
    }

    /** Suites d'une mise en ligne : tracker et compteurs d'essaim. */
    private function afterPublication(int $torrentId): void
    {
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
    }

    /** Remplace le titre d'une publication en attente par le titre conseillé. */
    public function applyTitle(Request $request): Response
    {
        $resultat = $this->titles->applyByModerator((int) $request->route('id'), (int) $this->auth->id());

        match ($resultat) {
            TitleCorrectionService::APPLIED => $this->flash('success', 'Titre corrigé.'),
            TitleCorrectionService::TAKEN => $this->flash('error', 'Un autre torrent porte déjà le titre conseillé : à corriger à la main.'),
            TitleCorrectionService::GONE => $this->flash('error', 'Cette publication n’est plus en attente.'),
            default => $this->flash('error', 'Le titre n’a pas pu être corrigé : il a changé ou n’a plus besoin de l’être.'),
        };

        return $this->backToList($request, '/moderation/torrents');
    }

    /** Titre saisi à la main par le modérateur, sur une publication en attente. */
    public function renameTitle(Request $request): Response
    {
        $resultat = $this->titles->renameByModerator(
            (int) $request->route('id'),
            (string) $request->string('previous'),
            (string) $request->string('title'),
            (int) $this->auth->id(),
        );

        match ($resultat) {
            TitleCorrectionService::RENAMED => $this->flash('success', 'Titre corrigé.'),
            TitleCorrectionService::TAKEN => $this->flash('error', 'Un autre torrent porte déjà ce titre : rien n’est changé.'),
            TitleCorrectionService::INVALID => $this->flash('error', 'Le titre est vide ou dépasse 255 caractères.'),
            TitleCorrectionService::GONE => $this->flash('error', 'Cette publication n’est plus en attente.'),
            TitleCorrectionService::STALE => $this->flash('error', 'L’auteur a modifié ce titre entre-temps : rechargez la page pour voir le titre actuel.'),
            default => $this->flash('error', 'Le titre est identique à l’actuel : modifiez-le dans le champ avant de cliquer sur « Renommer ».'),
        };

        return $this->backToList($request, '/moderation/torrents');
    }

    public function reject(Request $request): Response
    {
        $this->validation->reject(
            (int) $request->route('id'),
            (int) $this->auth->id(),
            (string) $request->string('reason'),
        );
        $this->flash('success', 'Torrent refusé.');

        return $this->backToList($request, '/moderation/torrents');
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
            return $this->backToList($request, '/moderation/torrents');
        }

        $approved = 0;
        $skipped = 0;
        $disparus = 0;

        foreach ($ids as $torrentId) {
            try {
                $this->validation->approve($torrentId, $staffId);
                $this->actions->registerWithTracker($torrentId);
                $this->swarm->refreshForTorrent($torrentId);
                $approved++;
            } catch (ForbiddenException) {
                $skipped++;
            } catch (NotFoundException) {
                // Déjà traité entre l'affichage de la file et l'envoi — par
                // un autre modérateur, ou par soi-même dans un autre onglet.
                // Sans cette prise, la page d'erreur emportait tout le lot :
                // les torrents suivants n'étaient jamais examinés et le staff
                // se retrouvait devant un 404 sans savoir ce qui avait abouti.
                $disparus++;
            }
        }

        $this->reportBulk($approved, 'mis en ligne', $skipped, 'ignoré(s) sans seed', $disparus);

        return $this->backToList($request, '/moderation/torrents');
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
            return $this->backToList($request, '/moderation/torrents');
        }

        $count = 0;
        $disparus = 0;

        foreach ($ids as $torrentId) {
            try {
                $this->validation->reject($torrentId, $staffId, $reason);
                $count++;
            } catch (NotFoundException) {
                $disparus++;
            }
        }

        $this->reportBulk($count, 'refusé(s)', 0, '', $disparus);

        return $this->backToList($request, '/moderation/torrents');
    }

    /**
     * Rend compte d'un traitement en masse, y compris quand rien n'a abouti.
     *
     * Le staff travaille sur une file qui bouge : savoir combien sont passés,
     * combien ont été écartés et combien avaient déjà été traités ailleurs
     * vaut mieux qu'un message unique qui laisse deviner.
     */
    private function reportBulk(
        int $faits,
        string $libelle,
        int $ecartes,
        string $libelleEcartes,
        int $disparus,
    ): void {
        $parties = [];

        if ($faits > 0) {
            $parties[] = sprintf('%d %s', $faits, $libelle);
        }

        if ($ecartes > 0 && $libelleEcartes !== '') {
            $parties[] = sprintf('%d %s', $ecartes, $libelleEcartes);
        }

        if ($disparus > 0) {
            $parties[] = sprintf('%d déjà traité(s) entre-temps', $disparus);
        }

        if ($faits > 0) {
            $this->flash('success', ucfirst(implode(', ', $parties)) . '.');

            return;
        }

        $this->flash(
            'error',
            $parties === []
                ? 'Aucun torrent traité.'
                : ucfirst(implode(', ', $parties)) . '. Aucun n’a abouti.',
        );
    }

    /**
     * Retour à la file pour les adresses qui ne répondent qu'en POST.
     *
     * Recharger la page après un traitement en masse, ou y revenir par
     * l'historique, affichait « page introuvable » — alors que la file, elle,
     * existe toujours et montre ce qu'il reste à faire.
     */
    public function backToQueue(): Response
    {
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

        // Le formulaire de refus envoie la liste en une chaîne « 12,15,18 ».
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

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
