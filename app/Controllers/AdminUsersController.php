<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\ModuleBanRepository;
use AtlasTorrent\Services\Migration\MigratedTorrentTeamService;
use AtlasTorrent\Services\Migration\MigrationHelperService;
use AtlasTorrent\Services\AccountDeletionService;
use AtlasTorrent\Services\Staff\AccessResetService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Staff\AdminUserService;
use AtlasTorrent\Services\Staff\UserNoteService;

/**
 * Gestion des membres par l'administration.
 *
 * Consultation (recherche + dossier) et actions (restriction, rôle, notes)
 * sont sur des routes distinctes : le dossier est en lecture seule, les
 * mutations exigent chacune leur propre vérification de hiérarchie dans le
 * service.
 */
final class AdminUsersController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly AdminUserService $admin,
        private readonly UserNoteService $userNotes,
        private readonly AccountDeletionService $deletion,
        private readonly AccessResetService $accessReset,
        private readonly MigrationHelperService $migrationHelpers,
        private readonly MigratedTorrentTeamService $migratedTeams,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        return $this->render('admin.users.index', [
            'title' => 'Utilisateurs',
            'active' => 'admin-users',
            'data' => $this->admin->list(
                $request->string('q'),
                max(1, $request->integer('page', 1) ?? 1),
                $request->string('etat'),
            ),
        ]);
    }

    public function show(Request $request): Response
    {
        $data = $this->admin->dossier((int) $request->route('id'));

        return $this->render('admin.users.show', [
            'title' => 'Dossier utilisateur',
            'active' => 'admin-users',
            'data' => $data,
            'migrationProgress' => $this->migrationHelpers->progress((int) $data['user']->id),
            'migratedWithoutTeam' => $this->migratedTeams->countWithoutTeam((int) $data['user']->id),
            'memberTeams' => $this->migratedTeams->teamsOf((int) $data['user']->id),
            'canResetAccess' => $this->accessReset->canReset((int) $this->auth->id(), (int) $data['user']->id),
            // Affiché une seule fois, juste après l'émission.
            'issuedCode' => $this->session->getFlash('staff_recovery_code'),
            'canDeleteAccount' => $this->deletion->canDeleteAdministratively($this->auth->user(), $data['user']),
            'levels' => AdminUserService::RESTRICTION_LEVELS,
            'roles' => $this->admin->roles(),
        ]);
    }

    public function migrationHelper(Request $request): Response
    {
        $member = (int) $request->route('id');
        $resultat = $this->migrationHelpers->change($member, $request->string('helper'), $request->string('action'));

        match ($resultat) {
            MigrationHelperService::GRANTED => $this->flash('success', 'Accès au suivi accordé pour ce compte.'),
            MigrationHelperService::REVOKED => $this->flash('success', 'Accès au suivi retiré.'),
            default => $this->flash('danger', 'Choisissez un autre compte Veldra existant.'),
        };

        return $this->redirect('/administration/utilisateurs/' . $member . '#suivi-migration');
    }

    public function migrationTeam(Request $request): Response
    {
        $member = (int) $request->route('id');
        $outcome = $this->migratedTeams->attach($member, (int) $request->input('team_id', 0));

        match ($outcome['result']) {
            MigratedTorrentTeamService::ATTACHED => $this->flash('success', $outcome['count'] . ' fiche(s) reprise(s) rattachée(s) à la team.'),
            MigratedTorrentTeamService::NOTHING => $this->flash('info', 'Aucune fiche reprise sans team à rattacher.'),
            default => $this->flash('danger', 'Choisissez une team dont ce membre fait partie.'),
        };

        return $this->redirect('/administration/utilisateurs/' . $member . '#rattacher-team');
    }

    public function deleteAccount(Request $request): Response
    {
        $actor = $this->auth->user() ?? throw new ForbiddenException('Connexion requise.');
        $userId = (int) $request->route('id');
        $data = $this->validate($request, [
            'confirmation' => 'required|string|max:32',
        ]);

        try {
            $this->deletion->deleteAdministratively(
                $actor,
                $userId,
                (string) $data['confirmation'],
            );
        } catch (ForbiddenException $refusal) {
            $this->flash('danger', $refusal->getMessage());

            return $this->redirect('/administration/utilisateurs/' . $userId . '#suppression');
        }

        $this->flash('success', 'Compte supprimé définitivement.');

        return $this->redirect('/administration/utilisateurs');
    }

    public function restrict(Request $request): Response
    {
        $data = $this->validate($request, [
            'level' => 'required|integer|in:0,1,2,3,4,5',
            'reason' => 'nullable|string|max:255',
        ]);

        $this->admin->setRestriction(
            (int) $request->route('id'),
            (int) $data['level'],
            (int) $this->auth->id(),
            $data['reason'] === null ? null : (string) $data['reason'],
        );

        $this->flash('success', 'Niveau de restriction mis à jour.');

        return $this->back($request, '/administration/utilisateurs');
    }

    /** Émet un code de récupération à transmettre à un membre qui a tout perdu. */
    public function resetAccess(Request $request): Response
    {
        $userId = (int) $request->route('id');

        try {
            $code = $this->accessReset->issue((int) $this->auth->id(), $userId);
        } catch (ForbiddenException $refusal) {
            $this->flash('danger', $refusal->getMessage());

            return $this->redirect('/administration/utilisateurs/' . $userId);
        }

        $this->session->flash('staff_recovery_code', $code);

        return $this->redirect('/administration/utilisateurs/' . $userId . '#reinitialisation');
    }

    public function role(Request $request): Response
    {
        $data = $this->validate($request, [
            'role_id' => 'required|integer',
        ]);

        $this->admin->changeRole(
            (int) $request->route('id'),
            (int) $data['role_id'],
            (int) $this->auth->id(),
        );

        $this->flash('success', 'Rôle modifié.');

        return $this->back($request, '/administration/utilisateurs');
    }

    /**
     * Interdit un module (forum, jeux, messagerie) à un membre.
     */
    public function banModule(Request $request): Response
    {
        $data = $this->validate($request, [
            'module' => 'required|string|in:' . implode(',', ModuleBanRepository::MODULES),
            'reason' => 'nullable|string|max:500',
        ]);

        $this->admin->setModuleBan(
            (int) $request->route('id'),
            (string) $data['module'],
            $data['reason'] === null ? null : (string) $data['reason'],
            (int) $this->auth->id(),
        );

        $this->flash('success', 'Interdiction posée.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }

    /**
     * Lève l'interdiction d'un module.
     */
    public function unbanModule(Request $request): Response
    {
        $data = $this->validate($request, [
            'module' => 'required|string|in:' . implode(',', ModuleBanRepository::MODULES),
        ]);

        $this->admin->removeModuleBan(
            (int) $request->route('id'),
            (string) $data['module'],
            (int) $this->auth->id(),
        );

        $this->flash('success', 'Interdiction levée.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }

    /**
     * Accorde un rôle secondaire, éventuellement daté.
     */
    public function grantRole(Request $request): Response
    {
        $data = $this->validate($request, [
            'role_id' => 'required|integer',
        ]);

        $echeance = trim((string) $request->string('expires_at'));

        $this->admin->grantSecondaryRole(
            (int) $request->route('id'),
            (int) $data['role_id'],
            (int) $this->auth->id(),
            $echeance === '' ? null : $echeance,
        );

        $this->flash('success', 'Rôle secondaire accordé.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }

    public function revokeRole(Request $request): Response
    {
        $this->admin->revokeSecondaryRole(
            (int) $request->route('id'),
            (int) $request->string('role_id'),
            (int) $this->auth->id(),
        );

        $this->flash('success', 'Rôle secondaire retiré.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }

    public function addNote(Request $request): Response
    {
        $data = $this->validate($request, [
            'note' => 'required|string|max:2000',
        ]);

        $this->userNotes->add(
            (int) $request->route('id'),
            (int) $this->auth->id(),
            (string) $data['note'],
        );

        $this->flash('success', 'Note ajoutée.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }

    public function deleteNote(Request $request): Response
    {
        $this->userNotes->delete((int) $request->route('noteId'));

        $this->flash('success', 'Note supprimée.');

        return $this->back($request, '/administration/utilisateurs/' . (int) $request->route('id'));
    }
}
