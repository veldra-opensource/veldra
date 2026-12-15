<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\Community\ContentRequestService;

/**
 * Demandes de contenu ouvertes, pour que Veldra Upload propose d'y répondre.
 *
 * Même portée que la publication. Le demandeur n'est jamais renvoyé : une
 * demande anonyme doit le rester. Le `id` renvoyé se passe tel quel dans le
 * champ `request_id` de l'envoi.
 */
final class OpenRequestsController
{
    public function __construct(
        private readonly ApiContext $context,
        private readonly ContentRequestService $requests,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->context->requireUserId();

        if (!$this->context->hasScope(ApiTokenService::SCOPE_UPLOAD)) {
            return new JsonResponse(['error' => 'portee_insuffisante', 'scope' => ApiTokenService::SCOPE_UPLOAD], 403);
        }

        return new JsonResponse([
            'requests' => array_map(
                static fn (array $demande): array => [
                    'id' => (int) $demande['id'],
                    'title' => (string) $demande['title'],
                    'year' => $demande['year'] === null ? null : (int) $demande['year'],
                    'resolution' => $demande['resolution'],
                    'bounty' => (int) $demande['bounty'],
                    'votes' => (int) $demande['vote_count'],
                    'tmdb_id' => $demande['tmdb_id'] === null ? null : (int) $demande['tmdb_id'],
                    'tmdb_type' => $demande['tmdb_type'],
                ],
                $this->requests->openChoices(),
            ),
        ]);
    }
}
