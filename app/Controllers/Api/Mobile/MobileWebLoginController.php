<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api\Mobile;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\PhoneLoginService;

/**
 * Connexion au site confirmée depuis l'application.
 *
 * L'application, connectée, scanne le QR code affiché par le navigateur
 * (`veldra-web:…`) et approuve. Le membre doit avoir activé la fonction dans
 * Paramètres → Sécurité ; sinon la demande reste sans effet.
 */
final class MobileWebLoginController
{
    private const MAX_ATTEMPTS = 10;

    public function __construct(
        private readonly ApiContext $context,
        private readonly PhoneLoginService $phoneLogin,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function approve(Request $request): Response
    {
        $userId = $this->context->requireUserId();
        $cle = 'phone-login:approve:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::MAX_ATTEMPTS)) {
            return new JsonResponse(['error' => 'trop_de_tentatives', 'message' => 'Trop de tentatives. Réessayez dans quelques minutes.'], 429);
        }

        if (!$this->phoneLogin->isEnabled($userId)) {
            return new JsonResponse([
                'error' => 'fonction_desactivee',
                'message' => 'Activez d’abord la connexion par téléphone dans Paramètres → Sécurité sur le site.',
            ], 403);
        }

        if (!$this->phoneLogin->approve($userId, $request->string('code'), $request->string('number'))) {
            $this->limiter->hit($cle, 900);

            if ($this->phoneLogin->numberRequired()) {
                return new JsonResponse(['error' => 'code_invalide', 'message' => 'Ce code a expiré, a déjà servi, ou le nombre saisi ne correspond pas à celui de la page.'], 422);
            }

            return new JsonResponse(['error' => 'code_invalide', 'message' => 'Ce code a expiré ou a déjà servi. Rechargez la page de connexion.'], 422);
        }

        return new JsonResponse(['approved' => true]);
    }
}
