<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\NotificationRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Torrent\TmdbReference;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentPublishService;
use AtlasTorrent\Services\Torrent\TorrentRemovalService;
use AtlasTorrent\Services\Torrent\TorrentScreenshotService;
use AtlasTorrent\Services\Torrent\UploadFormReader;

/**
 * Correction et retrait, par son auteur, d'une publication existante.
 *
 * Même règle que l'envoi : le contrôleur valide la forme des champs, les
 * droits et les effets appartiennent aux services.
 */
final class TorrentEditController extends Controller
{
    use FlashesPublication;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly TorrentPublishService $publisher,
        private readonly TorrentActionService $actions,
        private readonly TorrentScreenshotService $screenshots,
        private readonly TorrentFileRepository $files,
        private readonly TorrentRemovalService $removal,
        private readonly NotificationRepository $notifications,
        private readonly TmdbReference $tmdbReference,
        private readonly UploadFormReader $form,
    ) {
        parent::__construct($view, $session);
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
                'nfo' => $this->form->nfo($request),
                ...$this->form->tmdbChoice($data),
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
}
