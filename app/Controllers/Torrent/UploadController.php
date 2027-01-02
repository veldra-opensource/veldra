<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Support\Attachment;
use AtlasTorrent\Support\ZipWriter;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\SwarmRefreshService;
use AtlasTorrent\Services\Torrent\TmdbBackfillService;
use AtlasTorrent\Services\Torrent\TmdbReference;
use AtlasTorrent\Services\Torrent\SeedVerificationService;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TitleConventionChecker;
use AtlasTorrent\Services\Torrent\TitleCorrectionService;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use AtlasTorrent\Services\Torrent\TorrentPublishService;
use AtlasTorrent\Services\Torrent\TorrentRemovalService;
use AtlasTorrent\Services\Torrent\TorrentScreenshotService;
use AtlasTorrent\Services\Torrent\TorrentSuggestionService;

/**
 * Publication d'un torrent.
 *
 * Le contrôleur valide la forme des champs et délègue tout le reste : la
 * lecture du .torrent, les droits et la décision « en ligne ou en attente »
 * appartiennent au service.
 */
final class UploadController extends Controller
{
    /** Un envoi PHP plus gros que cela n'est pas un fichier .torrent. */
    private const MAX_TORRENT_BYTES = 2_097_152;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentPublishService $publisher,
        private readonly TorrentFileReader $reader,
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentActionService $actions,
        private readonly TorrentScreenshotService $screenshots,
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentSuggestionService $suggestor,
        private readonly SwarmRefreshService $swarm,
        private readonly NotificationRepository $notifications,
        private readonly TorrentFileRepository $files,
        private readonly TorrentRemovalService $removal,
        private readonly SeedVerificationService $seedCheck,
        private readonly TmdbReference $tmdbReference,
        private readonly TmdbBackfillService $tmdbNow,
        private readonly TitleCorrectionService $titleFix,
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

    /**
     * Fichier .torrent d'un de ses propres envois en attente.
     *
     * Un envoi bloqué faute de seed se débloque en remettant le fichier dans
     * son client : encore faut-il pouvoir le récupérer.
     */
    public function downloadPending(Request $request): Response
    {
        $metainfo = $this->actions->pendingMetainfo((int) $request->route('id'), (int) $this->auth->id());

        return new Response($metainfo['content'], 200, Attachment::headers(
            $metainfo['filename'],
            'application/x-bittorrent',
            strlen($metainfo['content']),
        ));
    }

    /**
     * Tous ses envois en attente, en une archive.
     *
     * Reprendre vingt torrents un par un décourage ; l'archive se glisse d'un
     * bloc dans le client BitTorrent.
     */
    public function downloadPendingArchive(): Response
    {
        $userId = (int) $this->auth->id();
        $archive = new ZipWriter();

        foreach ($this->publications->ownUnpublished($userId) as $envoi) {
            if (($envoi['status'] ?? '') !== 'pending') {
                continue;
            }

            // Un torrent retiré entre l'affichage de la page et le clic ne doit
            // pas faire échouer toute l'archive.
            try {
                $metainfo = $this->actions->pendingMetainfo((int) $envoi['id'], $userId);
            } catch (NotFoundException) {
                continue;
            }

            $archive->add($metainfo['filename'], $metainfo['content']);
        }

        if ($archive->isEmpty()) {
            $this->flash('danger', 'Aucun envoi en attente à télécharger.');

            return $this->redirect('/upload#mes-envois');
        }

        $contenu = $archive->build();

        return new Response($contenu, 200, Attachment::headers(
            'veldra-envois-en-attente.zip',
            'application/zip',
            strlen($contenu),
        ));
    }

    /**
     * Formulaire de correction d'une publication existante.
     */
    public function edit(Request $request): Response
    {
        $userId = (int) $this->auth->id();
        $torrentId = (int) $request->route('id');
        $torrent = $this->publisher->editable($torrentId, $userId);

        if ($torrent === null) {
            throw new ForbiddenException('Vous ne pouvez pas modifier cette publication.');
        }

        return $this->render('torrents.edit', [
            'title' => 'Modifier « ' . $torrent['title'] . ' »',
            'active' => 'torrents',
            'torrent' => $torrent,
            'options' => $this->publisher->formOptions($userId),
            'selected' => $this->publisher->selectedAttributes($torrentId),
            // Tout le torrent est montré, pas seulement ce qui se corrige : un
            // refus pour « manque d'information » se répare en voyant l'ensemble.
            'files' => $this->files->listForTorrent($torrentId),
            'screenshots' => $this->screenshots->listFor($torrentId),
            'maxScreenshots' => $this->screenshots->maxPerTorrent(),
            // Lien de l'œuvre déjà associée : le champ se corrige en voyant ce
            // qui est enregistré, pas à l'aveugle.
            'tmdbUrl' => $this->tmdbReference->url($torrent),
            // Le motif d'un refus n'est porté que par la notification envoyée
            // à l'auteur : on le lui remontre ici, là où il peut corriger.
            'refus' => (string) $torrent['status'] === 'removed'
                ? $this->notifications->latestTitleAbout($userId, 'torrent.rejected', 'torrent', $torrentId)
                : null,
        ]);
    }

