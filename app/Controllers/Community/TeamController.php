<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Text\Slug;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Community\TeamMembershipService;
use AtlasTorrent\Services\Community\TeamService;

/**
 * Teams : liste, fiche, création (staff) et personnalisation.
 *
 * La création directe est réservée au staff par la permission team.manage
 * portée par les middlewares des routes (les membres passent par
 * TeamRequestController) ; la personnalisation est réservée au responsable
 * de la team, vérifiée par le service. Le contrôleur ne fait que valider, déléguer et
 * répondre.
 */
final class TeamController extends Controller
{
    private const RULES_NAME = 'required|string|min:2|max:64';
    private const RULES_DESCRIPTION = 'nullable|string|max:2000';
    private const RULES_COLOR = 'nullable|regex:/^#[0-9a-fA-F]{6}$/';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TeamService $teams,
        private readonly TeamMembershipService $membership,
        private readonly UserRepository $users,
        private readonly \AtlasTorrent\Services\Community\TeamUpcomingService $upcoming,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        return $this->render('teams.index', [
            'title' => 'Teams',
            'active' => 'teams',
            'teams' => $this->teams->all(),
        ]);
    }

    public function show(Request $request): Response
    {
        $slug = (string) $request->route('slug');
        $page = max(1, $request->integer('page', 1) ?? 1);
        $userId = (int) $this->auth->id();
        $data = $this->teams->show($slug, $userId, $page);

        return $this->render('teams.show', [
            'title' => (string) $data['team']['name'],
            'active' => 'teams',
            ...$data,
            ...$this->membership->viewerState((int) $data['team']['id'], $userId, $data['isLeader']),
            'upcoming' => $this->upcoming->forTeam((int) $data['team']['id']),
        ]);
    }

    public function create(): Response
    {
        return $this->render('teams.create', [
            'title' => 'Créer une team',
            'active' => 'teams',
            'animations' => TeamService::ANIMATIONS,
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'name' => self::RULES_NAME,
            'description' => self::RULES_DESCRIPTION,
            'color' => self::RULES_COLOR,
            'animation' => 'nullable|in:' . implode(',', array_keys(TeamService::ANIMATIONS)),
        ], [
            'color.regex' => 'La couleur doit être un code hexadécimal (ex. #58a6ff).',
            'animation.in' => 'Cette animation n\'est pas disponible.',
        ]);

        $slug = Slug::make((string) $data['name']);

        if ($this->teams->slugExists($slug)) {
            throw new ValidationException(['name' => ['Une team porte déjà ce nom.']]);
        }

        $this->teams->create(
            (string) $data['name'],
            $slug,
            $this->nullable((string) $data['description']),
            $this->nullable((string) $data['color']),
            $this->responsable($request),
            $this->nullable((string) $data['animation']),
        );

        $this->flash('success', 'Team créée.');

        return $this->redirect('/teams/' . $slug);
    }

    /**
     * Membre à qui revient la team.
     *
     * Le staff crée souvent une team pour quelqu'un d'autre : le formulaire lui
     * laisse donc le choix. Le pseudo est résolu ici et non côté navigateur —
     * la suggestion à la frappe n'est qu'un confort, elle ne prouve rien, et un
     * champ libre peut toujours arriver avec n'importe quoi dedans.
     *
     * @throws ValidationException Si le pseudo saisi ne correspond à personne.
     */
    private function responsable(Request $request): int
    {
        if ($request->string('owner') !== 'member') {
            return (int) $this->auth->id();
        }

        $pseudo = trim((string) $request->string('owner_username'));

        if ($pseudo === '') {
            throw new ValidationException([
                'owner_username' => ['Indiquez le pseudo du responsable, ou choisissez « Moi-même ».'],
            ]);
        }

        $membre = $this->users->findByUsername($pseudo);

        if ($membre === null) {
            throw new ValidationException(['owner_username' => ['Ce membre est introuvable.']]);
        }

        return $membre->id;
    }

    public function edit(Request $request): Response
    {
        $slug = (string) $request->route('slug');
        $data = $this->teams->edit($slug, (int) $this->auth->id());

        return $this->render('teams.edit', [
            'title' => 'Personnaliser — ' . $data['team']['name'],
            'active' => 'teams',
            ...$data,
        ]);
    }

    public function update(Request $request): Response
    {
        $slug = (string) $request->route('slug');

        $allowed = implode(',', array_keys(TeamService::ANIMATIONS));

        $validated = $this->validate($request, [
            'name' => self::RULES_NAME,
            'description' => self::RULES_DESCRIPTION,
            'color' => self::RULES_COLOR,
            'animation' => 'required|in:' . $allowed,
        ], [
            'color.regex' => 'La couleur doit être un code hexadécimal (ex. #58a6ff).',
            'animation.in' => 'Cette animation n\'est pas disponible.',
        ]);

        // edit() vérifie le responsable avant de rendre la team accessible.
        $this->teams->edit($slug, (int) $this->auth->id());

        $this->teams->update(
            $slug,
            (int) $this->auth->id(),
            (string) $validated['name'],
            $this->nullable((string) $validated['description']),
            $this->nullable((string) $validated['color']),
            (string) $validated['animation'],
        );

        $this->flash('success', 'Team personnalisée.');

        return $this->redirect('/teams/' . $slug);
    }

    private function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
