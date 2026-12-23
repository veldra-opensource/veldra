<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Migration;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Migration\DeferredMigrationService;
use AtlasTorrent\Services\Migration\MigrationHelperService;

/**
 * Suivi de la reprise des fiches d'un membre par l'aidant que l'administration
 * a désigné. Introuvable (404) pour tout autre compte et tant que la reprise
 * différée est désactivée : l'existence même du suivi n'est pas révélée.
 */
final class MigrationHelpController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly Config $config,
        private readonly MigrationHelperService $helpers,
        private readonly DeferredMigrationService $migration,
    ) {
        parent::__construct($view, $session);
    }

    public function show(Request $request): Response
    {
        $member = $this->authorizedMember($request);

        $onlyTodo = $request->query('filtre', '') === 'completer';
        $pending = $this->helpers->pendingSheets($member, (int) ($request->query('page', 1) ?? 1), $onlyTodo);

        return $this->render('migration.help', [
            'title' => 'Suivi de migration',
            'member' => $member,
            'pendingSheets' => $pending['items'],
            'pendingTotal' => $pending['total'],
            'pendingMatching' => $pending['matching'],
            'page' => $pending['page'],
            'pages' => $pending['pages'],
            'onlyTodo' => $onlyTodo,
            ...$this->helpers->progress($member),
        ]);
    }

    public function retry(Request $request): Response
    {
        $member = $this->authorizedMember($request);
        $this->migration->retryFailed($member);

        return $this->redirect('/migration/suivi/' . $member);
    }

    private function authorizedMember(Request $request): int
    {
        $member = (int) $request->route('id');
        $viewer = $this->auth->id();

        if (!$this->config->get('migration.deferred_enabled', false)
            || $viewer === null || !$this->helpers->canHelp($member, $viewer)) {
            throw new NotFoundException();
        }

        return $member;
    }
}
