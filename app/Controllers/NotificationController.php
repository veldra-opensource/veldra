<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\NotificationTargetChecker;

/**
 * Notifications : page complète et actions de lecture.
 */
final class NotificationController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly NotificationService $notifications,
        private readonly NotificationTargetChecker $targets,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $page = max(1, $request->integer('page', 1) ?? 1);
        // Sans ce filtre, quelques non lues anciennes restent introuvables
        // derriere des milliers de notifications triees par date, et la
        // pastille de la cloche ne redescend jamais.
        $unreadOnly = $request->input('filtre') === 'non-lues';

        return $this->render('notifications.index', [
            'title' => 'Notifications',
            'active' => 'notifications',
            'pagination' => $this->notifications->paginated((int) $this->auth->id(), $page, 20, $unreadOnly),
        ]);
    }

    public function markRead(Request $request): Response
    {
        $userId = (int) $this->auth->id();

        if (!$this->notifications->markRead((int) $request->route('id'), $userId)) {
            throw new NotFoundException();
        }

        // La cloche marque une notification sans quitter la page : elle a besoin
        // du compteur à jour, pas d'une redirection qui refermerait le panneau.
        if ($request->expectsJson()) {
            return $this->json(['ok' => true, 'unread' => $this->notifications->unreadCount($userId)]);
        }

        return $this->back($request, '/notifications');
    }

    public function markAllRead(Request $request): Response
    {
        $this->notifications->markAllRead((int) $this->auth->id());

        return $this->back($request, '/notifications');
    }

    public function deleteAll(Request $request): Response
    {
        $this->notifications->deleteAll((int) $this->auth->id());

        return $this->back($request, '/notifications');
    }

    /**
     * Marque comme lue puis redirige vers le contenu, pour la cloche.
     */
    public function readAndGo(Request $request): Response
    {
        $url = $this->notifications->urlOf((int) $request->route('id'), (int) $this->auth->id());

        if ($url === null) {
            throw new NotFoundException();
        }

        $this->notifications->markRead((int) $request->route('id'), (int) $this->auth->id());

        // Contenu supprimé depuis : on ramène à la liste avec une explication
        // plutôt que sur une page 404.
        if ($this->targets->isGone($url)) {
            $this->flash('info', 'Ce contenu n’existe plus : il a été supprimé ou retiré.');

            return $this->redirect('/notifications');
        }

        return $this->redirect($url);
    }
}
