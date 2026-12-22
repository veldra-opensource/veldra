<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Migration;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Migration\DeferredMigrationService;
use AtlasTorrent\Services\Migration\MigrationSheetPreview;
use AtlasTorrent\Services\Torrent\TorrentPublishService;

/**
 * Page « À compléter » : reprise des fiches de l'ancien site (Les Rescapés de
 * YGG) dont un champ obligatoire n'a pas pu être deviné.
 *
 * L'accès est gardé par RequireDeferredMigration (page désactivée par défaut,
 * puis réservée aux administrateurs). Le membre ne voit que les fiches que le
 * registre rattache à son compte : aucun identifiant de fiche ne vient de la
 * requête.
 */
final class DeferredMigrationController extends Controller
{
    private const ANSWERS = 'migration.deferred_answers';

    /** Fiches affichées par page : chacune ouvre son fichier .torrent. */
    private const PER_PAGE = 50;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly DeferredMigrationService $migration,
        private readonly MigrationSheetPreview $sheets,
        private readonly TorrentPublishService $publishing,
        private readonly TeamRepository $teams,
        private readonly Markdown $markdown = new Markdown(),
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $userId = $this->userId();

        if ($this->hasRunningBatch($userId)) {
            return $this->redirect('/migration/completer/progression');
        }

        $total = $this->sheets->countPending($userId);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($pages, (int) ($request->query('page', 1) ?? 1)));

        $items = $this->sheets->forUser(
            $userId,
            (array) $this->session->get(self::ANSWERS, []),
            self::PER_PAGE,
            ($page - 1) * self::PER_PAGE,
        );
        foreach ($items as &$item) {
            $item['legacy']['image_path'] = '';
            $item['description_html'] = $this->markdown->render((string) $item['proposal']['description']);
        }
        unset($item);

        $options = $this->publishing->formOptions($userId);

        return $this->render('migration.to-complete', [
            'title' => 'Fiches à compléter',
            'username' => $this->auth->user()?->username ?? '',
            'items' => $items,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'perPage' => self::PER_PAGE,
            'teams' => $options['teams'],
            'categories' => $options['categories'],
            'groups' => $options['attributes'],
        ]);
    }

    public function submit(Request $request): Response
    {
        $userId = $this->userId();

        if ($this->hasRunningBatch($userId)) {
            return $this->redirect('/migration/completer/progression');
        }

        if ($request->input('retry_failed') === '1') {
            $this->migration->retryFailed($userId);

            return $this->redirect($this->migration->batch($userId) === null
                ? '/migration/completer'
                : '/migration/completer/progression');
        }

        $payload = $request->input('payload');
        $posted = $payload === null ? $request->input('t', [])
            : (is_string($payload) && strlen($payload) <= 8_000_000 ? json_decode($payload, true, 8) : null);

        if (!is_array($posted)) {
            $this->flash('danger', 'Le formulaire est incomplet.');

            return $this->redirect('/migration/completer');
        }

        // Les saisies des autres pages restent : on ne remplace que celles de la page envoyée.
        $this->session->put(self::ANSWERS, $posted + (array) $this->session->get(self::ANSWERS, []));
        $back = '/migration/completer' . (($page = (int) $request->input('page', 1)) > 1 ? '?page=' . $page : '');

        $teamId = (int) $request->input('team_id', 0);
        if ($teamId !== 0 && !$this->teams->isMember($teamId, $userId)) {
            throw new ForbiddenException();
        }

        $items = array_filter(
            $this->sheets->forAnswered($userId, $posted),
            static fn (array $item): bool => $item['include'],
        );

        foreach ($items as $item) {
            if ($item['missing'] !== []) {
                $this->flash('danger', 'Complétez les champs obligatoires des fiches cochées.');

                return $this->redirect($back);
            }
        }

        if ($items === []) {
            return $this->redirect($back);
        }

        $this->migration->queue($userId, $items, $teamId);

        return $this->redirect('/migration/completer/progression');
    }

    public function progress(): Response
    {
        $batch = $this->migration->batch($this->userId());

        if ($batch === null) {
            return $this->redirect('/migration/completer');
        }

        return $this->render('migration.to-complete-progress', [
            'title' => 'Reprise des fiches',
            'queued' => $batch['total'],
            'processed' => $batch['total'] - count($batch['queue']),
        ]);
    }

    public function step(): Response
    {
        $result = $this->migration->step($this->userId());

        return $result === null ? $this->json(['message' => 'Session expirée.'], 401) : $this->json($result);
    }

    private function userId(): int
    {
        return $this->auth->id() ?? throw new ForbiddenException();
    }

    private function hasRunningBatch(int $userId): bool
    {
        $batch = $this->migration->batch($userId);

        return $batch !== null && $batch['queue'] !== [];
    }
}
