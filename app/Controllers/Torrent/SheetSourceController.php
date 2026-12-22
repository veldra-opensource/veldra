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
            SheetSourceAlignService::ALIGNED => $this->flash('success', 'Fiche corrigée : la source est maintenant « ' . $resultat['to'] . ' ».' . ($resultat['released'] ? ' La demande de correction est levée.' : '')),
            SheetSourceAlignService::GONE => $this->flash('error', 'Cette publication n’est plus en attente.'),
            default => $resultat['released']
                ? $this->flash('success', 'Titre et fiche s’accordent déjà : la demande de correction est levée.')
                : $this->flash('error', 'La fiche n’a pas été modifiée : le titre et la fiche s’accordent déjà, ou le titre ne tranche pas.'),
        };

        return $this->backToList($request, '/moderation/torrents');
    }

    /** Même geste sur toute la sélection de la file. */
    public function alignMany(Request $request): Response
    {
        $raw = $request->input('torrent_ids');
        $ids = is_array($raw)
            ? array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)))
            : [];

        if ($ids === []) {
            $this->flash('error', 'Aucun torrent sélectionné.');

            return $this->backToList($request, '/moderation/torrents');
        }

        $bilan = $this->alignment->alignMany($ids, (int) $this->auth->id());
        $texte = sprintf('%d fiche(s) corrigée(s).', $bilan['aligned']);

        if ($bilan['released'] > 0) {
            $texte .= sprintf(' %d publication(s) quittent « Correction demandée » : plus rien à corriger.', $bilan['released']);
        }

        if ($bilan['nothing'] + $bilan['gone'] > 0) {
            $texte .= sprintf(' %d laissée(s) telle(s) quelle(s) : titre et fiche s’accordent déjà, titre ambigu, ou publication plus en attente.', $bilan['nothing'] + $bilan['gone']);
        }

        $this->flash($bilan['aligned'] + $bilan['released'] > 0 ? 'success' : 'error', $texte);

        return $this->backToList($request, '/moderation/torrents');
    }
}
