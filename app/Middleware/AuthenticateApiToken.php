<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\ApiTokenService;

/**
 * Authentifie une requête `/api/v1` par jeton personnel.
 *
 * Le jeton remplace le couple mot de passe + code secret : une application
 * agit au nom d'un membre sans jamais connaître ses secrets, et le membre peut
 * la couper sans rien changer d'autre.
 *
 * Rien ne passe par la session : une API qui accepterait le cookie du
 * navigateur serait vulnérable aux requêtes déclenchées depuis un autre site.
 * Le jeton, lui, doit être présenté explicitement.
 *
 * Les erreurs répondent en JSON — un appelant automatique ne sait pas lire une
 * page d'erreur HTML.
 */
final class AuthenticateApiToken
{
    /** Requêtes autorisées par minute et par compte. */
    private const PAR_MINUTE = 5000;

    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly RateLimiter $limiter,
        private readonly ApiContext $context,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $token = $this->token($request);

        if ($token === null) {
            return $this->refus(401, 'jeton_manquant', 'Présentez un jeton dans l\'en-tête Authorization.');
        }

        $resolved = $this->tokens->resolve($token);

        if ($resolved === null) {
            return $this->refus(401, 'jeton_invalide', 'Ce jeton est inconnu ou révoqué.');
        }

        // Quota partagé par les jetons du même compte, indépendamment de l'adresse IP.
        $userId = $resolved['user_id'];
        $cle = 'api:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::PAR_MINUTE)) {
            return new Response(
                json_encode([
                    'error' => 'trop_de_requetes',
                    'message' => 'Trop de requêtes : réessayez dans une minute.',
                    'limit_per_minute' => self::PAR_MINUTE,
                    'retry_after' => 60,
                ], JSON_UNESCAPED_UNICODE) ?: '{}',
                429,
                ['Content-Type' => 'application/json; charset=utf-8', 'Retry-After' => '60'],
            );
        }

        $this->limiter->hit($cle, 60);
        $this->context->bind($userId, $resolved['scopes']);

        return $next($request);
    }

    /**
     * Lit le jeton dans `Authorization: Bearer …`, ou à défaut dans un en-tête
     * dédié — certains clients ne permettent pas de fixer `Authorization`.
     *
     * Torznab (Radarr/Sonarr) envoie le jeton dans le paramètre `apikey` de
     * l'URL : aucun autre moyen n'est prévu par le protocole. On l'accepte
     * uniquement pour cette raison, sans jamais l'enregistrer dans un log.
     */
    private function token(Request $request): ?string
    {
        $entete = trim((string) $request->header('Authorization'));

        if (stripos($entete, 'Bearer ') === 0) {
            return trim(substr($entete, 7));
        }

        if ($request->isMethod('POST') && in_array($request->path(), ['/api/v1/torrents', '/api/v1/torrents/en-attente'], true)) {
            return null;
        }

        $direct = trim((string) $request->header('X-Api-Token'));

        if ($direct !== '') {
            return $direct;
        }

        // Torznab : Radarr et Sonarr passent la clé dans l'URL, pas dans un
        // en-tête — le protocole ne prévoit rien d'autre.
        $apikey = trim((string) $request->query('apikey'));

        return $apikey === '' ? null : $apikey;
    }

    private function refus(int $status, string $code, string $message): Response
    {
        return new Response(
            json_encode(['error' => $code, 'message' => $message], JSON_UNESCAPED_UNICODE) ?: '{}',
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }
}
