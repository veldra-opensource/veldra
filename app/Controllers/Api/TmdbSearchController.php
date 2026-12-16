<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\Torrent\TorrentSuggestionService;

/** Recherche les fiches TMDB pour la préparation d’un dépôt dans Veldra Upload. */
final class TmdbSearchController
{
    public function __construct(
        private readonly ApiContext $context,
        private readonly RateLimiter $limiter,
        private readonly TorrentSuggestionService $suggestions,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $this->context->requireUserId();
        if (!$this->context->hasScope(ApiTokenService::SCOPE_UPLOAD)) {
            return new JsonResponse(['error' => 'portee_insuffisante', 'scope' => ApiTokenService::SCOPE_UPLOAD], 403);
        }

        $title = trim($request->string('q'));
        $kind = $request->string('tmdb_type');
        if ($title === '' || strlen($title) > 1020 || !in_array($kind, ['movie', 'tv'], true)) {
            return new JsonResponse(['error' => 'recherche_tmdb_invalide'], 422);
        }

        $key = 'api-tmdb-search:' . $userId;
        if ($this->limiter->tooManyAttempts($key, 15)) {
            return new JsonResponse(['error' => 'trop_de_recherches'], 429, ['Retry-After' => '60']);
        }
        $this->limiter->hit($key, 60);

        $results = [];
        foreach ($this->suggestions->suggest($title, $kind === 'tv' ? 'series' : 'films', $kind) as $match) {
            if (($match['kind'] ?? null) === $kind && ($match['tmdb_id'] ?? 0) > 0) {
                $results[] = [
                    'id' => (int) $match['tmdb_id'],
                    'title' => (string) $match['title'],
                    'year' => $match['year'] ?? null,
                ];
            }
        }

        return new JsonResponse(['results' => $results]);
    }
}
