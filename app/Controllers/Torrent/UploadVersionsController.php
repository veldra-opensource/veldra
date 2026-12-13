<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Services\Torrent\ExistingVersionsService;

/**
 * Versions déjà présentes pour la fiche choisie, dans le formulaire d'upload.
 *
 * Même donnée que l'API (`/api/v1/torrents/existants`), servie ici à la
 * session du membre. L'accès est celui de la page d'upload : qui peut
 * publier peut voir ce qui existe. L'auteur des torrents n'est jamais renvoyé.
 */
final class UploadVersionsController
{
    public function __construct(private readonly ExistingVersionsService $versions)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $tmdbId = $request->integer('tmdb_id');

        if ($tmdbId === null || $tmdbId <= 0) {
            return new JsonResponse(['versions' => []]);
        }

        $type = $request->string('tmdb_type');

        return new JsonResponse([
            'versions' => $this->versions->forWork($tmdbId, in_array($type, ['movie', 'tv'], true) ? $type : null),
        ]);
    }
}
