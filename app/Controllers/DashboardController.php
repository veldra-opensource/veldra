<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\DashboardService;
use AtlasTorrent\Repositories\TorrentPublishRepository;

/**
 * Tableau de bord : page d'arrivée après connexion.
 *
 * Centre de contrôle du compte — ratio, progression, activité, communauté.
 */
final class DashboardController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly DashboardService $dashboard,
        private readonly TorrentPublishRepository $publications,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        $user = $this->auth->user();

        // Le verrou global garantit déjà une session ouverte ; ce garde couvre
        // le cas limite d'un compte supprimé pendant la requête.
        if ($user === null) {
            throw new ForbiddenException();
        }

        return $this->render('dashboard.index', $this->dashboard->forUser($user) + [
            'title' => 'Tableau de bord',
            'active' => 'dashboard',
            'ownPendingCount' => $this->publications->countOwnPending($user->id),
        ]);
    }
}
