<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\TorrentReopenService;

/**
 * Publications refusées, avec la possibilité de les remettre en attente.
 */
final class RefusedTorrentController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentReopenService $reopening,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $data = $this->reopening->page(max(1, (int) $request->query('page', 1)));

        return $this->render('moderation.refused', [
            'title' => 'Torrents refusés',
            'active' => 'torrent-queue',
            'items' => $data['items'],
            'page' => $data['page'],
            'pages' => $data['pages'],
            'total' => $data['total'],
        ]);
    }

    public function reopen(Request $request): Response
    {
        try {
            $this->reopening->reopen((int) $request->route('id'), (int) $this->auth->id());
            $this->flash('success', 'Torrent remis en attente : il repasse par la file de validation.');
        } catch (NotFoundException) {
            $this->flash('error', 'Ce torrent n’est plus un refus : rien n’a été changé.');
        }

        return $this->redirect('/moderation/torrents/refuses');
    }
}
