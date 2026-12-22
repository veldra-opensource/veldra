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

/**
 * « Fiches à vérifier » : torrents déjà en ligne dont le titre contredit la fiche.
 */
final class PublishedSheetController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly PublishedSheetAuditService $audit,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $auteur = $request->query('auteur', '');
        $resultat = $this->audit->page(
            max(1, (int) $request->query('page', 1)),
            self::PER_PAGE,
            is_string($auteur) ? mb_substr(trim($auteur), 0, 50) : '',
        );

        return $this->render('moderation.sheets', [
            'title' => 'Fiches à vérifier',
            'active' => 'published-sheets',
            'items' => $resultat['items'],
            'total' => $resultat['total'],
            'page' => $resultat['page'],
            'pages' => $resultat['pages'],
            'authorFilter' => $resultat['author'],
            'authors' => $resultat['authors'],
            'fixable' => $resultat['fixable'],
        ]);
    }

    /** Renomme un torrent en ligne : le titre précédent est journalisé. */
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

        return $this->backToList($request, '/moderation/fiches');
    }

    /** Récapitulatif envoyé en message privé à l'auteur du filtre en cours. */
    public function notify(Request $request): Response
    {
        $auteur = mb_substr(trim((string) $request->string('auteur')), 0, 50);
        $resultat = $this->audit->recap((int) $this->auth->id(), $auteur, mb_substr((string) $request->string('intro'), 0, 500));

        match ($resultat['status']) {
            PublishedSheetAuditService::SENT => $this->flash('success', sprintf('Message envoyé : %d torrent(s) récapitulé(s) à l’auteur.', $resultat['torrents'])),
            PublishedSheetAuditService::BLOCKED => $this->flash('error', 'Cet auteur ne reçoit pas de messages (messagerie bloquée ou fermée) : rien n’a été envoyé.'),
            default => $this->flash('error', 'Rien à envoyer : cet auteur n’a plus de torrent à vérifier.'),
        };

        return $this->backToList($request, '/moderation/fiches');
    }

    public function alignMany(Request $request): Response
    {
        $raw = $request->input('torrent_ids');
        $ids = is_array($raw)
            ? array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)))
            : [];

        if ($ids === []) {
            $this->flash('error', 'Aucun torrent sélectionné.');

            return $this->backToList($request, '/moderation/fiches');
        }

        $bilan = $this->audit->alignMany($ids, (int) $this->auth->id());
        $texte = sprintf('%d fiche(s) corrigée(s).', $bilan['aligned']);

        if ($bilan['nothing'] > 0) {
            $texte .= sprintf(' %d laissée(s) telle(s) quelle(s) : titre ambigu, déjà d’accord, ou plus en ligne.', $bilan['nothing']);
        }

        $this->flash($bilan['aligned'] > 0 ? 'success' : 'error', $texte);

        return $this->backToList($request, '/moderation/fiches');
    }
}
