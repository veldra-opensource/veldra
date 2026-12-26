<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Api;

use AtlasTorrent\Controllers\Torrent\UploadController;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\VersionSlotTakenException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Services\Api\ApiContext;
use AtlasTorrent\Services\Api\TmdbEnrichment;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\Torrent\SwarmRefreshService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentScreenshotService;
use AtlasTorrent\Services\Torrent\UploadEligibilityService;
use Throwable;

/**
 * Reçoit une publication multipart au nom du porteur d’un jeton personnel.
 *
 * Trois verrous s'ajoutent à ceux du formulaire web : la fonction doit être
 * activée sur l'instance, le jeton doit porter la portée `upload`, et le
 * nombre d'envois par minute est plafonné par compte — un outil d'envoi en
 * masse qui s'emballe ne doit pas noyer la file de modération.
 */
final class TorrentSubmissionController
{
    /** Durée de la fenêtre de comptage des envois, en secondes. */
    private const WINDOW = 60;

    public function __construct(
        private readonly Config $config,
        private readonly ApiContext $context,
        private readonly UploadEligibilityService $eligibility,
        private readonly UploadController $upload,
        private readonly TorrentScreenshotService $screenshots,
        private readonly TorrentActionService $actions,
        private readonly SwarmRefreshService $swarm,
        private readonly RateLimiter $limiter,
        private readonly TmdbEnrichment $tmdb,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        return $this->submit($request, false);
    }

    public function storePending(Request $request): JsonResponse
    {
        return $this->submit($request, true);
    }

    private function submit(Request $request, bool $forcePending): JsonResponse
    {
        if ($this->config->get('app.api_torrent_submission', false) !== true) {
            return new JsonResponse(['error' => 'envoi_api_desactive'], 404);
        }

        $userId = $this->context->requireUserId();

        $publication = $this->eligibility->check($userId);

        // La portée vaut pour tous les comptes, staff compris : un jeton du
        // staff est le plus puissant de tous, c'est le dernier à dispenser.
        if (!$this->context->hasScope(ApiTokenService::SCOPE_UPLOAD)) {
            return new JsonResponse([
                'error' => 'portee_insuffisante',
                'scope' => ApiTokenService::SCOPE_UPLOAD,
                'message' => 'Ce jeton ne permet pas de publier. Dans Paramètres › Accès, cliquez sur '
                    . '« Autoriser la publication » à côté de ce jeton.',
            ], 403);
        }

        $limite = (int) $this->config->get('app.api_upload_per_minute', 10);
        $cle = 'api-upload:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, $limite)) {
            return new JsonResponse([
                'error' => 'trop_de_publications',
                'limit_per_minute' => $limite,
                'retry_after' => self::WINDOW,
                'message' => sprintf('Au plus %d publications par minute : patientez avant le prochain envoi.', $limite),
            ], 429, ['Retry-After' => (string) self::WINDOW]);
        }

        $this->limiter->hit($cle, self::WINDOW);

        // Même règle que le site : un « Nouveau membre » attend son passage
        // « Membre » (48 h d'ancienneté). La réponse dit combien de temps.
        if (!$publication['allowed']) {
            $codeErreur = $publication['reason'] === UploadEligibilityService::NEWCOMER
                ? 'nouveau_membre'
                : 'publication_interdite';

            return new JsonResponse([
                'error' => $codeErreur,
                'reason' => $publication['reason'],
                'message' => $publication['message'],
                'role' => $publication['role'],
                'available_at' => $publication['available_at'],
                'wait_seconds' => $publication['wait_seconds'],
            ], 403);
        }

        // Fiche TMDB demandée : interrogée avant la validation, pour qu'une
        // description laissée vide puisse être remplie par la fiche.
        $tmdb = $this->tmdb->requested($request)
            ? $this->tmdb->prepare($request, $userId)
            : ['overrides' => [], 'images' => [], 'report' => null];
        $extra = $tmdb['report'] === null ? [] : ['tmdb' => $tmdb['report']];

        try {
            $result = $this->upload->submit($request, $userId, $tmdb['overrides'], $forcePending);
        } catch (ValidationException $error) {
            return new JsonResponse(['error' => 'champs_invalides', 'fields' => $error->errors(), ...$extra], 422);
        } catch (DuplicateTorrentException $doublon) {
            return $this->duplicate($doublon, $userId);
        } catch (VersionSlotTakenException $prise) {
            // Même 409 que le doublon exact, un code distinct : le client sait
            // que le fichier est neuf mais que la place est prise.
            return new JsonResponse([
                'error' => 'version_existante',
                'message' => $prise->getMessage(),
                'existing' => ['id' => $prise->torrentId(), 'title' => $prise->title(), 'status' => $prise->torrentStatus()],
                ...$extra,
            ], 409);
        } catch (ForbiddenException $error) {
            return new JsonResponse(['error' => 'publication_interdite', 'message' => $error->getMessage()], 403);
        } catch (UploadException $error) {
            return new JsonResponse(['error' => 'envoi_invalide', 'message' => $error->getMessage(), ...$extra], 422);
        }

        $id = $result['id'];
        $warnings = [];
        try {
            $this->screenshots->append($id, $request->files('screenshots'));
        } catch (Throwable) {
            $warnings[] = 'captures_a_verifier';
        }
        if ($tmdb['images'] !== []) {
            try {
                $extra['tmdb']['images'] = $this->tmdb->attachImages($id, $tmdb['images']);
            } catch (Throwable) {
                $extra['tmdb']['images'] = 0;
                $warnings[] = 'affiches_tmdb_a_verifier';
            }
        }
        if ($tmdb['report'] !== null && $tmdb['report']['status'] !== 'applied') {
            $warnings[] = 'tmdb_non_applique';
        }
        try {
            $enregistre = $result['pending']
                ? $this->actions->registerPendingWithTracker($id)
                : $this->actions->registerWithTracker($id);
            if (!$enregistre) {
                $warnings[] = 'synchronisation_tracker_a_verifier';
            }
            $this->swarm->refreshForTorrent($id);
        } catch (Throwable) {
            $warnings[] = 'synchronisation_tracker_a_verifier';
        }

        return new JsonResponse(['id' => $id, 'status' => $result['pending'] ? 'pending' : 'active',
            'warnings' => $warnings, ...$extra], 201);
    }

    /**
     * Refus d'un doublon, avec de quoi décider sans nouvel appel.
     *
     * `is_own` dit si la publication existante vient du même compte : c'est le
     * cas d'un envoi réussi dont la réponse s'est perdue (délai dépassé, 502
     * du proxy). Le client peut alors la compter comme faite au lieu d'un échec.
     * Le formulaire web montre déjà la fiche existante à tout membre qui dépose
     * le même fichier : l'API n'en dit pas davantage.
     */
    private function duplicate(DuplicateTorrentException $doublon, int $userId): JsonResponse
    {
        return new JsonResponse([
            'error' => 'torrent_en_double',
            'message' => 'Ce torrent existe déjà sur le site (même info_hash).',
            'info_hash' => $doublon->infoHash(),
            'existing' => [
                'id' => $doublon->torrentId(),
                'title' => $doublon->title(),
                'status' => $doublon->torrentStatus(),
                'is_own' => $doublon->uploaderId() === $userId,
            ],
        ], 409);
    }
}
