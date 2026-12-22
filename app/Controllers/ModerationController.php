<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\ReportService;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\Staff\WarningService;

/**
 * Page d'accueil de la modération.
 *
 * Regroupe les modules : torrents en attente, signalements, avertissements,
 * journal. Chaque module n'est affiché qu'avec sa permission, ce que la page
 * filtre elle-même plutôt que d'exiger une permission globale.
 */
final class ModerationController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly PermissionService $permissions,
        private readonly \AtlasTorrent\Services\FreeleechService $freeleech,
        private readonly \AtlasTorrent\Repositories\SupportRequestRepository $support,
        private readonly WarningService $warnings,
        private readonly ReportService $reports,
        private readonly HitAndRunRepository $hitAndRuns,
        private readonly TorrentPublishRepository $publications,
        private readonly \AtlasTorrent\Repositories\TeamRequestRepository $teamRequests,
        private readonly \AtlasTorrent\Services\Staff\ScheduledTaskStatus $tasks,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $userId = (int) $this->auth->id();
        $can = fn (string $permission): bool => $this->permissions->has($userId, $permission);

        $modules = [];

        if ($can('torrent.validate')) {
            $modules[] = [
                'id' => 'torrent-queue',
                'url' => '/moderation/torrents',
                'label' => 'Torrents en attente',
                'icon' => 'upload',
                'description' => 'Valider ou refuser les publications soumises.',
            ];
            $modules[] = [
                'id' => 'published-sheets',
                'url' => '/moderation/fiches',
                'label' => 'Fiches à vérifier',
                'icon' => 'inbox',
                'description' => 'Torrents déjà en ligne dont le titre contredit la fiche.',
            ];
        }

        if ($can('moderation.view_reports')) {
            $open = $this->reports->openCount();
            $stale = $this->reports->openStaleCount();
            $modules[] = [
                'id' => 'reports',
                'url' => '/moderation/signalements',
                'label' => 'Signalements',
                'icon' => 'inbox',
                'description' => 'Traiter les contenus signalés par les membres.',
                'badge' => $open > 0 ? (string) $open : null,
                'stale' => $stale,
            ];
        }

        if ($can('moderation.warn')) {
            $enAttente = $this->support->openCount();

            $modules[] = [
                'id' => 'staff-support',
                'url' => '/moderation/demandes',
                'label' => 'Demandes d’aide',
                'icon' => 'inbox',
                'description' => 'Membres qui ne peuvent plus se connecter.',
                'badge' => $enAttente > 0 ? (string) $enAttente : null,
            ];

            $modules[] = [
                'id' => 'warnings',
                'url' => '/moderation/avertissements',
                'label' => 'Avertissements',
                'icon' => 'shield',
                'description' => 'Émettre et lever des avertissements.',
            ];
        }

        if ($can('moderation.handle_reports')) {
            $modules[] = [
                'id' => 'comments',
                'url' => '/moderation/commentaires',
                'label' => 'Commentaires',
                'icon' => 'quote',
                'description' => 'Relire les commentaires des torrents et retirer ce qui doit l’être.',
            ];
        }

        if ($can('team.manage')) {
            $demandesTeam = $this->teamRequests->pendingCount();

            $modules[] = [
                'id' => 'team-requests',
                'url' => '/moderation/teams/demandes',
                'label' => 'Demandes de team',
                'icon' => 'users',
                'description' => 'Vérifier qu\'une team demandée par un membre est bien la sienne, puis l\'ouvrir ou refuser.',
                'badge' => $demandesTeam > 0 ? (string) $demandesTeam : null,
            ];

            $modules[] = [
                'id' => 'teams',
                'url' => '/moderation/teams',
                'label' => 'Teams',
                'icon' => 'users',
                'description' => 'Créer, éditer et composer les teams ; autoriser une team de confiance à publier sans validation.',
            ];
        }

        if ($can('moderation.warn')) {
            $enCours = $this->hitAndRuns->countStaff(HitAndRunRepository::STATUS_PENDING);

            $modules[] = [
                'id' => 'hr-staff',
                'url' => '/moderation/hit-and-run',
                'label' => 'Hit & Run',
                'icon' => 'clock',
                'description' => 'Suivre les partages abandonnés et lever les sanctions.',
                'badge' => $enCours > 0 ? (string) $enCours : null,
            ];
        }

        if ($can('moderation.goals')) {
            $modules[] = [
                'id' => 'staff-goals',
                'url' => '/moderation/objectifs',
                'label' => 'Objectifs',
                'icon' => 'target',
                'description' => 'Définir les objectifs proposés sur les tableaux de bord.',
            ];
        }

        if ($can('moderation.events')) {
            $modules[] = [
                'id' => 'staff-events',
                'url' => '/moderation/evenements',
                'label' => 'Événements',
                'icon' => 'trophy',
                'description' => 'Ouvrir des concours, suivre les classements et verser les prix.',
            ];
        }

        if ($can('staff.chat')) {
            $modules[] = [
                'id' => 'staff-chat',
                'url' => '/moderation/chat',
                'label' => 'Chat du staff',
                'icon' => 'message',
                'description' => 'Échanges internes entre modérateurs, hors messages privés.',
            ];
        }

        if ($can('admin.settings')) {
            $modules[] = [
                'id' => 'staff-freeleech',
                'url' => '/moderation/freeleech',
                'label' => 'Freeleech',
                'icon' => 'gift',
                'description' => 'Ouvrir ou refermer un freeleech, ponctuel ou hebdomadaire.',
                'badge' => $this->freeleech->isActive() ? 'en cours' : null,
            ];

            $modules[] = [
                'id' => 'staff-bonus',
                'url' => '/moderation/bonus',
                'label' => 'Points bonus',
                'icon' => 'coins',
                'description' => 'Créditer un membre ou récompenser tout un rôle.',
            ];
        }

        if ($can('admin.access')) {
            $modules[] = [
                'id' => 'staff-tasks',
                'url' => '/moderation/taches',
                'label' => 'Tâches planifiées',
                'icon' => 'clock',
                'description' => 'Vérifier que le cron tourne : points, promotions, sauvegardes.',
            ];
            $modules[] = [
                'id' => 'moderation-log',
                'url' => '/moderation/journal',
                'label' => 'Journal',
                'icon' => 'book',
                'description' => 'Historique des décisions du staff.',
            ];
        }

        // Le tableau de bord n'a pas de permission propre : il vaut par ce
        // qu'il donne à voir. Sans aucune tuile, il n'y a rien à montrer — et
        // le laisser s'ouvrir laissait un membre ordinaire atteindre l'écran
        // par son URL, alors que le menu le lui cachait.
        if ($modules === []) {
            throw new ForbiddenException();
        }

        $staleReports = 0;
        foreach ($modules as $module) {
            $staleReports += (int) ($module['stale'] ?? 0);
        }

        // Alertes de seuils : préviennent le staff quand une file s'accumule.
        // Les seuils sont volontairement simples — pas de configuration : ils
        // sont là pour attirer l'attention, pas pour régir un workflow.
        $alerts = [];

        if ($can('torrent.validate')) {
            $pendingTorrents = $this->publications->countPending();
            if ($pendingTorrents >= 10) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => sprintf(
                        '%d torrents en attente de validation — la file s\'allonge.',
                        $pendingTorrents,
                    ),
                    'url' => '/moderation/torrents',
                ];
            }
        }

        if ($can('admin.access')) {
            // Un cron arrêté ne se voit nulle part ailleurs : le site reste
            // debout et seules ses conséquences apparaissent, des jours plus
            // tard. C'est la seule alerte qui porte sur l'infrastructure.
            $retard = $this->tasks->problemCount();

            if ($retard > 0) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => sprintf(
                        '%d tâche%s planifiée%s en retard : les points, les promotions et les sauvegardes en dépendent.',
                        $retard,
                        $retard > 1 ? 's' : '',
                        $retard > 1 ? 's' : '',
                    ),
                    'url' => '/moderation/taches',
                ];
            }
        }

        if ($can('moderation.view_reports')) {
            if ($staleReports > 0) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => sprintf(
                        '%d signalement%s en attente depuis plus de 48 heures.',
                        $staleReports,
                        $staleReports > 1 ? 's' : '',
                    ),
                    'url' => '/moderation/signalements',
                ];
            }
        }

        if ($can('moderation.warn')) {
            $pendingSupport = $this->support->openCount();
            if ($pendingSupport >= 5) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => sprintf(
                        '%d demandes d\'aide non traitées.',
                        $pendingSupport,
                    ),
                    'url' => '/moderation/demandes',
                ];
            }

            $pendingHr = $this->hitAndRuns->countStaff(HitAndRunRepository::STATUS_PENDING);
            if ($pendingHr >= 20) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => sprintf(
                        '%d obligations Hit & Run en attente — risque d\'infractions imminentes.',
                        $pendingHr,
                    ),
                    'url' => '/moderation/hit-and-run',
                ];
            }
        }

        return $this->render('moderation.index', [
            'title' => 'Modération',
            'active' => 'moderation',
            'modules' => $modules,
            'stale_reports' => $staleReports,
            'alerts' => $alerts,
        ]);
    }
}
