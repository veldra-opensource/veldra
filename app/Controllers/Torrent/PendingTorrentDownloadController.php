<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Support\Attachment;
use AtlasTorrent\Support\ZipWriter;

/**
 * Récupération, par leur auteur, des .torrent de ses envois en attente.
 */
final class PendingTorrentDownloadController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentActionService $actions,
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Fichier .torrent d'un de ses propres envois en attente.
     *
     * Un envoi bloqué faute de seed se débloque en remettant le fichier dans
     * son client : encore faut-il pouvoir le récupérer.
     */
    public function downloadPending(Request $request): Response
    {
        $metainfo = $this->actions->pendingMetainfo((int) $request->route('id'), (int) $this->auth->id());

        return new Response($metainfo['content'], 200, Attachment::headers(
            $metainfo['filename'],
            'application/x-bittorrent',
            strlen($metainfo['content']),
        ));
    }

    /**
     * Tous ses envois en attente, en une archive.
     *
     * Reprendre vingt torrents un par un décourage ; l'archive se glisse d'un
     * bloc dans le client BitTorrent.
     */
    public function downloadPendingArchive(): Response
    {
        $userId = (int) $this->auth->id();
        $archive = new ZipWriter();

        foreach ($this->publications->ownUnpublished($userId) as $envoi) {
            if (($envoi['status'] ?? '') !== 'pending') {
                continue;
            }

            // Un torrent retiré entre l'affichage de la page et le clic ne doit
            // pas faire échouer toute l'archive.
            try {
                $metainfo = $this->actions->pendingMetainfo((int) $envoi['id'], $userId);
            } catch (NotFoundException) {
                continue;
            }

            $archive->add($metainfo['filename'], $metainfo['content']);
        }

        if ($archive->isEmpty()) {
            $this->flash('danger', 'Aucun envoi en attente à télécharger.');

            return $this->redirect('/upload#mes-envois');
        }

        $contenu = $archive->build();

        return new Response($contenu, 200, Attachment::headers(
            'veldra-envois-en-attente.zip',
            'application/zip',
            strlen($contenu),
        ));
    }
}
