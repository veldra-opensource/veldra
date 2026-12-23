<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\PublishedSheetAuditService;
use AtlasTorrent\Services\Torrent\UnconvertedTitleService;

/**
 * « Titres non convertis » : fiches reprises dont le titre n'est pas encore à la convention.
 */
final class UnconvertedTitleController extends Controller
{
    private const PER_PAGE = 30;
    private const PATH = '/moderation/fiches/titres';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly UnconvertedTitleService $titles,
        private readonly PublishedSheetAuditService $audit,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $members = $this->titles->members();
        $requested = (int) $request->query('membre', 0);
        $ids = array_column($members, 'id');
        $memberId = in_array($requested, $ids, true) ? $requested : ($ids[0] ?? 0);
        $result = $memberId > 0
            ? $this->titles->forMember($memberId, max(1, (int) $request->query('page', 1)), self::PER_PAGE)
            : ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'toFix' => 0, 'toCheck' => 0];

        return $this->render('moderation.unconverted-titles', [
            'title' => 'Titres non convertis',
            'active' => 'published-sheets',
            'members' => $members,
            'memberId' => $memberId,
        ] + $result);
    }

    /** Renomme une fiche reprise : le titre précédent est journalisé. */
    public function rename(Request $request): Response
    {
        $resultat = $this->audit->rename(
            (int) $request->route('id'),
            (string) $request->string('previous'),
            (string) $request->string('title'),
            (int) $this->auth->id(),
        );

        match ($resultat) {
            PublishedSheetAuditService::RENAMED => $this->flash('success', 'Titre corrigé.'),
            PublishedSheetAuditService::TAKEN => $this->flash('error', 'Un autre torrent porte déjà ce titre : rien n’est changé.'),
            PublishedSheetAuditService::INVALID => $this->flash('error', 'Le titre est vide ou dépasse 255 caractères.'),
            PublishedSheetAuditService::GONE => $this->flash('error', 'Ce torrent n’est plus en ligne.'),
            PublishedSheetAuditService::STALE => $this->flash('error', 'Quelqu’un a modifié ce titre entre-temps : rechargez la page pour voir le titre actuel.'),
            default => $this->flash('error', 'Le titre est identique à l’actuel : modifiez-le dans le champ avant de cliquer sur « Renommer ».'),
        };

        return $this->backToList($request, self::PATH);
    }
}
