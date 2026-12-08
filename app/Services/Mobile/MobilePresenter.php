<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Mobile;

/**
 * Mise en forme JSON des données du site pour l'application mobile.
 *
 * Liste blanche explicite : seuls les champs utiles à l'application sortent,
 * jamais une ligne de base telle quelle (une colonne ajoutée plus tard ne doit
 * pas fuiter par accident). Le HTML transmis (`*_html`) est celui que le site
 * affiche déjà, produit et assaini par ses moteurs de rendu.
 */
final class MobilePresenter
{
    /**
     * @param array<string, mixed> $t
     * @return array<string, mixed>
     */
    public function torrent(array $t): array
    {
        $retired = ($t['uploader_retired_at'] ?? null) !== null || !(bool) ($t['show_uploader'] ?? true);

        return [
            'id' => (int) $t['id'],
            'title' => (string) $t['title'],
            'category' => $t['category_name'] ?? null,
            'category_slug' => $t['category_slug'] ?? null,
            'size_bytes' => (int) ($t['size_bytes'] ?? 0),
            'file_count' => (int) ($t['file_count'] ?? 0),
            'seeders' => (int) ($t['seeders'] ?? 0),
            'leechers' => (int) ($t['leechers'] ?? 0),
            'completed' => (int) ($t['times_completed'] ?? 0),
            // Freeleech propre au torrent. Pendant un freeleech global, le site
            // marque toutes les lignes (`freeleech_active`) et l'annonce par
            // un bandeau : l'application fait de même (`freeleech_event`)
            // plutôt que d'afficher le badge sur chaque torrent.
            'freeleech' => (bool) ($t['is_freeleech'] ?? false) && !isset($t['freeleech_active']),
            'exclusive' => (bool) ($t['is_exclusive'] ?? false),
            'favorite' => (bool) ($t['is_favorite'] ?? false),
            'uploader' => $retired ? null : ($t['uploader_name'] ?? null),
            'team' => $t['team_name'] ?? null,
            'labels' => array_values(array_map('strval', (array) ($t['attribute_labels'] ?? []))),
            'comment_count' => (int) ($t['comment_count'] ?? 0),
            'preview' => $t['preview_filename'] ?? null,
            'created_at' => (string) ($t['created_at'] ?? ''),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function torrents(array $items): array
    {
        return array_map($this->torrent(...), array_values($items));
    }

    /**
     * @param array<string, mixed> $detail Résultat de TorrentBrowser::show().
     * @return array<string, mixed>
     */
    public function torrentDetail(array $detail): array
    {
        $t = $detail['torrent'];

        return $this->torrent($t) + [
            'description_html' => (string) ($t['description_rendered'] ?? ''),
            'tmdb_id' => $t['tmdb_id'] ?? null,
            // `movie` ou `tv` : sans quoi l'application ne peut pas construire
            // l'adresse de la fiche TMDB.
            'tmdb_type' => $t['tmdb_type'] ?? null,
            'imdb_id' => $t['imdb_id'] ?? null,
            'attributes' => array_map(static fn (array $a): array => [
                'group' => (string) $a['group'],
                'values' => array_map(static fn (array $v): string => (string) $v['name'], $a['values'] ?? []),
            ], array_values($detail['attributes'] ?? [])),
            'tags' => array_map(static fn (array $tag): string => (string) $tag['name'], array_values($detail['tags'] ?? [])),
            'screenshots' => array_map(static fn (array $s): string => (string) $s['filename'], array_values($detail['screenshots'] ?? [])),
            'files' => array_values(array_map(static fn (array $f): array => [
                'path' => (string) $f['path'],
                'size_bytes' => (int) $f['size_bytes'],
            ], array_filter($detail['files'] ?? [], static fn (array $f): bool => !(bool) ($f['is_padding'] ?? false)))),
            'comments' => $this->page($detail['comments'] ?? [], static fn (array $c): array => [
                'id' => (int) $c['id'],
                'author' => (string) ($c['username'] ?? ''),
                'content_html' => (string) ($c['content_rendered'] ?? ''),
                'votes' => (int) ($c['vote_count'] ?? 0),
                'voted' => isset($detail['commentVotes'][(string) $c['id']]),
                'parent_id' => isset($c['parent_id']) ? (int) $c['parent_id'] : null,
                'reply' => ($c['parent_id'] ?? null) !== null,
                'created_at' => (string) ($c['created_at'] ?? ''),
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    public function conversation(array $c): array
    {
        return [
            'id' => (int) $c['conversation_id'],
            'subject' => (string) ($c['subject'] ?? ''),
            'group' => ($c['type'] ?? 'direct') === 'group',
            'partners' => (string) ($c['partner_names'] ?? ''),
            'preview' => (string) ($c['preview'] ?? ''),
            'unread' => (int) ($c['unread_count'] ?? 0),
            'pinned' => ($c['pinned_at'] ?? null) !== null,
            'last_message_at' => (string) ($c['last_message_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $thread Résultat de MessageInboxService::thread().
     * @return array<string, mixed>
     */
    public function thread(array $thread, string $title): array
    {
        return [
            'id' => (int) $thread['conversation']['id'],
            'title' => $title,
            'group' => (bool) $thread['is_group'],
            'members' => array_map(static fn (array $m): string => (string) $m['username'], $thread['members'] ?? []),
            'participants' => array_map(static fn (array $m): array => [
                'id' => (int) $m['user_id'],
                'username' => (string) $m['username'],
                'owner' => ($m['role'] ?? '') === 'owner',
            ], $thread['members'] ?? []),
            'owner' => (bool) ($thread['is_owner'] ?? false),
            'archived' => (bool) ($thread['is_archived'] ?? false),
        ] + $this->page($thread, static fn (array $m): array => [
            'id' => (int) $m['id'],
            'author' => (string) ($m['sender_name'] ?? ''),
            'mine' => (bool) ($m['is_own'] ?? false),
            'system' => (bool) ($m['is_system'] ?? false),
            'content' => (string) ($m['content'] ?? ''),
            'content_html' => (string) ($m['content_rendered'] ?? ''),
            'edited' => (bool) ($m['is_edited'] ?? false),
            'can_edit' => (bool) ($m['can_edit'] ?? false),
            'read' => (bool) ($m['is_read'] ?? false),
            'created_at' => (string) ($m['created_at'] ?? ''),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $categories Résultat de ForumBrowser::index().
     * @return array<int, array<string, mixed>>
     */
    public function forumIndex(array $categories): array
    {
        return array_map(fn (array $cat): array => [
            'name' => (string) $cat['name'],
            'forums' => array_map(fn (array $f): array => $this->forum($f) + [
                'last_topic_id' => isset($f['last_topic_id']) ? (int) $f['last_topic_id'] : null,
                'last_topic_title' => $f['last_topic_title'] ?? null,
                'last_poster' => $f['last_poster_name'] ?? null,
                'last_post_at' => $f['last_post_at'] ?? null,
                'unread' => (int) ($f['unread_count'] ?? 0),
            ], $cat['forums'] ?? []),
        ], array_values($categories));
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    public function forum(array $f): array
    {
        return [
            'id' => (int) $f['id'],
            'slug' => (string) $f['slug'],
            'name' => (string) $f['name'],
            'description' => (string) ($f['description'] ?? ''),
            'topic_count' => (int) ($f['topic_count'] ?? 0),
            'post_count' => (int) ($f['post_count'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $listing
     * @return array<string, mixed>
     */
    public function topics(array $listing): array
    {
        return $this->page($listing, static fn (array $t): array => [
            'id' => (int) $t['id'],
            'forum' => isset($t['forum_name']) ? (string) $t['forum_name'] : null,
            'title' => (string) $t['title'],
            'pinned' => (bool) ($t['is_pinned'] ?? false),
            'locked' => (bool) ($t['is_locked'] ?? false),
            'post_count' => (int) ($t['post_count'] ?? 0),
            'author' => (string) ($t['author_name'] ?? ''),
            'last_poster' => (string) ($t['last_poster_name'] ?? ''),
            'last_post_at' => (string) ($t['last_post_at'] ?? ''),
            'unread' => (bool) ($t['has_unread'] ?? false),
        ]);
    }

    /**
     * @param array<string, mixed> $topic
     * @param array<string, mixed> $thread Résultat de ForumBrowser::topic().
     * @return array<string, mixed>
     */
    /** Réactions du forum, dans l'ordre et avec les libellés du site. */
    public const FORUM_REACTIONS = ['like' => 'J’aime', 'helpful' => 'Utile', 'thanks' => 'Merci'];

    public function topic(array $topic, array $thread, int $userId = 0): array
    {
        $mine = (array) ($thread['my_reactions'] ?? []);
        $counts = (array) ($thread['reaction_counts'] ?? []);

        $solution = isset($topic['solution_post_id']) ? (int) $topic['solution_post_id'] : null;

        return [
            'id' => (int) $topic['id'],
            'title' => (string) $topic['title'],
            'locked' => (bool) ($topic['is_locked'] ?? false),
            'pinned' => (bool) ($topic['is_pinned'] ?? false),
            'subscribed' => (bool) ($thread['subscribed'] ?? false),
            // Comme sur le site : l'auteur du sujet ou un modérateur désigne
            // la meilleure réponse.
            'can_mark_solution' => (int) ($topic['author_id'] ?? 0) === $userId || (bool) ($thread['can_moderate'] ?? false),
            'can_moderate' => (bool) ($thread['can_moderate'] ?? false),
            'solution_post_id' => $solution,
        ] + $this->page($thread, static fn (array $p): array => [
            'id' => (int) $p['id'],
            'author' => (string) ($p['author_name'] ?? ''),
            'author_role' => (string) ($p['author_role_label'] ?? ''),
            'author_role_color' => (string) ($p['author_role_color'] ?? ''),
            'author_level' => (int) ($p['author_level'] ?? 0),
            'content_html' => (string) ($p['content_rendered'] ?? ''),
            'content' => ($p['can_edit'] ?? false) ? (string) ($p['content'] ?? '') : null,
            // L'application ne propose que « J'aime » : les autres réactions
            // ne doivent ni gonfler ce compteur ni l'allumer.
            'likes' => (int) ($counts[(string) $p['id']]['like'] ?? 0),
            'liked' => in_array('like', (array) ($mine[(string) $p['id']] ?? []), true),
            'reactions' => array_map(
                static fn (string $type): array => [
                    'count' => (int) ($counts[(string) $p['id']][$type] ?? 0),
                    'mine' => in_array($type, (array) ($mine[(string) $p['id']] ?? []), true),
                ],
                array_combine(array_keys(self::FORUM_REACTIONS), array_keys(self::FORUM_REACTIONS)),
            ),
            'own' => (int) ($p['author_id'] ?? 0) === $userId,
            'first' => (bool) ($p['is_first'] ?? false),
            'solution' => (int) $p['id'] === $solution,
            'can_edit' => (bool) ($p['can_edit'] ?? false),
            'can_delete' => (bool) ($p['can_delete'] ?? false),
            'edited' => (bool) ($p['is_edited'] ?? false),
            'created_at' => (string) ($p['created_at'] ?? ''),
        ]);
    }

    /**
     * Liste paginée : éléments mis en forme, plus les repères de pagination.
     *
     * @param array<string, mixed> $listing
     * @param callable(array<string, mixed>): array<string, mixed> $map
     * @return array{items: array<int, array<string, mixed>>, page: int, pages: int, total: int}
     */
    private function page(array $listing, callable $map): array
    {
        return [
            'items' => array_map($map, array_values((array) ($listing['items'] ?? []))),
            'page' => (int) ($listing['page'] ?? 1),
            'pages' => (int) ($listing['pages'] ?? 1),
            'total' => (int) ($listing['total'] ?? 0),
        ];
    }
}
