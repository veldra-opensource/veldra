<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\OwnUploadsRepository;
use AtlasTorrent\Services\AuthService;

/**
 * « Mes envois » : la liste privée de tout ce que le membre a uploadé.
 *
 * Contrairement au profil public, elle inclut les envois en attente et
 * refusés, et ne montre jamais ceux d'un autre membre. Une recherche par titre
 * et un filtre « sans seedeur » (celui vers lequel renvoie l'alerte d'essaim)
 * aident à retrouver une fiche à corriger.
 */
final class MyUploadsController extends Controller
{
    private const PER_PAGE = 25;

    /** Valeur du paramètre `filtre` pour n'afficher que les envois sans seedeur. */
    public const FILTER_NO_SEEDERS = 'sans-seedeur';

    private const SEARCH_MAX = 80;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly OwnUploadsRepository $uploads,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $userId = (int) $this->auth->id();
        $search = mb_substr(trim($request->string('q')), 0, self::SEARCH_MAX);
        $withoutSeeders = $request->string('filtre') === self::FILTER_NO_SEEDERS;

        $total = $this->uploads->count($userId, $search, $withoutSeeders);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1) ?? 1));

        return $this->render('torrents.mine', [
            'title' => 'Mes envois',
            'active' => 'upload',
            'uploads' => $this->uploads->paginate($userId, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $search, $withoutSeeders),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'search' => $search,
            'withoutSeeders' => $withoutSeeders,
        ]);
    }
}
