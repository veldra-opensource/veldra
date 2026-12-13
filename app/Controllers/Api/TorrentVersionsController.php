<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\Torrent\ExistingVersionsService;

/**
 * Versions déjà présentes pour une œuvre, avant de publier.
 *
 * Veldra Upload l'interroge après avoir identifié la fiche TMDB, pour montrer
 * ce qui existe et prévenir d'un doublon avant l'envoi. Même portée que la
 * publication : seul un jeton autorisé à publier a besoin de cette liste.
 * L'auteur des torrents n'est jamais renvoyé.
 */
final class TorrentVersionsController
{
    public function __construct(
        private readonly ApiContext $context,
        private readonly ExistingVersionsService $versions,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->context->requireUserId();

        if (!$this->context->hasScope(ApiTokenService::SCOPE_UPLOAD)) {
            return new JsonResponse(['error' => 'portee_insuffisante', 'scope' => ApiTokenService::SCOPE_UPLOAD], 403);
        }

        $tmdbId = $request->integer('tmdb_id');

        if ($tmdbId === null || $tmdbId <= 0) {
            return new JsonResponse(['error' => 'tmdb_id_requis'], 422);
        }

        $type = $request->string('tmdb_type');
        $type = in_array($type, ['movie', 'tv'], true) ? $type : null;

        return new JsonResponse([
            'tmdb_id' => $tmdbId,
            'tmdb_type' => $type,
            'versions' => $this->versions->forWork($tmdbId, $type),
        ]);
    }
}