    public function update(Request $request): Response
    {
        $torrentId = (int) $request->route('id');

        $data = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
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
        ], [
            'title.required' => 'Le titre ne peut pas être vide.',
            'category_id.required' => 'Choisissez une catégorie.',
            'description.min' => 'La description doit compter au moins 20 caractères.',
        ])->validate();

        try {
            $this->screenshots->assertAcceptable($request->files('screenshots'));
            $resultat = $this->publisher->update($torrentId, (int) $this->auth->id(), [
                'title' => $data['title'],
                'category_id' => $data['category_id'],
                'team_id' => $data['team_id'] ?? null,
                'show_uploader' => $data['show_uploader'] === '1',
                'description' => $data['description'],
                'is_freeleech' => $request->string('is_freeleech') === '1',
                'is_exclusive' => $request->string('is_exclusive') === '1',
                // Lu sur la requête : update() n'a pas de $input (c'est submit()
                // qui en construit un pour l'API). Le lire ici vidait tous les
                // attributs, et chaque groupe obligatoire était déclaré manquant.
                'attributes' => (array) ($request->all()['attributes'] ?? []),
                'nfo' => $this->readNfo($request),
                ...$this->tmdbChoice($data),
                'imdb_id' => ($data['imdb_id'] ?? '') === '' ? null : $data['imdb_id'],
                'tvdb_id' => ($data['tvdb_id'] ?? '') === '' ? null : $data['tvdb_id'],
                'musicbrainz_id' => ($data['musicbrainz_id'] ?? '') === '' ? null : $data['musicbrainz_id'],
            ]);

            // Les droits ont été vérifiés par update() : on retire d'abord, pour
            // que le plafond de captures compte la place libérée.
            $this->screenshots->remove(
                $torrentId,
                array_map('strval', (array) ($request->all()['remove_screenshots'] ?? [])),
            );
            $this->screenshots->append($torrentId, $request->files('screenshots'));
        } catch (UploadException | ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/torrents/' . $torrentId . '/modifier');
        }

        // Le tracker décide seul du freeleech à chaque annonce : sans cette
        // poussée, retirer le freeleech depuis la fiche le laisserait actif
        // côté tracker, et le téléchargement ne serait jamais débité.
        $enregistre = $resultat['status'] === 'pending'
            ? $this->actions->registerPendingWithTracker($torrentId)
            : $this->actions->registerWithTracker($torrentId);

        // Une modification de l'auteur repasse en validation : la modération
        // doit revoir ce qui change. Le torrent reste visible du membre qui
        // le modifie, mais son retour au catalogue attend le feu vert.
        $this->flashPublication(
            $resultat['pending']
                ? 'Publication mise à jour. Elle repasse en attente de validation par le staff.'
                : 'Publication mise à jour.',
            $enregistre,
        );

        // La fiche du catalogue n'existe que pour une publication en ligne :
        // un dépôt encore en attente y répondrait 404, alors que le
        // formulaire, lui, reste ouvert à son auteur et porte le message.
        return $this->redirect(
            $resultat['status'] === 'active'
                ? '/torrents/' . $torrentId
                : '/torrents/' . $torrentId . '/modifier',
        );
    }

    /**
     * Retire une publication du catalogue.
     */
    public function destroy(Request $request): Response
    {
        $torrentId = (int) $request->route('id');

        try {
            $resultat = $this->removal->remove($torrentId, (int) $this->auth->id());
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/torrents/' . $torrentId);
        }

        // Désengagement : d'autres membres seedent encore, le torrent reste au
        // catalogue et le tracker continue de l'annoncer. Il n'y a rien à
        // couper, seul le lien d'auteur tombe.
        if (!$resultat['retired']) {
            $this->flash(
                'success',
                'Le torrent reste au catalogue : d\'autres membres le seedent. Il ne vous est plus attribué.',
            );

            return $this->redirect('/torrents/' . $torrentId);
        }

        // Le tracker cesse d'annoncer la release : la laisser annoncée
        // continuerait de faire compter du trafic pour un torrent retiré.
        $this->actions->unregisterFromTracker($torrentId);
        $this->flash('success', 'Publication retirée du catalogue.');

        return $this->redirect('/torrents');
    }

    /**
     * Lit un .torrent choisi et renvoie ce qu'il décrit, avant publication.
     *
     * Le nom du contenu se trouve **dans** le fichier, pas dans son nom de
     * fichier : il faut le décoder pour le connaître. C'est le serveur qui s'en
     * charge, avec l'analyseur de la publication — un second décodeur écrit en
     * JavaScript finirait par diverger, et le membre verrait un titre que le
     * serveur n'aurait jamais accepté.
     *
     * Effet de bord utile : une erreur de fichier se voit tout de suite, avant
     * d'avoir rédigé une description.
     */
    public function inspect(Request $request): Response
    {
        try {
            $metadata = $this->reader->read($this->readUpload($request));
        } catch (UploadException $refus) {
            return new JsonResponse(['message' => $refus->getMessage()], 422);
        }

        // Liste des fichiers : limitée aux 50 premiers pour ne pas saturer
        // la réponse JSON sur un torrent de milliers de fichiers. Le compte
        // total reste exact.
        $fileList = [];
        $maxShow = 50;
        foreach ($metadata['files'] as $i => $f) {
            if ($i >= $maxShow) {
                break;
            }
            $fileList[] = [
                'path' => $f['path'],
                'size' => $f['size'],
            ];
        }

        return new JsonResponse([
            'title' => $metadata['name'],
            'size' => $metadata['size'],
            'files' => count($metadata['files']),
            'file_list' => $fileList,
            'file_list_truncated' => count($metadata['files']) > $maxShow,
            'private' => $metadata['private'],
            'public' => $metadata['is_public'],
            // Indice de type de contenu détecté des extensions de fichiers
            // présents dans le .torrent — plus fiable que le nom seul.
            'kind_hint' => $this->suggestor->detectKindFromFiles($metadata['files'], $metadata['name']),
        ]);
    }

    /**
     * Correspondances proposées pour le titre affiché.
     *
     * Le titre lu dans le .torrent est envoyé à des services externes (TMDB,
     * TVMaze, Open Library, iTunes) pour retrouver l'œuvre. La page l'annonce
     * et le service ne journalise rien du titre (Zero Log) ; ce POST reste un
     * geste du membre — un GET équivalent serait déclenchable par un simple
     * <img> externe, à son insu.
     */
    public function suggestions(Request $request): Response
    {
        $title = $request->string('q');
        $categoryId = $request->integer('category_id');
        $kindHint = $request->string('kind_hint');

        if ($title === '') {
            return new JsonResponse(['suggestions' => []]);
        }

        $categorySlug = null;

        if ($categoryId !== null) {
            $category = $this->categories->findActiveById($categoryId);
            $categorySlug = is_array($category) ? (string) ($category['slug'] ?? '') : null;
        }

        return new JsonResponse([
            'suggestions' => $this->suggestor->suggest($title, $categorySlug, $kindHint !== '' ? $kindHint : null),
            'note' => 'Le titre est envoyé à un service externe pour trouver une correspondance. '
                . 'Aucune de vos données n’est conservée.',
        ]);
    }

    /**
     * Affiche d'une correspondance, téléchargée pour être jointe aux captures.
     *
     * Le CDN TMDB ne laisse pas le navigateur lire ses images (pas d'en-têtes
     * CORS) et la CSP n'autorise aucune autre provenance : le serveur fait
     * l'aller-retour, après avoir vérifié que l'URL demandée est bien une
     * image du CDN TMDB et rien d'autre. La réponse se sert comme une capture
     * locale — modifiable, supprimable comme les autres.
     */
    public function suggestionImage(Request $request): Response
    {
        $url = $request->string('url');
        // use=thumb : miniature d'aperçu d'une carte, quota dédié. Sinon,
        // ajout d'une affiche aux captures, quota des images.
        $image = $url === ''
            ? null
            : ($request->string('use') === 'thumb'
                ? $this->suggestor->thumbnail($url)
                : $this->suggestor->image($url));

        if ($image === null) {
            return new JsonResponse(['message' => 'Cette affiche est indisponible.'], 422);
        }

        return new Response(
            $image['bytes'],
            200,
            [
                'Content-Type' => $image['mime'],
                'Content-Length' => (string) strlen($image['bytes']),
                'Content-Disposition' => 'inline; filename="' . $image['filename'] . '"',
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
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
     * Confirme la publication, en prévenant l'auteur si le tracker n'a pas
     * confirmé l'enregistrement.
     *
     * Sans cet avertissement, son client affiche « torrent non enregistré » et
     * forcer la réannonce n'y change rien : rien ne lui disait que la cause
     * était côté site, ni que la reprise est automatique. Un seul message : la
     * session ne garde qu'une alerte.
     */
    private function flashPublication(string $message, bool $enregistre): void
    {
        if ($enregistre) {
            $this->flash('success', $message);

            return;
        }

        $this->flash(
            'warning',
            $message . ' Le tracker n\'a pas encore confirmé ce torrent : votre client peut afficher une erreur '
            . 'd\'annonce d\'ici là. Un nouvel essai est fait automatiquement toutes les 5 minutes, inutile de le renvoyer.',
        );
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
        $contents = $this->readUpload($request);

        return $this->publisher->publish($userId, $contents, [
            'title' => $data['title'] ?? null,
            'category_id' => $data['category_id'],
            'team_id' => $data['team_id'] ?? null,
            'show_uploader' => ($data['show_uploader'] ?? null) === '1',
            'description' => $data['description'],
            'is_freeleech' => $request->string('is_freeleech') === '1',
            'is_exclusive' => $request->string('is_exclusive') === '1',
            'attributes' => (array) ($input['attributes'] ?? []),
            'nfo' => $this->readNfo($request),
            ...$this->tmdbChoice($data),
            'imdb_id' => $data['imdb_id'] ?? null,
            'tvdb_id' => $data['tvdb_id'] ?? null,
            'musicbrainz_id' => ($data['musicbrainz_id'] ?? '') === '' ? null : $data['musicbrainz_id'],
            'request_id' => $data['request_id'] ?? null,
        ], $forcePending);
    }

    /**
     * Œuvre retenue pour la fiche : celle collée à la main si elle l'a été,
     * celle trouvée automatiquement sinon.
     *
     * L'automatique reste la règle. Le champ n'existe que pour les cas où il
     * se trompe, et il ne pèse que s'il est rempli.
     *
     * @param array<string, mixed> $data
     * @return array{tmdb_id: ?string, tmdb_type: ?string}
     * @throws ValidationException Lien saisi mais illisible : le dire plutôt
     *                             que d'enregistrer une œuvre au hasard.
     */
    private function tmdbChoice(array $data): array
    {
        $saisie = trim((string) ($data['tmdb_url'] ?? ''));

        if ($saisie !== '') {
            $choix = $this->tmdbReference->parse($saisie);

            if ($choix === null) {
                throw new ValidationException([
                    'tmdb_url' => ['Lien TMDB non reconnu. Collez l’adresse de la fiche, par exemple https://www.themoviedb.org/movie/603.'],
                ]);
            }

            return ['tmdb_id' => (string) $choix['id'], 'tmdb_type' => $choix['type']];
        }

        return [
            'tmdb_id' => ($data['tmdb_id'] ?? '') === '' ? null : (string) $data['tmdb_id'],
            'tmdb_type' => ($data['tmdb_type'] ?? '') === '' ? null : (string) $data['tmdb_type'],
        ];
    }

    /**
     * Lit le .nfo s'il y en a un. Son absence n'est pas une erreur : la fiche
     * sera reconstituée à partir de ce que le site sait déjà.
     *
     * @throws UploadException
     */
    private function readNfo(Request $request): string
    {
        $file = $request->file('nfo');

        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return '';
        }

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new UploadException('L’envoi du fichier .nfo a échoué.');
        }

        $chemin = (string) ($file['tmp_name'] ?? '');

        if ($chemin === '' || !is_uploaded_file($chemin)) {
            throw new UploadException('Fichier .nfo introuvable.');
        }

        $contents = file_get_contents($chemin);

        if ($contents === false) {
            throw new UploadException('Le fichier .nfo est illisible.');
        }

        return $contents;
    }

    /**
     * Lit le fichier envoyé, sans jamais le conserver sur disque.
     *
     * Seul son contenu décodé nous intéresse : garder le fichier d'origine
     * n'apporterait rien, puisque celui remis au téléchargeur est reconstruit
     * avec sa propre clé d'annonce.
     *
     * @throws UploadException
     */
    private function readUpload(Request $request): string
    {
        $file = $request->file('torrent');

        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new UploadException('Choisissez un fichier .torrent.');
        }

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new UploadException('L’envoi du fichier a échoué.');
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_TORRENT_BYTES) {
            throw new UploadException('Le fichier .torrent est trop volumineux.');
        }

        $chemin = (string) ($file['tmp_name'] ?? '');

        if ($chemin === '' || !is_uploaded_file($chemin)) {
            throw new UploadException('Fichier envoyé introuvable.');
        }

        $contents = file_get_contents($chemin);

        if ($contents === false) {
            throw new UploadException('Le fichier envoyé est illisible.');
        }

        return $contents;
    }
}
