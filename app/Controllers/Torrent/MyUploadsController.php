<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\AuthService;

/**
 * « Mes envois » : la liste privée de tout ce que le membre a uploadé.
 *
 * Contrairement au profil public, elle inclut les envois en attente et
 * refusés, et ne montre jamais ceux d'un autre membre.
 */
final class MyUploadsController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentPublishRepository $publications,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $userId = (int) $this->auth->id();
        $total = $this->publications->countOwn($userId);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1) ?? 1));

        return $this->render('torrents.mine', [
            'title' => 'Mes envois',
            'active' => 'upload',
            'uploads' => $this->publications->paginateOwn($userId, self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }
}
