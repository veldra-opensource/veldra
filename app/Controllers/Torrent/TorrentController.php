<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Support\Attachment;
use AtlasTorrent\Repositories\TorrentTagRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\DownloadGuard;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentBrowser;
use AtlasTorrent\Support\TorrentRequestFilters;

/**
 * Catalogue des torrents : liste, détail, téléchargement, favoris, commentaires.
 *
 * La lecture passe par TorrentBrowser, l'écriture par TorrentActionService.
 * Les permissions sont portées par les middlewares des routes ; le contrôleur
 * n'ajoute que le contrôle d'appartenance quand une action est propre à un
 * compte (favori, commentaire).
 */
final class TorrentController extends Controller
{
    public const RULES_COMMENT = 'required|string|min:2|max:20000';

    /** Présentations acceptées, la première faisant office de défaut. */
    private const VIEWS = ['cartes', 'liste', 'galerie'];

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentBrowser $browser,
        private readonly TorrentActionService $actions,
        private readonly PreferenceService $preferences,
        private readonly DownloadGuard $downloadGuard,
        private readonly TorrentTagRepository $tagRepository,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $search = trim((string) $request->string('q'));
        $category = $request->string('categorie') !== '' ? (string) $request->string('categorie') : null;
        $freeleech = in_array($request->string('freeleech'), ['1', 'true', 'oui'], true);
        $exclusive = in_array($request->string('exclusif'), ['1', 'true', 'oui'], true);
        $attributs = TorrentRequestFilters::attributeFilters(
            is_array($request->query('attr')) ? $request->query('attr') : [],
        );
        $vue = $this->viewMode($request, (int) $this->auth->id());
        $sort = TorrentRequestFilters::sort((string) $request->string('tri'));
        $tagsChoisis = array_values(array_filter(
            array_map('strval', is_array($request->query('tags')) ? $request->query('tags') : []),
            static fn (string $s): bool => $s !== '',
        ));

        $periode = TorrentRequestFilters::period((string) $request->string('periode'));
        $filtres = $tagsChoisis !== [] ? ['tags' => $tagsChoisis] : [];

        if ($periode !== null) {
            $filtres['published_within'] = TorrentRequestFilters::PERIODS[$periode];
        }

        // « Masquer mes envois » : réservé aux membres connectés, sans quoi le
        // filtre n'aurait personne à écarter.
        $userId = (int) $this->auth->id();
        $masquerMesEnvois = $this->hideOwnUploads($request, $userId);

        if ($masquerMesEnvois) {
            $filtres['exclude_uploader_id'] = $userId;
        }

        $page = $this->page($request);

