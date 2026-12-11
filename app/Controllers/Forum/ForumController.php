<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Forum;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Forum\ForumBrowser;
use AtlasTorrent\Services\Forum\ForumEngagementService;
use AtlasTorrent\Services\Forum\ForumPostService;

/**
 * Forum : accueil, forums, sujets, messages.
 *
 * La lecture passe par ForumBrowser, l'écriture par ForumPostService et les
 * réactions par ForumEngagementService ; ce contrôleur valide l'entrée,
 * choisit la réponse et ne contient aucune règle métier.
 */
final class ForumController extends Controller
{
    /** Aperçus Markdown par minute et par membre : large, mais pas sans fin. */
    private const PREVIEWS_PER_MINUTE = 240;

    public const RULES_TITLE = 'required|string|min:5|max:120';
    public const RULES_CONTENT = 'required|string|min:2|max:20000';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly ForumBrowser $forum,
        private readonly ForumPostService $posts,
        private readonly ForumEngagementService $engagement,
        private readonly \AtlasTorrent\Core\Security\RateLimiter $limiter,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        return $this->render('forum.index', [
            'title' => 'Forum',
            'active' => 'forum',
            'categories' => $this->forum->index((int) $this->auth->id()),
        ]);
    }

    public function show(Request $request): Response
    {
        $forum = $this->forum->forumBySlug((string) $request->route('slug'));

        return $this->render('forum.forum', [
            'title' => (string) $forum['name'],
            'active' => 'forum',
            'forum' => $forum,
            'topics' => $this->forum->forumTopics($forum, $this->page($request), (int) $this->auth->id()),
        ]);
    }

    public function showTopic(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));
        $thread = $this->forum->topic($topic, $this->page($request), (int) $this->auth->id());

        return $this->render('forum.topic', [
            'title' => (string) $topic['title'],
            'active' => 'forum',
            'topic' => $topic,
            'thread' => $thread,
            'moveTargets' => $thread['can_moderate'] ? $this->forum->forumOptions() : [],
        ]);
    }

    public function create(Request $request): Response
    {
        $forum = $this->forum->forumBySlug((string) $request->route('slug'));

        return $this->render('forum.create', [
            'title' => 'Nouveau sujet',
            'active' => 'forum',
            'forum' => $forum,
        ]);
    }

    public function store(Request $request): Response
    {
        $forum = $this->forum->forumBySlug((string) $request->route('slug'));
        $data = $this->validate($request, [
            'title' => self::RULES_TITLE,
            'content' => self::RULES_CONTENT,
        ]);

        $topicId = $this->posts->createTopic(
            (int) $this->auth->id(),
            (int) $forum['id'],
            (string) $data['title'],
            (string) $data['content'],
        );

        $this->flash('success', 'Sujet publié.');

        return $this->redirect('/forum/sujets/' . $topicId);
    }

    /**
     * Réponse : le formulaire poste sur l'URL du sujet, ce qui fait que la
     * redirection après erreur de validation retombe naturellement sur le fil.
     */
    public function reply(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));
        $user = $this->auth->user() ?? throw new ForbiddenException();

        $data = $this->validate($request, ['content' => self::RULES_CONTENT]);

        $postId = $this->posts->reply($user->id, $user->username, $topic, (string) $data['content']);

        $this->flash('success', 'Réponse publiée.');

        return $this->redirect('/forum/sujets/' . (int) $topic['id'] . '#post-' . $postId);
    }

    public function edit(Request $request): Response
    {
        [$topic, $post] = $this->postWithTopic((int) $request->route('id'), (int) $request->route('postId'));
        $this->assertCanEdit($post);

        return $this->render('forum.edit', [
            'title' => 'Modifier le message',
            'active' => 'forum',
            'topic' => $topic,
            'post' => $post,
        ]);
    }

    public function update(Request $request): Response
    {
        [$topic, $post] = $this->postWithTopic((int) $request->route('id'), (int) $request->route('postId'));
        $this->assertCanEdit($post);

        $data = $this->validate($request, ['content' => self::RULES_CONTENT]);

        $this->posts->editPost($post, (string) $data['content'], (int) $this->auth->id());

        $this->flash('success', 'Message modifié.');

        return $this->redirect('/forum/sujets/' . (int) $topic['id'] . '#post-' . (int) $post['id']);
    }

    public function destroy(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));
        $post = $this->forumPost((int) $request->route('postId'), (int) $topic['id']);

        $this->posts->deletePost($topic, $post, (int) $this->auth->id());

        $this->flash('success', 'Message supprimé.');

        return $this->redirect('/forum/sujets/' . (int) $topic['id']);
    }

    public function react(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));
        $post = $this->forumPost($request->integer('post_id', 0) ?? 0, (int) $topic['id']);

        $active = $this->engagement->toggleReaction(
            (int) $this->auth->id(),
            $post,
            $request->string('reaction', 'like'),
        );

        // Avec JavaScript, la bascule se fait sans recharger la page ; sans
        // JavaScript, le formulaire renvoie normalement vers le fil.
        if ($request->expectsJson()) {
            return $this->json([
                'active' => $active,
                'counts' => $this->forum->postReactionCounts((int) $post['id']),
            ]);
        }

        return $this->back($request, '/forum/sujets/' . (int) $topic['id']);
    }

    /**
     * Désigne la meilleure réponse d'un sujet.
     */
    public function solution(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));
        $post = $this->forum->postById((int) $request->route('postId'));

        if ($post === null) {
            throw new NotFoundException();
        }

        $active = $this->engagement->toggleSolution((int) $this->auth->id(), $topic, $post);

        $this->flash('success', $active ? 'Meilleure réponse désignée.' : 'Meilleure réponse retirée.');

        return $this->back($request, '/forum/sujets/' . (int) $topic['id']);
    }

    public function subscribe(Request $request): Response
    {
        $topic = $this->forum->topicById((int) $request->route('id'));

        $subscribed = $this->engagement->toggleSubscription((int) $this->auth->id(), (int) $topic['id']);

        $this->flash(
            'success',
            $subscribed ? 'Vous suivez ce sujet.' : 'Vous ne suivez plus ce sujet.',
        );

        return $this->back($request, '/forum/sujets/' . (int) $topic['id']);
    }

    public function search(Request $request): Response
    {
        $query = $request->string('q');

        return $this->render('forum.search', [
            'title' => 'Recherche dans le forum',
            'active' => 'forum',
            'results' => $this->forum->search($query, $this->page($request)),
        ]);
    }

    /**
     * Aperçu Markdown côté serveur : la vue n'exécute jamais de rendu dans le
     * navigateur, la source de vérité du rendu reste ici (SECURITY.md).
     */
    public function preview(Request $request): Response
    {
        $data = $this->validate($request, ['content' => self::RULES_CONTENT]);

        // L'aperçu rend du Markdown à chaque frappe, et sert désormais aussi
        // la description d'une fiche : large de quoi ne jamais gêner personne
        // qui écrit, mais plafonné, car c'est le seul point du site où un
        // membre fait travailler le rendu autant qu'il le veut.
        $cle = 'markdown:preview:' . $this->auth->id();

        if ($this->limiter->tooManyAttempts($cle, self::PREVIEWS_PER_MINUTE)) {
            return $this->json(['html' => '<p class="markdown__p">Aperçu momentanément indisponible : laissez passer une minute.</p>']);
        }

        $this->limiter->hit($cle, 60);

        return $this->json(['html' => $this->forum->preview((string) $data['content'])]);
    }

    private function assertCanEdit(array $post): void
    {
        if (!$this->forum->canEditPost($post, (int) $this->auth->id())) {
            throw new ForbiddenException();
        }
    }

    /**
     * Message appartenant bien au sujet donné.
     *
     * @return array<string, mixed>
     */
    private function forumPost(int $postId, int $topicId): array
    {
        $post = $this->forum->postById($postId);

        if ($post === null || (int) $post['topic_id'] !== $topicId) {
            throw new NotFoundException();
        }

        return $post;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function postWithTopic(int $topicId, int $postId): array
    {
        $topic = $this->forum->topicById($topicId);

        return [$topic, $this->forumPost($postId, $topicId)];
    }

    private function page(Request $request): int
    {
        return max(1, $request->integer('page', 1) ?? 1);
    }
}
