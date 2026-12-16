<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\SwarmHistoryRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentCommentRepository;
use AtlasTorrent\Repositories\TorrentCommentVoteRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Repositories\TorrentTagRepository;
use AtlasTorrent\Services\FreeleechService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\UploadEventService;
use AtlasTorrent\Services\TrackerClient;

/**
 * Consultation du catalogue de torrents.
 *
 * Lecture seule. Les compteurs seeders/leechers affichés sont ceux du tracker
 * lorsqu'il répond, sinon les valeurs stockées localement (repli). Les favoris
 * sont résolus pour le visiteur courant afin que la vue n'ait rien à tester.
 */
final class TorrentBrowser
{
    /**
     * Candidats lus par vitrine d'accueil, en multiple de la taille affichée :
     * de quoi remplacer les torrents sans seedeur qu'on écarte après coup.
     */
    private const HOME_OVERFETCH = 3;

    public function __construct(
        private readonly Config $config,
        private readonly TorrentRepository $torrents,
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentAttributeRepository $attributes,
        private readonly TorrentFileRepository $files,
        private readonly TorrentTagRepository $tags,
        private readonly TorrentScreenshotRepository $screenshots,
        private readonly TorrentCommentRepository $comments,
        private readonly TorrentCommentVoteRepository $votes,
        private readonly TorrentFavoriteRepository $favorites,
        private readonly TrackerClient $tracker,
        private readonly FreeleechService $freeleech,
        private readonly PreferenceService $preferences,
        // Optionnel et dernier : les jeux de tests construisent ce service par
        // arguments positionnels, l'événement d'upload est arrivé après eux.
        private readonly ?UploadEventService $uploadEvents = null,
        // Même principe : le graphique d'essaim est arrivé après les tests.
        private readonly ?SwarmHistoryRepository $swarmHistory = null,
        // Idem : les liens vers les fiches publiques sont arrivés en dernier.
        private readonly ?ExternalLinks $externalLinks = null,
        // Idem : les compteurs d'essaim ont été sortis d'ici pour être
        // partagés avec la recherche globale.
        private readonly ?SwarmStats $swarm = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(
        int $page,
        int $userId,
        string $search = '',
        ?string $categorySlug = null,
        bool $freeleechOnly = false,
        string $sort = 'recent',
        bool $exclusiveOnly = false,
        array $attributeFilters = [],
        array $filters = [],
    ): array {
        $perPage = max(1, (int) $this->config->get('site.pagination.torrents', 25));
        $category = $categorySlug !== null ? $this->categories->findActiveBySlug($categorySlug) : null;

        if ($categorySlug !== null && $category === null) {
            throw new NotFoundException();
        }

        $categoryId = $category !== null ? (int) $category['id'] : null;
        $favoriteIds = $userId > 0 ? $this->favorites->idsForUser($userId) : [];
        $hideAdult = $this->hideAdult($userId);

        // Les slugs de l'URL sont convertis en identifiants par la base : un
        // slug inconnu disparaît du filtre au lieu d'atteindre la requête.
        $attributeIds = $this->attributes->idsForFilters($attributeFilters);

        // Pendant un freeleech global, le filtre « freeleech » n'a plus
        // d'objet : tout le catalogue l'est. On relâche la condition SQL et on
        // marque les lignes à la lecture.
        $freeleechActive = $this->freeleech->isActive();
        $filterFreeleech = $freeleechOnly && !$freeleechActive;

        $items = $this->torrents->paginate(
            $perPage,
            max(0, ($page - 1) * $perPage),
            $search,
            $categoryId,
            $filterFreeleech,
            $sort,
            $favoriteIds,
            $userId,
            $exclusiveOnly,
            $attributeIds,
            $hideAdult,
            $filters,
        );
        $total = $this->torrents->countList(
            $search,
            $categoryId,
            $filterFreeleech,
            $exclusiveOnly,
            $attributeIds,
            $hideAdult,
            $filters,
        );

        $this->hydrateStats($items);
        $this->markWeeklyFreeleech($items);

        return [
            'items' => $items,
            'categories' => $this->categories->listWithCounts($hideAdult),
            'activeCategory' => $category,
            'activePath' => $category !== null ? $this->categories->ancestorsOf((string) $category['slug']) : [],
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'query' => $search,
            'freeleechOnly' => $freeleechOnly,
            'exclusiveOnly' => $exclusiveOnly,
            'sort' => $sort,
            'freeleechActive' => $freeleechActive,
            'freeleechReason' => $freeleechActive ? $this->freeleech->reason() : '',
            'uploadEventActive' => $this->uploadEvents?->isActive() ?? false,
            'uploadEventLabel' => $this->uploadEvents?->isActive() === true ? $this->uploadEvents->label() : '',
            'uploadEventUntil' => $this->uploadEvents?->until(),

            // Les groupes de la catégorie active alimentent les facettes ; sans
            // catégorie choisie, il n'y a pas de dimension commune à proposer.
            'attributeGroups' => $categoryId !== null
                ? $this->attributes->groupsForCategory($categoryId)
                : [],
            'attributeFilters' => $attributeFilters,
        ];
    }

    /**
     * Détail d'un torrent : infos, fichiers, tags, captures, commentaires.
     *
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function show(int $id, int $page, int $userId, string $commentSearch = ''): array
    {
        $torrent = $this->torrents->findActiveById($id, $this->hideAdult($userId)) ?? throw new NotFoundException();

        if ($this->freeleech->isActive()) {
            $torrent['is_freeleech'] = 1;
            $torrent['freeleech_active'] = true;
        }

        $torrent['is_favorite'] = $userId > 0 && $this->favorites->isFavorite($userId, $id);

        $stats = $this->tracker->torrentStats([$id]);
        $this->stats()->apply($torrent, $stats[$id] ?? null);

        $perPage = max(1, (int) $this->config->get('site.pagination.forum_posts', 20));

        $rootItems = $this->comments->paginateForTorrent($id, $perPage, max(0, ($page - 1) * $perPage));

        // Le fil est plat pour la vue : chaque racine est suivie de ses
        // réponses. Une réponse ne traverse jamais une coupure de page, elles
        // accompagnent toujours leur parent.
        $commentItems = [];

        foreach ($rootItems as $root) {
            $commentItems[] = $root;

            foreach ($this->comments->repliesForTorrent($id, (int) $root['id']) as $reply) {
                $commentItems[] = $reply;
            }
        }

        $commentIds = array_map(static fn (array $row): int => (int) $row['id'], $commentItems);

        return [
            'torrent' => $torrent,
            'categoryChain' => $this->categories->chainOf((int) $torrent['category_id']),
            'attributes' => $this->attributes->forTorrent($id),
            'files' => $this->files->listForTorrent($id),
            'tags' => $this->tags->listForTorrent($id),
            'screenshots' => $this->screenshots->listForTorrent($id),
            // Nommée comme la vue l'attend : en `comment_votes`, la clé
            // arrivait bien mais sous un nom que personne ne lisait, et chaque
            // membre voyait ses propres votes comme absents.
            'commentVotes' => $userId > 0 ? $this->votes->mineForComments($commentIds, $userId) : [],
            'comments' => [
                'items' => $commentItems,
                'page' => $page,
                'perPage' => $perPage,
                'total' => $this->comments->countForTorrent($id),
                'pages' => max(1, (int) ceil($this->comments->countRootsForTorrent($id) / $perPage)),
            ],
            // Courbe de population de l'essaim sur 30 jours. Null si la
            // collecte n'est pas configurée : la vue saura ne rien afficher.
            'swarmHistory' => $this->swarmHistory?->forTorrent($id, 30),
            'externalLinks' => $this->externalLinks?->forTorrent($torrent) ?? [],
        ];
    }

    /**
     * Tout ce que l'auteur a fourni pour un torrent en attente : la fiche de
     * modération, pour valider sans ouvrir le torrent. Ni statistiques
     * d'essaim ni commentaires : le torrent n'est pas encore en ligne.
     *
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function pending(int $id): array
    {
        $torrent = $this->torrents->findPendingById($id) ?? throw new NotFoundException();

        return [
            'torrent' => $torrent,
            'categoryChain' => $this->categories->chainOf((int) $torrent['category_id']),
            'attributes' => $this->attributes->forTorrent($id),
            'files' => $this->files->listForTorrent($id),
            'tags' => $this->tags->listForTorrent($id),
            'screenshots' => $this->screenshots->listForTorrent($id),
            'nfo' => $this->torrents->nfoOf($id, false, 'pending'),
        ];
    }

    /**
     * Fiche technique d'un torrent actif.
     *
     * @return array{nfo: string, nfo_source: string|null}
     * @throws NotFoundException
     */
    public function nfo(int $id, int $userId): array
    {
        return $this->torrents->nfoOf($id, $this->hideAdult($userId)) ?? throw new NotFoundException();
    }

    /**
     * Favoris d'un membre, paginés comme le catalogue.
     *
     * @return array<string, mixed>
     */
    public function favorites(int $userId, int $page): array
    {
        $perPage = max(1, (int) $this->config->get('site.pagination.torrents', 25));
        $hideAdult = $this->hideAdult($userId);
        $items = $this->torrents->paginateFavorites($userId, $perPage, max(0, ($page - 1) * $perPage), $hideAdult);
        $total = $this->torrents->countFavorites($userId, $hideAdult);
        $this->hydrateStats($items);
        $this->markWeeklyFreeleech($items);

        return [
            'items' => $items,
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * Vitrines de l'accueil : les dernières sorties et les exclusivités.
     *
     * Les deux listes sont courtes et menées ensemble jusqu'au tracker, en un
     * seul aller : deux appels séparés doubleraient l'attente pour afficher la
     * même page.
     *
     * @return array{latest: array<int, array<string, mixed>>, exclusives: array<int, array<string, mixed>>}
     */
    public function home(int $userId): array
    {
        $limit = max(1, (int) $this->config->get('site.pagination.home', 12));
        $favoriteIds = $userId > 0 ? $this->favorites->idsForUser($userId) : [];
        $hideAdult = $this->hideAdult($userId);

        // Les torrents sans seedeur sont écartés des vitrines après coup, une
        // fois les compteurs du tracker connus : on en demande davantage pour
        // que les sections restent pleines malgré ceux qu'on laisse de côté.
        $candidats = $limit * self::HOME_OVERFETCH;
        $latest = $this->torrents->latest($candidats, $favoriteIds, $userId, $hideAdult);
        $exclusives = $this->torrents->exclusives($candidats, $favoriteIds, $userId, $hideAdult);

        $ensemble = array_merge($latest, $exclusives);
        $this->hydrateStats($ensemble);
        $this->markWeeklyFreeleech($ensemble);

        // Un même torrent peut figurer dans les deux listes : les compteurs
        // rafraîchis sont redistribués par identifiant, pas par position.
        $parId = [];

        foreach ($ensemble as $item) {
            $parId[(int) $item['id']] = $item;
        }

        $reprendre = static fn (array $items): array => array_map(
            static fn (array $item): array => $parId[(int) $item['id']] ?? $item,
            $items,
        );

        // Un torrent à zéro seedeur n'est pas mis en avant : personne ne peut
        // le télécharger. Il reste au catalogue (recherche, fiche, profil) et
        // revient sur l'accueil dès que quelqu'un le remet en seed.
        return [
            'latest' => SwarmStats::keepSeeded($reprendre($latest), $limit),
            'exclusives' => SwarmStats::keepSeeded($reprendre($exclusives), $limit),
        ];
    }

    /**
     * Le membre masque-t-il le contenu adulte ?
     *
     * Un visiteur non connecté n'a pas de préférence : il voit tout, comme un
     * compte sans masquage. C'est la valeur par défaut du catalogue.
     */
    private function hideAdult(int $userId): bool
    {
        return $userId > 0 && $this->preferences->enabled($userId, 'display.hide_adult');
    }

    /**
     * Pendant un freeleech global, toutes les lignes deviennent freeleech :
     * les vues affichent le badge sans avoir à connaître le mécanisme.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function markWeeklyFreeleech(array &$items): void
    {
        if ($items === [] || !$this->freeleech->isActive()) {
            return;
        }

        foreach ($items as &$item) {
            $item['is_freeleech'] = 1;
            $item['freeleech_active'] = true;
        }

        unset($item);
    }

    /**
     * Remplace les compteurs par ceux du tracker quand ils sont disponibles,
     * sans jamais écraser un torrent avec des zéros si le tracker ne l'a pas
     * encore vu : les valeurs stockées font foi (repli).
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function hydrateStats(array &$items): void
    {
        if ($items === []) {
            return;
        }

        $this->stats()->hydrate($items);

        // Les attributs voyagent avec la carte : sans eux, deux releases du même
        // film seraient indiscernables dans la liste.
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $items);
        $labels = $this->attributes->labelsFor($ids);

        foreach ($items as $index => $item) {
            $items[$index]['attribute_labels'] = $labels[(int) $item['id']] ?? [];
        }
    }

    /**
     * Les jeux de tests construisent ce service par arguments positionnels,
     * sans les collaborateurs arrivés après eux : le repli garde le calcul
     * au même endroit pour tout le monde.
     */
    private function stats(): SwarmStats
    {
        return $this->swarm ?? new SwarmStats($this->tracker);
    }
}
