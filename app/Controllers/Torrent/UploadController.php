<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\SwarmRefreshService;
use AtlasTorrent\Services\Torrent\TmdbBackfillService;
use AtlasTorrent\Services\Torrent\SeedVerificationService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TitleConventionChecker;
use AtlasTorrent\Services\Torrent\TitleCorrectionService;
use AtlasTorrent\Services\Torrent\TorrentPublishService;
use AtlasTorrent\Services\Torrent\UploadFormReader;
use AtlasTorrent\Services\Torrent\TorrentScreenshotService;

/**
 * Publication d'un torrent.
 *
 * Le contrôleur valide la forme des champs et délègue tout le reste : la
 * lecture du .torrent, les droits et la décision « en ligne ou en attente »
 * appartiennent au service.
 */
final class UploadController extends Controller
{
    use FlashesPublication;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentPublishService $publisher,
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentActionService $actions,
        private readonly TorrentScreenshotService $screenshots,
        private readonly SwarmRefreshService $swarm,
        private readonly SeedVerificationService $seedCheck,
        private readonly TmdbBackfillService $tmdbNow,
        private readonly TitleCorrectionService $titleFix,
        private readonly UploadFormReader $form,
    ) {
        parent::__construct($view, $session);
    }

    public function show(): Response
    {
        $userId = (int) $this->auth->id();

        if ($this->publisher->uploadsSuspended($userId)) {
            return $this->render('torrents.upload-suspended', ['title' => 'Envois suspendus', 'active' => 'upload']);
        }

        $unpublished = $this->publications->ownUnpublished($userId);
        $pending = [];
        foreach ($unpublished as $item) {
            if ($item['status'] === 'pending') {
                $pending[(int) $item['id']] = $userId;
            }
        }
        $seeds = $pending === [] ? [] : $this->seedCheck->statuses($pending);

        return $this->render('torrents.upload', [
            'title' => 'Publier un torrent',
            'active' => 'upload',
            'options' => $this->publisher->formOptions($userId)
                + ['maxScreenshots' => $this->screenshots->maxPerTorrent()],
            'unpublished' => $unpublished,
            'publicationSeeds' => $seeds,
        ]);
    }

    public function store(Request $request): Response
    {
        $userId = (int) $this->auth->id();

        try {
            $result = $this->submit($request, $userId);
            $this->screenshots->append($result['id'], $request->files('screenshots'));
        } catch (DuplicateTorrentException $doublon) {
            // Dépôt d'un fichier déjà publié, à l'empreinte près. Le refus est
            // détaillé par la vue upload : fiche existante, téléchargement du
            // .torrent, ou ajout du tracker à un client qui a déjà les données.
            $this->session->flash('duplicate', [
                'id' => $doublon->torrentId(),
                'title' => $doublon->title(),
                'status' => $doublon->torrentStatus(),
            ]);
            $this->session->flash('old', $request->all());

            return $this->redirect('/upload');
        } catch (UploadException | ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
            $this->session->flash('old', $request->all());

            return $this->redirect('/upload');
        }

        // Titre dans l'ordre de la convention avant la recherche TMDB : le
        // staff retrouve l'ancien titre dans le journal.
        $correction = $this->titleFix->applyOnPublication($result['id']);

        // Fiche et affiche TMDB tout de suite : la publication apparaît avec sa
        // pochette au lieu d'attendre la prochaine passe du rattrapage.
        $this->tmdbNow->completeNew($result['id']);

        if ($result['pending']) {
            // Le tracker doit connaître la publication en attente : sans lui,
            // l'auteur ne peut pas annoncer — donc pas prouver son seed,
            // condition de validation (« soit tu seed, soit on valide pas »).
            $enregistre = $this->actions->registerPendingWithTracker($result['id']);

            // Les compteurs d'essaim dès maintenant : si la publication vient
            // d'un tracker public, ses seedeurs réels sont relevés tout de
            // suite, sans attendre la prochaine passe de la tâche planifiée.
            $this->swarm->refreshForTorrent($result['id']);

            $this->flashPublication(
                'Votre torrent est envoyé. Mettez votre client en seed pour prouver la release : le staff validera quand il vous verra seed.'
                . $this->namingAdvice($request, $correction),
                $enregistre,
            );

            return $this->redirect('/upload');
        }

        // Publication immédiate : le tracker doit connaître le torrent avant
        // que quiconque puisse l'annoncer, et la fiche doit montrer les
        // seedeurs réels (privés comme publics) dès la première visite.
        $enregistre = $this->actions->registerWithTracker($result['id']);
        $this->swarm->refreshForTorrent($result['id']);
        $this->flashPublication('Votre torrent est en ligne.' . $this->namingAdvice($request, $correction), $enregistre);

        return $this->redirect('/torrents/' . $result['id']);
    }

    /**
     * Rappel de la convention de nommage quand le titre est incomplet, et
     * compte rendu d'une correction d'ordre faite automatiquement.
     *
     * Simple conseil : la publication n'est pas refusée pour autant.
     *
     * @param array{from: string, to: string}|null $correction
     */
    private function namingAdvice(Request $request, ?array $correction): string
    {
        $titre = $correction['to'] ?? (string) $request->input('title', '');
        $phrase = TitleConventionChecker::sentence($titre);
        $conseil = $correction === null ? TitleConventionChecker::suggestion($titre) : null;
        $fait = $correction === null
            ? ''
            : sprintf('Titre remis dans l’ordre : « %s » devient « %s ».', $correction['from'], $correction['to']);

        if ($phrase === '' && $conseil === null && $fait === '') {
            return '';
        }

        return ' ' . trim($fait . ' ' . $phrase . ($conseil !== null ? ' Titre conseillé : ' . $conseil . '.' : '')
            . ' Voir la page Publier du wiki pour faciliter la validation.');
    }

    /**
     * @param array<string, mixed> $overrides Champs qui remplacent ceux de la requête.
     * @return array{id: int, pending: bool}
     */
    public function submit(Request $request, int $userId, array $overrides = [], bool $forcePending = false): array
    {
        // Champs complétés côté serveur (fiche TMDB de la publication API) :
        // ils passent par la même validation que ceux du membre.
        $input = array_replace($request->all(), $overrides);

        $data = Validator::make($input, [
            'title' => 'nullable|string|max:255',
            'category_id' => 'required|integer',
            'team_id' => 'nullable|integer',
            'show_uploader' => 'nullable|integer',
            'description' => 'required|string|min:20|max:20000',
            'tmdb_id' => 'nullable|integer',
            'tmdb_type' => 'nullable|string|max:5',
            'tmdb_url' => 'nullable|string|max:255',
            'imdb_id' => 'nullable|string|max:20',
            'tvdb_id' => 'nullable|integer',
            'musicbrainz_id' => 'nullable|string|max:36',
            'request_id' => 'nullable|integer',
        ], [
            'category_id.required' => 'Choisissez une catégorie.',
            'description.required' => 'Décrivez ce que vous publiez.',
            'description.min' => 'La description doit compter au moins 20 caractères.',
        ])->validate();

        $this->screenshots->assertAcceptable($request->files('screenshots'));
        $contents = $this->form->torrentFile($request);

        return $this->publisher->publish($userId, $contents, [
            'title' => $data['title'] ?? null,
            'category_id' => $data['category_id'],
            'team_id' => $data['team_id'] ?? null,
            'show_uploader' => ($data['show_uploader'] ?? null) === '1',
            'description' => $data['description'],
            'is_freeleech' => $request->string('is_freeleech') === '1',
            'is_exclusive' => $request->string('is_exclusive') === '1',
            'attributes' => (array) ($input['attributes'] ?? []),
            'nfo' => $this->form->nfo($request),
            ...$this->form->tmdbChoice($data),
            'imdb_id' => $data['imdb_id'] ?? null,
            'tvdb_id' => $data['tvdb_id'] ?? null,
            'musicbrainz_id' => ($data['musicbrainz_id'] ?? '') === '' ? null : $data['musicbrainz_id'],
            'request_id' => $data['request_id'] ?? null,
        ], $forcePending);
    }

}
