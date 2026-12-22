<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Services\Torrent\SheetDivergenceService;
use AtlasTorrent\Services\Torrent\TitleConventionChecker;

/**
 * Conseil de nommage affiché pendant la saisie du titre d'une publication.
 *
 * Tout se calcule ici, sans service externe, et rien n'est conservé (Zero Log).
 * Le conseil ne change jamais le titre : c'est le membre qui décide de
 * l'appliquer. Il signale aussi une contradiction entre le titre et la fiche
 * cochée (source, résolution), sans rien bloquer.
 */
final class TitleAdviceController extends Controller
{
    public function __construct(
        private readonly SheetDivergenceService $divergences,
    ) {
    }

    public function show(Request $request): Response
    {
        $titre = trim($request->string('title'));

        return new JsonResponse([
            'suggestion' => $titre === '' ? null : TitleConventionChecker::suggestion($titre),
            'missing' => TitleConventionChecker::sentence($titre),
            'divergences' => $this->divergences->mismatches(
                $titre,
                SheetDivergenceService::idsFromForm($request->all()['attributes'] ?? []),
            ),
        ]);
    }
}
