<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\TorrentTagRepository;
use AtlasTorrent\Services\SearchService;
use AtlasTorrent\Services\Torrent\TorrentBrowser;
use AtlasTorrent\Support\TorrentRequestFilters;

/**
 * Recherche globale, cible de la barre de la barre supérieure.
 *
 * Elle existe désormais : le champ pointait vers une route absente et
 * répondait 404 sur toutes les pages du site.
 */
final class SearchController extends Controller
{
    /** Requêtes de propositions tolérées par minute et par membre. */
    private const SUGGESTIONS_PER_MINUTE = 120;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly SearchService $search,
        private readonly UserRepository $users,
        private readonly TorrentRepository $torrents,
        private readonly TorrentBrowser $browser,
        private readonly TorrentTagRepository $tags,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $query = $request->string('q');

        return $this->render('search.index', [
            'title' => $query === '' ? 'Recherche' : 'Recherche : ' . $query,
            'active' => '',
            'results' => $this->search->search($query, (int) $this->auth->id()),
            'minLength' => SearchService::MIN_LENGTH,
        ]);
    }

    /**
     * Recherche avancée du catalogue : filtres de taille, de dates, de
     * seedeurs, d'uploader et de tags, en plus des filtres du catalogue.
     *
     * Chaque filtre est validé ici, dans l'URL et dans le formulaire. Un filtre
     * invalide est ignoré, jamais interprété : la page répond, avec ce qui
     * reste de lisible dans la requête.
     */
    public function advanced(Request $request): Response
    {
        $page = max(1, (int) ($request->integer('page', 1) ?? 1));

        $attributs = TorrentRequestFilters::attributeFilters(
            is_array($request->query('attr')) ? $request->query('attr') : [],
        );

        $sort = TorrentRequestFilters::sort((string) $request->string('tri'));

        $inputs = [
            'q' => trim((string) $request->string('q')),
            'categorie' => (string) $request->string('categorie'),
            'taille_min' => (string) $request->string('taille_min'),
            'taille_max' => (string) $request->string('taille_max'),
            'ajoute_apres' => (string) $request->string('ajoute_apres'),
            'ajoute_avant' => (string) $request->string('ajoute_avant'),
            'seedeurs_min' => (string) $request->string('seedeurs_min'),
            'uploader' => trim((string) $request->string('uploader')),
            'tags' => TorrentRequestFilters::tagSlugs($request->query('tags')),
        ];

        $filtres = TorrentRequestFilters::advancedFilters($inputs);

        $browse = $this->browser->index(
            $page,
            (int) $this->auth->id(),
            $inputs['q'],
            $inputs['categorie'] !== '' ? $inputs['categorie'] : null,
            in_array($request->string('freeleech'), ['1', 'true', 'oui'], true),
            $sort,
            in_array($request->string('exclusif'), ['1', 'true', 'oui'], true),
            $attributs,
            $filtres,
        );

        return $this->render('search.advanced', [
            'title' => 'Recherche avancée',
            'active' => '',
            'browse' => $browse,
            'allTags' => $this->tags->listAll(),
            'inputs' => $inputs,
            'sortOptions' => [
                'recent' => 'Ajout récent',
                'seeders' => 'Plus de seedeurs',
                'leechers' => 'Plus de leechers',
                'size' => 'Plus gros',
                'name' => 'Nom',
            ],
            // Paramètres à conserver dans la pagination : tous les filtres,
            // avec les vides retirés pour garder des URLs courtes.
            'queryParams' => array_filter(
                [
                    'q' => $inputs['q'],
                    'categorie' => $inputs['categorie'],
                    'taille_min' => $inputs['taille_min'],
                    'taille_max' => $inputs['taille_max'],
                    'ajoute_apres' => $inputs['ajoute_apres'],
                    'ajoute_avant' => $inputs['ajoute_avant'],
                    'seedeurs_min' => $inputs['seedeurs_min'],
                    'uploader' => $inputs['uploader'],
                    'tags' => $inputs['tags'] !== [] ? $inputs['tags'] : null,
                    'freeleech' => in_array($request->string('freeleech'), ['1', 'true', 'oui'], true) ? '1' : null,
                    'exclusif' => in_array($request->string('exclusif'), ['1', 'true', 'oui'], true) ? '1' : null,
                    'tri' => $sort !== 'recent' ? $sort : null,
                ],
                static fn ($value): bool => $value !== null && $value !== '',
            ),
        ]);
    }

    /**
     * Pseudos proposés pendant la frappe.
     *
     * Ne divulgue rien de plus que la recherche globale, ouverte à tout membre
     * depuis la barre supérieure : le pseudo est public sur un tracker, il
     * s'affiche sur chaque torrent et chaque message du forum. La réponse s'en
     * tient d'ailleurs au strict nécessaire — pseudo et avatar — sans ratio,
     * ni ancienneté, ni rien qui relève du profil.
     *
     * Deux caractères au minimum : sur une seule lettre, la liste ne
     * proposerait rien d'utile et reviendrait à énumérer les membres.
     */
    public function users(Request $request): Response
    {
        $terme = trim((string) $request->string('q'));

        if (mb_strlen($terme) < 2) {
            return new JsonResponse(['items' => []]);
        }

        $membres = array_map(
            static fn (array $row): array => [
                'username' => (string) $row['username'],
                'avatar' => $row['avatar_path'] !== null ? (string) $row['avatar_path'] : null,
            ],
            $this->users->search($terme, 8),
        );

        return new JsonResponse(['items' => $membres]);
    }

    /**
     * Propositions à la frappe pour la barre de recherche.
     *
     * Réservée aux membres connectés, comme la recherche elle-même : la liste
     * dit ce que contient le catalogue.
     */
    public function suggestions(Request $request): Response
    {
        $userId = (int) $this->auth->id();

        // La liste part à chaque mot tapé : le plafond est large pour ne
        // jamais gêner quelqu'un qui cherche, mais il existe, car cette
        // adresse énumérerait le catalogue bien plus vite qu'une page de
        // résultats — que le site plafonne déjà. Dépassé, la liste se tait
        // au lieu de renvoyer une erreur : rien ne clignote à l'écran.
        $cle = 'search:suggest:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::SUGGESTIONS_PER_MINUTE)) {
            return new JsonResponse(['items' => []]);
        }

        $this->limiter->hit($cle, 60);

        return new JsonResponse(['items' => $this->search->suggest($request->string('q'), $userId)]);
    }

    /**
     * Titres proposés pendant la frappe, pour le diagnostic d'essaim.
     *
     * Réservé au staff (admin.statistics) : l'endpoint sert un outil
     * d'exploitation, il ne doit pas devenir un moyen d'énumérer le catalogue
     * autrement qu'à travers la recherche, ouverte à tous par ailleurs.
     */
    public function torrents(Request $request): Response
    {
        $terme = trim((string) $request->string('q'));

        if (mb_strlen($terme) < 2) {
            return new JsonResponse(['items' => []]);
        }

        $torrents = array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
            ],
            $this->torrents->searchActiveByTitle($terme, 8),
        );

        return new JsonResponse(['items' => $torrents]);
    }
}
