<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Community\ContentRequestService;
use AtlasTorrent\Services\PermissionService;

/**
 * Demandes de contenu : liste, fiche, formulaire, remplissage et annulation.
 */
final class ContentRequestController extends Controller
{
    private const RULES_TITLE = 'required|string|min:3|max:255';
    private const RULES_DESCRIPTION = 'nullable|string|max:5000';
    private const RULES_CATEGORY = 'nullable|integer';
    private const RULES_YEAR = 'nullable|integer';
    private const RULES_REFERENCE_URL = 'nullable|url|max:500';
    private const RULES_RESOLUTION = 'nullable|string|max:16';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly ContentRequestService $requests,
        private readonly TorrentCategoryRepository $categories,
        private readonly PermissionService $permissions,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $page = max(1, $request->integer('page', 1) ?? 1);

        return $this->render('requests.index', [
            'title' => 'Demandes de contenu',
            'active' => 'requests',
            'pagination' => $this->requests->paginated($page, 20),
            'currentUserId' => (int) $this->auth->id(),
            'isStaff' => $this->canFill(),
        ]);
    }

    public function show(Request $request): Response
    {
        $demande = $this->requests->detail((int) $request->route('id'));

        if ($demande === null) {
            throw new NotFoundException();
        }

        return $this->render('requests.show', [
            'title' => $demande['title'],
            'active' => 'requests',
            'item' => $demande,
            'currentUserId' => (int) $this->auth->id(),
            'isStaff' => $this->canFill(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->render('requests.create', [
            'title' => 'Nouvelle demande',
            'active' => 'requests',
            'categories' => $this->categories->parentsFor(),
            'resolutions' => ContentRequestService::RESOLUTIONS,
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'title' => self::RULES_TITLE,
            'year' => self::RULES_YEAR,
            'reference_url' => self::RULES_REFERENCE_URL,
            'description' => self::RULES_DESCRIPTION,
            'category_id' => self::RULES_CATEGORY,
            'resolution' => self::RULES_RESOLUTION,
        ]);

        $year = isset($data['year']) && $data['year'] !== '' ? (int) $data['year'] : null;

        if ($year !== null && ($year < 1888 || $year > 2100)) {
            $year = null;
        }

        $id = $this->requests->create((int) $this->auth->id(), [
            'title' => (string) $data['title'],
            'description' => isset($data['description']) && $data['description'] !== '' ? (string) $data['description'] : null,
            'category_id' => isset($data['category_id']) && $data['category_id'] !== '' ? (int) $data['category_id'] : null,
            'year' => $year,
            'reference_url' => isset($data['reference_url']) && $data['reference_url'] !== '' ? (string) $data['reference_url'] : null,
            'resolution' => isset($data['resolution']) && $data['resolution'] !== '' ? (string) $data['resolution'] : null,
            'anonymous' => $request->has('anonymous') && $request->string('anonymous') !== '0',
        ]);

        $this->flash('success', 'Demande publiée.');

        return $this->redirect('/demandes/' . $id);
    }

    /**
     * Le staff relie un torrent publié à la demande : elle est alors remplie
     * et son auteur est prévenu.
     */
    public function fill(Request $request): Response
    {
        $requestId = (int) $request->route('id');
        $data = $this->validate($request, ['torrent_id' => 'required|integer|min:1']);

        $resultat = $this->requests->fill($requestId, (int) $data['torrent_id'], (int) $this->auth->id());

        if ($resultat === ContentRequestService::NOT_FOUND) {
            throw new NotFoundException();
        }

        match ($resultat) {
            ContentRequestService::FILLED => $this->flash('success', 'Demande marquée comme remplie.'),
            ContentRequestService::NOT_OPEN => $this->flash('error', 'Cette demande est déjà remplie.'),
            default => $this->flash('error', 'Ce torrent n\'existe pas ou n\'est pas encore publié.'),
        };

        return $this->redirect('/demandes/' . $requestId);
    }

    public function cancel(Request $request): Response
    {
        $requestId = (int) $request->route('id');

        if (!$this->requests->cancel($requestId, (int) $this->auth->id())) {
            throw new NotFoundException();
        }

        $this->flash('success', 'Demande retirée.');

        return $this->redirect('/demandes');
    }

    private function canFill(): bool
    {
        return $this->permissions->has((int) $this->auth->id(), 'torrent.validate');
    }
}
