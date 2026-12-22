<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\CorrectionRequestService;

/**
 * « Demander une correction » depuis la file de validation.
 *
 * Reçoit les publications cochées et un mot d'introduction facultatif ; le
 * service envoie un message par auteur. Les publications restent en attente.
 */
final class CorrectionRequestController extends Controller
{
    private const INTRO_MAX = 500;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly CorrectionRequestService $corrections,
    ) {
        parent::__construct($view, $session);
    }

    public function send(Request $request): Response
    {
        $raw = $request->input('torrent_ids');
        $ids = is_array($raw)
            ? array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)))
            : [];

        if ($ids === []) {
            $this->flash('error', 'Aucun torrent sélectionné.');

            return $this->backToList($request, '/moderation/torrents');
        }

        $intro = mb_substr(trim((string) $request->string('intro')), 0, self::INTRO_MAX);
        $bilan = $this->corrections->send((int) $this->auth->id(), $ids, $intro);

        $this->flash(
            $bilan['authors'] > 0 ? 'success' : 'error',
            $this->summary($bilan),
        );

        return $this->backToList($request, '/moderation/torrents');
    }

    /** @param array{authors: int, torrents: int, skipped: int, blocked: int} $bilan */
    private function summary(array $bilan): string
    {
        if ($bilan['authors'] === 0) {
            return 'Aucun message envoyé : rien à signaler sur la sélection (ajoute un mot d\'introduction pour écrire quand même).';
        }

        $texte = sprintf(
            '%d message(s) envoyé(s) pour %d torrent(s). Ils restent en attente.',
            $bilan['authors'],
            $bilan['torrents'],
        );

        if ($bilan['skipped'] > 0) {
            $texte .= sprintf(' %d écarté(s) : rien à signaler ou déjà traités.', $bilan['skipped']);
        }

        if ($bilan['blocked'] > 0) {
            $texte .= sprintf(' %d auteur(s) injoignable(s) (messagerie bloquée).', $bilan['blocked']);
        }

        return $texte;
    }
}
