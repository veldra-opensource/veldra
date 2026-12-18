<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Staff\WarningService;

/**
 * Avertissements émis par la modération (ANTI_ABUSE.md).
 *
 * Émission et levée sont deux permissions distinctes dans les faits mais la
 * même page ; le contrôleur ne fait que transmettre la décision au service,
 * qui vérifie la hiérarchie.
 */
final class WarningsController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly WarningService $warnings,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $data = $this->warnings->overview(
            $request->string('vue', 'active'),
            max(1, $request->integer('page', 1) ?? 1),
        );

        return $this->render('warnings.index', [
            'title' => 'Avertissements',
            'active' => 'warnings',
            'data' => $data,
            'levels' => WarningService::levels(),
            // Depuis le profil d'un membre : le formulaire s'ouvre avec son pseudo.
            'prefill' => trim($request->string('pseudo')),
        ]);
    }

    public function issue(Request $request): Response
    {
        $data = $this->validate($request, [
            'username' => 'required|string|max:60',
            'level' => 'required|integer|in:1,2,3',
            'reason' => 'required|string|max:255',
            'expires_at' => 'nullable|date',
        ]);

        $targetId = $this->warnings->targetIdByUsername((string) $data['username']);

        $this->warnings->issue(
            $targetId,
            (int) $data['level'],
            (string) $data['reason'],
            (int) $this->auth->id(),
            $data['expires_at'] === null ? null : (string) $data['expires_at'],
        );

        $this->flash('success', 'Avertissement émis.');

        return $this->back($request, '/moderation/avertissements');
    }

    public function revoke(Request $request): Response
    {
        $this->warnings->revoke(
            (int) $request->route('id'),
            (int) $this->auth->id(),
        );

        $this->flash('success', 'Avertissement levé.');

        return $this->back($request, '/moderation/avertissements');
    }
}
