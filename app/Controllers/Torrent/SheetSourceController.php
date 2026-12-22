<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\SheetSourceAlignService;

/**
 * Geste de modération : aligner la Source de la fiche sur celle du titre.
 */
final class SheetSourceController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly SheetSourceAlignService $alignment,
    ) {
        parent::__construct($view, $session);
    }

    public function align(Request $request): Response
    {
        $resultat = $this->alignment->align((int) $request->route('id'), (int) $this->auth->id());

        match ($resultat['status']) {
            SheetSourceAlignService::ALIGNED => $this->flash('success', 'Fiche corrigée : la source est maintenant « ' . $resultat['to'] . ' ».'),
            SheetSourceAlignService::GONE => $this->flash('error', 'Cette publication n’est plus en attente.'),
            default => $this->flash('error', 'La fiche n’a pas été modifiée : le titre et la fiche s’accordent déjà, ou le titre ne tranche pas.'),
        };

        return $this->backToList($request, '/moderation/torrents');
    }
}