        return $this->render('torrents.index', [
            'title' => 'Torrents',
            'active' => 'torrents',
            // Surtout pas « view » : les vues reçoivent déjà $view, l'objet
            // View lui-même, et la clé serait écrasée sans un mot.
            'viewMode' => $vue,
            'allTags' => $this->tagRepository->listAll(),
            'tagsChoisis' => $tagsChoisis,
            'periode' => $periode,
            'masquerMesEnvois' => $masquerMesEnvois,
            'browse' => $this->browser->index(
                $page,
                (int) $this->auth->id(),
                $search,
                $category,
                $freeleech,
                $sort,
                $exclusive,
                $attributs,
                $filtres,
            ),
        ]);
    }

    /**
     * Fiche technique d'un torrent, pour la consultation au survol.
     *
     * Servie à part de la page : charger toutes les fiches d'un catalogue
     * d'avance transporterait des dizaines de kilo-octets que personne ne
     * lirait.
     */
    public function nfo(Request $request): Response
    {
        $nfo = $this->browser->nfo((int) $request->route('id'), (int) $this->auth->id());

        return new JsonResponse([
            'nfo' => $nfo['nfo'],
            'generated' => $nfo['nfo_source'] === 'generated',
        ]);
    }

    /**
     * Présentation choisie pour le catalogue.
     *
     * L'URL fait foi quand elle en porte une — le choix reste ainsi partageable
     * et compatible avec un lien mis en favori. En son absence, on reprend la
     * préférence du membre, enregistrée au moment du clic pour qu'elle survive
     * à la visite suivante.
     */
    private function viewMode(Request $request, int $userId): string
    {
        $demandee = (string) $request->string('vue');

        if (!in_array($demandee, self::VIEWS, true)) {
            return $userId > 0
                ? $this->preferences->get($userId, 'display.torrent_view')
                : self::VIEWS[0];
        }

        if ($userId > 0 && $this->preferences->get($userId, 'display.torrent_view') !== $demandee) {
            $this->preferences->set($userId, 'display.torrent_view', $demandee);
        }

        return $demandee;
    }

    /**
     * Faut-il cacher les torrents publiés par le membre ?
     *
     * Le formulaire de filtres envoie `filtres=1` : son état (case cochée ou
     * non) fait alors foi et devient la préférence du membre, reprise à la
     * visite suivante. Sans formulaire (menu, pagination, pastilles de
     * catégorie), un `masquer_mes_envois` explicite dans l'URL reste valable
     * pour un lien partagé ; à défaut, on reprend la préférence enregistrée.
     */
    private function hideOwnUploads(Request $request, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $demande = in_array($request->string('masquer_mes_envois'), ['1', 'true', 'oui'], true);

        if ($request->query('filtres') !== null) {
            if ($this->preferences->enabled($userId, 'display.hide_own_uploads') !== $demande) {
                $this->preferences->set($userId, 'display.hide_own_uploads', $demande ? '1' : '0');
            }

            return $demande;
        }

        return $demande || $this->preferences->enabled($userId, 'display.hide_own_uploads');
    }

    public function show(Request $request): Response
    {
        $page = $this->page($request);
        $view = $this->browser->show((int) $request->route('id'), $page, (int) $this->auth->id());

        // Commentaires, validation, essaim : la fiche est ouverte, ses
        // notifications sont vues (le statut est partagé avec l'application).
        $this->notifications->markSeen((int) $this->auth->id(), 'torrent', (int) $request->route('id'));

        return $this->render('torrents.show', [
            'title' => (string) $view['torrent']['title'],
            'active' => 'torrents',
            ...$view,
        ]);
    }

    /**
     * Téléchargement du fichier .torrent : réponse binaire, pas de rendu.
     */
    public function download(Request $request): Response
    {
        $user = $this->auth->user() ?? throw new ForbiddenException();

        $this->downloadGuard->assertAllowed($user);

        $metainfo = $this->actions->metainfo((int) $request->route('id'), $user->id);

        return (new Response($metainfo['content'], 200, Attachment::headers(
            $metainfo['filename'],
            'application/x-bittorrent',
            strlen($metainfo['content']),
        )));
    }

    public function toggleFavorite(Request $request): Response
    {
        $isFavorite = $this->actions->toggleFavorite((int) $request->route('id'), (int) $this->auth->id());

        $this->flash('success', $isFavorite ? 'Ajouté aux favoris.' : 'Retiré des favoris.');

        return $this->back($request, '/torrents/' . (int) $request->route('id'));
    }

    public function comment(Request $request): Response
    {
        $data = $this->validate($request, ['content' => self::RULES_COMMENT]);
        $this->actions->comment((int) $request->route('id'), (int) $this->auth->id(), (string) $data['content']);

        $this->flash('success', 'Commentaire publié.');

        return $this->back($request, '/torrents/' . (int) $request->route('id'));
    }

    public function replyComment(Request $request): Response
    {
        $data = $this->validate($request, ['content' => self::RULES_COMMENT]);
        $this->actions->replyToComment(
            (int) $request->route('id'),
            (int) $request->route('commentId'),
            (int) $this->auth->id(),
            (string) $data['content'],
        );

        $this->flash('success', 'Réponse publiée.');

        return $this->back(
            $request,
            '/torrents/' . (int) $request->route('id') . '#comment-' . (int) $request->route('commentId'),
        );
    }

    public function voteComment(Request $request): Response
    {
        $active = $this->actions->toggleCommentVote(
            (int) $request->route('id'),
            (int) $request->route('commentId'),
            (int) $this->auth->id(),
        );

        $count = $this->actions->commentVoteCount((int) $request->route('commentId'));

        // Avec JavaScript, la bascule se fait sans recharger la page ; sans
        // JavaScript, le formulaire renvoie normalement vers la page du torrent.
        if ($request->expectsJson()) {
            return $this->json(['active' => $active, 'count' => $count]);
        }

        $this->flash('success', $active ? 'Vote enregistré.' : 'Vote retiré.');

        return $this->back($request, '/torrents/' . (int) $request->route('id'));
    }

    private function page(Request $request): int
    {
        return max(1, $request->integer('page', 1) ?? 1);
    }

}
