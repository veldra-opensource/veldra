<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use AtlasTorrent\Services\Torrent\TorrentSuggestionService;
use AtlasTorrent\Services\Torrent\UploadFormReader;

/**
 * Aides du formulaire d'envoi : lecture du .torrent avant publication,
 * correspondances proposées et affiche d'une correspondance.
 */
final class UploadAssistController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly TorrentFileReader $reader,
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentSuggestionService $suggestor,
        private readonly UploadFormReader $form,
    ) {
        parent::__construct($view, $session);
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
            $metadata = $this->reader->read($this->form->torrentFile($request));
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
}
