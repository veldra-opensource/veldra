<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\ForumTopicRepository;
use AtlasTorrent\Repositories\MessageRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Torrent\SwarmStats;

/**
 * Recherche globale : torrents, sujets du forum, membres, conversations.
 *
 * Chaque source est interrogée séparément et bornée : une recherche sert à
 * retrouver quelque chose, pas à tout parcourir. Le détail complet reste
 * accessible dans la recherche propre à chaque module.
 *
 * Les torrents suivent le même moteur que le catalogue (FULLTEXT InnoDB,
 * repli LIKE) et le masquage adulte du demandeur ; les conversations ne
 * remontent que celles du demandeur — la restriction est portée par la
 * requête elle-même, pas par un filtre après coup.
 */
final class SearchService
{
    /** Résultats affichés par section. */
    private const LIMIT = 8;

    /** Longueur minimale, pour ne pas balayer la base sur une lettre. */
    public const MIN_LENGTH = 2;

    public function __construct(
        private readonly ForumTopicRepository $topics,
        private readonly UserRepository $users,
        private readonly MessageRepository $messages,
        private readonly TorrentRepository $torrents,
        private readonly PermissionService $permissions,
        private readonly PreferenceService $preferences,
        private readonly SwarmStats $swarm,
    ) {
    }

    /** Propositions affichées sous la barre de recherche. */
    private const SUGGESTIONS = 6;

    /**
     * Propositions à la frappe : ce que le membre cherche, avant qu'il ait
     * fini de l'écrire.
     *
     * Deux requêtes courtes seulement, et rien d'autre : la liste se
     * redemande à chaque mot tapé, elle n'a pas à fouiller le forum ni les
     * conversations. La recherche complète reste à portée de la touche
     * Entrée.
     *
     * @return list<array{title: string, meta: string, url: string}>
     */
    public function suggest(string $query, int $userId): array
    {
        $query = trim($query);

        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }

        $hideAdult = $this->preferences->enabled($userId, 'display.hide_adult');
        $propositions = [];

        foreach ($this->torrents->suggestTitles($query, self::SUGGESTIONS, $hideAdult) as $torrent) {
            $propositions[] = [
                'title' => (string) $torrent['title'],
                'meta' => (string) $torrent['category_name'],
                'url' => '/torrents/' . (int) $torrent['id'],
            ];
        }

        // Les membres complètent la liste sans la remplacer : on cherche un
        // torrent neuf fois sur dix.
        foreach ($this->users->search($query, 3) as $membre) {
            $propositions[] = [
                'title' => (string) $membre['username'],
                'meta' => 'Membre',
                'url' => '/profil/pseudo/' . rawurlencode((string) $membre['username']),
            ];
        }

        return $propositions;
    }

    /**
     * @return array<string, mixed>
     */
    public function search(string $query, int $userId): array
    {
        $query = trim($query);

        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [
                'query' => $query,
                'tooShort' => true,
                'total' => 0,
                'torrents' => ['items' => [], 'total' => 0],
                'topics' => ['items' => [], 'total' => 0],
                'users' => ['items' => [], 'total' => 0],
                'messages' => ['items' => [], 'total' => 0],
            ];
        }

        // Le forum n'est fouillé que si le demandeur peut le consulter :
        // la recherche ne doit pas devenir un contournement des permissions.
        $canForum = $this->permissions->has($userId, 'forum.view');

        // Le masquage adulte du membre vaut ici comme dans le catalogue :
        // la recherche ne doit pas servir par la bande ce que le site cache.
        $hideAdult = $this->preferences->enabled($userId, 'display.hide_adult');

        // Les compteurs stockés sont en retard entre deux synchronisations :
        // sans ce passage, une release en seed s'affichait à zéro ici alors
        // que sa fiche et le catalogue la donnaient correctement.
        $trouves = $this->torrents->searchGlobal($query, self::LIMIT, $hideAdult);
        $this->swarm->hydrate($trouves);

        $torrents = [
            'items' => $trouves,
            'total' => $this->torrents->countList($query, null, false, false, [], $hideAdult),
        ];

        $topics = $canForum
            ? ['items' => $this->topics->search($query, self::LIMIT, 0), 'total' => $this->topics->countSearch($query)]
            : ['items' => [], 'total' => 0];

        $users = [
            'items' => $this->users->search($query, self::LIMIT),
            'total' => $this->users->countSearch($query),
        ];

        $messages = [
            'items' => $this->messages->search($userId, $query, self::LIMIT),
            'total' => $this->messages->countSearch($userId, $query),
        ];

        return [
            'query' => $query,
            'tooShort' => false,
            'total' => $torrents['total'] + $topics['total'] + $users['total'] + $messages['total'],
            'torrents' => $torrents,
            'topics' => $topics,
            'users' => $users,
            'messages' => $messages,
        ];
    }
}
