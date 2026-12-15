<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Community\ContentRequestCommunityService;
use AtlasTorrent\Services\PermissionService;

/**
 * Votes et commentaires des demandes de contenu.
 */
final class ContentRequestCommunityController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly ContentRequestCommunityService $community,
        private readonly PermissionService $permissions,
    ) {
        parent::__construct($view, $session);
    }

    public function vote(Request $request): Response
    {
        $requestId = (int) $request->route('id');

        if ($this->community->toggleVote($requestId, (int) $this->auth->id()) === null) {
            $this->flash('danger', 'Vote impossible : demande ouverte d\'un autre membre uniquement.');
        }

        return $this->redirect('/demandes/' . $requestId);
    }

    public function comment(Request $request): Response
    {
        $requestId = (int) $request->route('id');
        $data = $this->validate($request, ['content' => 'required|string|max:2000']);

        if (!$this->community->addComment($requestId, (int) $this->auth->id(), (string) $data['content'])) {
            throw new NotFoundException();
        }

        $this->flash('success', 'Commentaire ajouté.');

        return $this->redirect('/demandes/' . $requestId . '#commentaires');
    }

    public function deleteComment(Request $request): Response
    {
        $requestId = (int) $request->route('id');
        $staff = $this->permissions->has((int) $this->auth->id(), 'torrent.validate');

        if (!$this->community->deleteComment((int) $request->route('commentId'), $requestId, (int) $this->auth->id(), $staff)) {
            throw new NotFoundException();
        }

        $this->flash('success', 'Commentaire supprimé.');

        return $this->redirect('/demandes/' . $requestId . '#commentaires');
    }
}
