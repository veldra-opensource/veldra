<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Staff;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Staff\AccountDiagnosticService;
use AtlasTorrent\Services\Staff\CatalogDiagnosticService;
use AtlasTorrent\Services\Torrent\PublicScrapeService;
use AtlasTorrent\Services\Torrent\TmdbLookupService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Diagnostic d'essaim d'un torrent : ce que le tracker voit de ses pairs.
 *
 * Uniquement des formes anonymes (rôles, volumes, fraîcheur), jamais
 * d'identité — la politique Zero Log vaut aussi pour l'outillage du staff.
 * Le tracker peut être muet : l'écran le dit, sans en faire une erreur.
 */
final class TorrentDiagnosticController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly TorrentRepository $torrents,
        private readonly TrackerClient $tracker,
        private readonly TorrentActionService $actions,
        private readonly PublicScrapeService $scraper,
        private readonly CatalogDiagnosticService $catalogue,
        private readonly AccountDiagnosticService $comptes,
        private readonly TrackerSyncService $sync,
        private readonly TmdbLookupService $tmdb,
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Formulaire de choix du torrent. L'identifiant (rempli par
     * l'autocomplétion) ouvre le diagnostic directement ; à défaut, un nom
     * exact saisi à la main est résolu — le formulaire fonctionne ainsi même
     * sans JavaScript.
     */
    public function index(Request $request): Response
    {
        $id = (int) $request->string('id');

        if ($id > 0) {
            return $this->diagnostic($id, $this->detailDemande($request));
        }

        $titre = trim((string) $request->string('titre'));

        if ($titre !== '') {
            $torrent = $this->torrents->findActiveByExactTitle($titre);

            if ($torrent !== null) {
                return $this->diagnostic((int) $torrent['id'], $this->detailDemande($request));
            }
        }

        return $this->render('admin.torrents.diagnostic-form', [
            'title' => 'Diagnostic d\'essaim',
            'active' => 'admin-diagnostic',
            'tmdb' => $this->tmdb->check(),
            'notice' => $titre !== ''
                ? 'Aucun torrent actif ne porte exactement ce nom.'
                : null,
        ]);
    }

    /**
     * Santé du catalogue entier.
     *
     * Le diagnostic par torrent suppose de savoir lequel est cassé — c'est
     * justement ce qu'on ignore. Cette vue le dit, et chaque ligne mène à la
     * page qui répare.
     */
    public function catalogue(): Response
    {
        return $this->render('admin.torrents.diagnostic-catalogue', [
            'title' => 'Santé du catalogue',
            'active' => 'admin-diagnostic',
            'audit' => $this->catalogue->audit(),
        ]);
    }

    /**
     * Concordance des comptes entre le site et le tracker.
     *
     * Un membre absent de la base du tracker ne peut plus rien annoncer, et
     * seul son propre client le lui dit. Rien sur le site ne le signalait.
     */
    public function accounts(): Response
    {
        return $this->render('admin.torrents.diagnostic-comptes', [
            'title' => 'Comptes et tracker',
            'active' => 'admin-diagnostic',
            'audit' => $this->comptes->audit(),
        ]);
    }

    /**
     * Repousse tous les comptes et torrents au tracker.
     *
     * Le même rattrapage que `bin/sync-tracker`, à portée de clic : passer par
     * la ligne de commande pour réparer ce que cette page vient de constater
     * n'a pas de sens.
     */
    public function resync(Request $request): Response
    {
        $bilan = $this->sync->syncAll();

        $this->flash($bilan['echecs'] === 0 ? 'success' : 'warning', sprintf(
            '%d compte(s) et %d torrent(s) repoussés au tracker.%s',
            $bilan['comptes'],
            $bilan['torrents'],
            $bilan['echecs'] === 0
                ? ''
                : sprintf(' %d torrent(s) refusé(s) : nouvel essai automatique toutes les 5 minutes.', $bilan['echecs']),
        ));

        return $this->redirect('/administration/diagnostic/comptes');
    }

    public function show(Request $request): Response
    {
        return $this->diagnostic((int) $request->route('id'), $this->detailDemande($request));
    }

    /**
     * Le détail par tracker coûte un appel réseau par tracker : il ne se
     * relève que sur demande explicite, jamais à chaque affichage.
     */
    private function detailDemande(Request $request): bool
    {
        return trim((string) $request->string('trackers')) !== '';
    }

    private function diagnostic(int $id, bool $avecTrackers = false): Response
    {
        $torrent = $this->torrents->findActiveById($id);

        if ($torrent === null) {
            throw new NotFoundException('Ce torrent est introuvable.');
        }

        return $this->render('admin.torrents.diagnostic', [
            'title' => 'Diagnostic de l\'essaim',
            'active' => 'admin-diagnostic',
            'torrent' => $torrent,
            'swarm' => $this->tracker->torrentPeers($id),
            'public' => $this->publicSwarm($torrent, $avecTrackers),
        ]);
    }

    /**
     * Essaim public d'un torrent, tel que les trackers d'origine le voient.
     *
     * Un torrent public a deux essaims distincts : celui d'Veldra, dont
     * on connaît chaque pair, et celui des trackers d'origine, dont on ne
     * connaît que des totaux — un scrape ne renvoie pas de liste de pairs.
     * N'afficher que le premier faisait conclure « aucun pair » sur un torrent
     * que trois personnes seedaient.
     *
     * Les compteurs affichés sont ceux du dernier relevé (PublicScrapeTask) ;
     * le détail par tracker est relevé à la demande, car il coûte un appel
     * réseau par tracker.
     *
     * @param array<string, mixed> $torrent
     *
     * @return array{actif: bool, seeders: int, leechers: int, completed: int, trackers: list<array{host: string, ok: bool, seeders: int, leechers: int, completed: int}>}|null
     */
    private function publicSwarm(array $torrent, bool $avecTrackers): ?array
    {
        if ((int) ($torrent['is_public'] ?? 0) !== 1) {
            return null;
        }

        $trackers = [];

        if ($avecTrackers) {
            $urls = json_decode((string) ($torrent['announce_urls'] ?? '[]'), true);
            $urls = is_array($urls) ? array_values(array_filter($urls, 'is_string')) : [];
            $trackers = $this->scraper->detail((string) $torrent['info_hash'], $urls);
        }

        return [
            'actif' => true,
            'seeders' => (int) ($torrent['public_seeders'] ?? 0),
            'leechers' => (int) ($torrent['public_leechers'] ?? 0),
            'completed' => (int) ($torrent['public_completed'] ?? 0),
            'trackers' => $trackers,
        ];
    }

    /**
     * Relève à la demande les trackers publics d'un torrent.
     *
     * Attendre le passage de la tâche planifiée pour savoir si un tracker
     * répond n'a pas de sens quand on est en train de diagnostiquer.
     */
    public function rescrape(Request $request): Response
    {
        $id = (int) $request->route('id');
        $torrent = $this->torrents->findActiveById($id);

        if ($torrent === null) {
            throw new NotFoundException('Ce torrent est introuvable.');
        }

        if ((int) ($torrent['is_public'] ?? 0) !== 1) {
            $this->flash('danger', 'Ce torrent n\'est pas public : il n\'a pas de tracker d\'origine.');

            return $this->redirect('/administration/torrents/' . $id . '/diagnostic');
        }

        $urls = json_decode((string) ($torrent['announce_urls'] ?? '[]'), true);
        $urls = is_array($urls) ? array_values(array_filter($urls, 'is_string')) : [];

        $trackers = $this->scraper->detail((string) $torrent['info_hash'], $urls);
        $releves = array_values(array_filter($trackers, static fn (array $t): bool => $t['ok']));

        if ($releves === []) {
            $this->flash('danger', 'Aucun tracker d\'origine n\'a répondu.');

            return $this->redirect('/administration/torrents/' . $id . '/diagnostic');
        }

        // Même règle d'agrégation que la tâche planifiée : le maximum par
        // tracker, jamais la somme — un pair annoncé sur deux trackers ne fait
        // pas deux pairs.
        $this->torrents->updatePublicStats(
            $id,
            max(array_column($releves, 'seeders')),
            max(array_column($releves, 'leechers')),
            max(array_column($releves, 'completed')),
        );

        $this->flash('success', sprintf(
            '%d tracker(s) d\'origine relevé(s) sur %d.',
            count($releves),
            count($trackers),
        ));

        return $this->redirect('/administration/torrents/' . $id . '/diagnostic?trackers=1');
    }

    /**
     * Rattrape un torrent que le tracker ne connaît pas.
     *
     * Un torrent publié hors du parcours normal — import, reprise de base,
     * tracker reparti de zéro — n'est enregistré nulle part et ne peut donc
     * être annoncé par personne. Constater le manque sans offrir de le réparer
     * obligerait à passer par la ligne de commande pour un seul torrent.
     */
    public function register(Request $request): Response
    {
        $id = (int) $request->route('id');
        $torrent = $this->torrents->findActiveById($id);

        if ($torrent === null) {
            throw new NotFoundException('Ce torrent est introuvable.');
        }

        $this->actions->registerWithTracker($id);

        // Relecture : c'est le tracker qui dit s'il le connaît désormais, pas
        // le fait que l'appel n'ait rien levé — la synchronisation avale ses
        // échecs pour ne jamais casser une action du web.
        $etat = $this->tracker->torrentPeers($id);

        if ($etat['statut'] === TrackerClient::SWARM_OK) {
            $this->flash('success', 'Torrent enregistré auprès du tracker.');
        } else {
            $this->flash('danger', 'Le tracker n\'a pas confirmé l\'enregistrement : vérifiez qu\'il répond.');
        }

        return $this->redirect('/administration/torrents/' . $id . '/diagnostic');
    }
}
