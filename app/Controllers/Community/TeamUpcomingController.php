<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Community\TeamUpcomingService;

/**
 * Sorties annoncées par une team.
 *
 * Le droit d'écrire est vérifié par le service ; le contrôleur valide la
 * saisie et transforme un refus en bandeau sur la page de la team.
 */
final class TeamUpcomingController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TeamUpcomingService $upcoming,
    ) {
        parent::__construct($view, $session);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'title' => 'required|string|min:2|max:190',
            'note' => 'nullable|string|max:500',
            'planned_for' => 'nullable|date',
        ], [
            'title.required' => 'Indiquez ce que votre team prépare.',
            'planned_for.date' => 'La date annoncée n\'est pas lisible.',
        ]);

        $date = trim((string) ($data['planned_for'] ?? ''));
        $note = trim((string) ($data['note'] ?? ''));

        try {
            $this->upcoming->add(
                $this->slug($request),
                (int) $this->auth->id(),
                trim((string) $data['title']),
                $note === '' ? null : $note,
                $date === '' ? null : $date,
            );
            $this->flash('success', 'Sortie annoncée.');
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
        }

        return $this->toTeam($request);
    }

    public function destroy(Request $request): Response
    {
        try {
            $retiree = $this->upcoming->remove(
                $this->slug($request),
                (int) $this->auth->id(),
                (int) $request->route('id'),
            );
            $this->flash($retiree ? 'success' : 'danger', $retiree
                ? 'Annonce retirée.'
                : 'Cette annonce n\'existe plus.');
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
        }

        return $this->toTeam($request);
    }

    private function slug(Request $request): string
    {
        return (string) $request->route('slug');
    }

    private function toTeam(Request $request): Response
    {
        return $this->redirect('/teams/' . rawurlencode($this->slug($request)));
    }
}
