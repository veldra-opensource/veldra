<?php

declare(strict_types=1);

/**
 * Fil de discussion : messages, réactions, abonnement, modération et réponse.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $topic
 * @var array{items: array<int, mixed>, my_reactions: array<string, list<string>>, reaction_counts: array<string, array<string, int>>, subscribed: bool, first_unread_id: int|null, can_moderate: bool, page: int, pages: int} $thread
 * @var array<int, array{slug: string, name: string, category: string}> $moveTargets
 * @var AtlasTorrent\Models\User|null $currentUser
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');

$posts = $thread['items'];
$myReactions = $thread['my_reactions'];
$reactionCounts = $thread['reaction_counts'];
$isLocked = (int) $topic['is_locked'] === 1;
$currentUserId = $currentUser?->id;
$canReply = $can('forum.reply');

$reactionDefs = [
    'like' => ['label' => 'J’aime', 'icon' => 'star'],
    'helpful' => ['label' => 'Utile', 'icon' => 'message'],
    'thanks' => ['label' => 'Merci', 'icon' => 'gift'],
];
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/forum">Forum</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <a class="breadcrumb__link" href="/forum/<?= e($topic['forum_slug']) ?>">
        <?= e($topic['forum_name']) ?>
    </a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current"><?= e($topic['title']) ?></span>
</nav>

<header class="page__header page__header--wrap">
    <div>
        <h1 class="page__title">
            <?php if ((int) $topic['is_pinned'] === 1) : ?>
                <span class="topic-row__flag topic-row__flag--pin" title="Sujet épinglé" aria-hidden="true">
                    <?= $view->include('components.icon', ['name' => 'pin']) ?>
                </span>
            <?php endif; ?>
            <?= e($topic['title']) ?>
        </h1>
        <p class="page__subtitle">
            par <a class="member-link" href="/profil/pseudo/<?= e(rawurlencode((string) $topic['author_name'])) ?>"><?= e($topic['author_name']) ?></a> · <?= e(relative_time($topic['created_at'])) ?>
            · <?= e($topic['post_count']) ?> message<?= $topic['post_count'] > 1 ? 's' : '' ?>
            · <?= e(number_format($topic['views'], 0, ',', ' ')) ?> vue<?= $topic['views'] > 1 ? 's' : '' ?>
        </p>
    </div>

    <div class="topic-actions">
        <?php if (($thread['first_unread_id'] ?? null) !== null) : ?>
            <?php // Renvoie là où la lecture s'était arrêtée, plutôt que d'obliger
                  // à retrouver le fil de sa lecture à la main. ?>
            <a class="button button--subtle" href="#post-<?= e($thread['first_unread_id']) ?>">
                Premier message non lu
            </a>
        <?php endif; ?>
        <?php if ($isLocked) : ?>
            <span class="badge badge--danger">Verrouillé</span>
        <?php endif; ?>

        <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/suivre">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button--ghost" type="submit">
                <?= $thread['subscribed'] ? 'Ne plus suivre' : 'Suivre' ?>
            </button>
        </form>

        <?php if ($thread['can_moderate']) : ?>
            <div class="topic-actions__mod" data-moderation>
                <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/epingler">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="button button--ghost button--small" type="submit">
                        <?= (int) $topic['is_pinned'] === 1 ? 'Désépingler' : 'Épingler' ?>
                    </button>
                </form>

                <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/verrouiller">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="button button--ghost button--small" type="submit">
                        <?= $isLocked ? 'Déverrouiller' : 'Verrouiller' ?>
                    </button>
                </form>

                <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/deplacer">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label class="sr-only" for="move-target">Forum de destination</label>
                    <select class="field__input field__input--select" id="move-target" name="forum">
                        <?php foreach ($moveTargets as $target) : ?>
                            <option value="<?= e($target['slug']) ?>" <?= $target['slug'] === $topic['forum_slug'] ? 'selected' : '' ?>>
                                <?= e($target['category']) ?> — <?= e($target['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="button button--ghost button--small" type="submit">Déplacer</button>
                </form>

                <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/supprimer">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="button button--danger button--small" type="submit"
                            data-confirm="Supprimer définitivement ce sujet et tous ses messages ?">
                        Supprimer le sujet
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</header>

<div class="thread">
    <?php foreach ($posts as $index => $post) : ?>
        <?php
        $postId = (int) $post['id'];
        $isOwn = $post['author_id'] === $currentUserId;
        ?>
        <article class="post" id="post-<?= e($postId) ?>">
            <aside class="post__author">
                <?= $view->include('components.avatar', [
                    'username' => (string) $post['author_name'],
                    'path' => $post['author_avatar'] !== null ? (string) $post['author_avatar'] : null,
                    'size' => 'lg',
                ]) ?>

                <p class="post__name"><a class="member-link" href="/profil/pseudo/<?= e(rawurlencode((string) $post['author_name'])) ?>"><?= e($post['author_name']) ?></a></p>

                <?php if ($post['author_role_label'] !== null) : ?>
                    <?= $view->include('components.badge', [
                        'label' => (string) $post['author_role_label'],
                        'color' => $post['author_role_color'] !== null ? (string) $post['author_role_color'] : null,
                    ]) ?>
                <?php endif; ?>

                <p class="post__meta">
                    Niveau <?= e($post['author_level']) ?> · <?= e((string) $post['author_reputation']) ?> points de réputation
                </p>
            </aside>

            <div class="post__content">
                <header class="post__head">
                    <span class="post__date">
                        <?= e(relative_time($post['created_at'])) ?>
                        <?php if ((int) $post['is_first'] === 1) : ?><span class="post__first">· premier message</span><?php endif; ?>
                    </span>

                    <?php $estSolution = ($topic['solution_post_id'] ?? null) !== null
                        && (int) $topic['solution_post_id'] === $postId; ?>

                    <?php if ($estSolution) : ?>
                        <p class="post__solution">
                            <?= $view->include('components.icon', ['name' => 'check', 'class' => 'post__solution-icon']) ?>
                            Meilleure réponse
                        </p>
                    <?php endif; ?>

                    <div class="post__tools">
                        <?php // L'auteur du sujet désigne ce qui l'a débloqué ;
                              // le message d'ouverture est la question, pas la réponse. ?>
                        <?php if ((int) $post['is_first'] !== 1
                            && ((int) $topic['author_id'] === ($currentUser?->id ?? 0) || $thread['can_moderate'])) : ?>
                            <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/messages/<?= e($postId) ?>/solution">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="post__tool<?= $estSolution ? ' post__tool--active' : '' ?>" type="submit">
                                    <?= $estSolution ? 'Retirer la solution' : 'Marquer comme solution' ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        <?php if ((int) $post['author_id'] !== ($currentUser?->id ?? 0)) : ?>
                            <?php // On ne signale pas ses propres écrits. ?>
                            <a class="post__tool"
                               href="/signaler?type=forum_post&amp;id=<?= e($postId) ?>">Signaler</a>
                        <?php endif; ?>
                        <?php if ($canReply) : ?>
                            <button
                                type="button"
                                class="post__tool"
                                data-quote
                                data-quote-source="<?= e($post['content']) ?>"
                            >Citer</button>
                        <?php endif; ?>

                        <?php if ($post['can_edit']) : ?>
                            <a class="post__tool" href="/forum/sujets/<?= e($topic['id']) ?>/messages/<?= e($postId) ?>/modifier">Modifier</a>
                        <?php endif; ?>

                        <?php if ($post['can_delete']) : ?>
                            <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/messages/<?= e($postId) ?>/supprimer"
                                  data-confirm="Supprimer ce message ?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="post__tool post__tool--danger" type="submit">Supprimer</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </header>

                <div class="post__body markdown"><?= $post['content_rendered'] ?></div>

                <footer class="post__foot">
                    <?php if ((int) $post['is_edited'] === 1) : ?>
                        <p class="post__edited">
                            Modifié
                            <?php if ($post['edited_at'] !== null) : ?>le <?= e(relative_time($post['edited_at'])) ?><?php endif; ?>
                            <?php if ($post['edited_by_name'] !== null) : ?>par <?= e($post['edited_by_name']) ?><?php endif; ?>
                        </p>
                    <?php endif; ?>

                    <div class="post__reactions">
                        <?php if (!$isOwn) : ?>
                            <?php foreach ($reactionDefs as $reaction => $def) : ?>
                                <?php
                                $isMine = in_array($reaction, $myReactions[(string) $postId] ?? [], true);
                                $reactionCount = $reactionCounts[(string) $postId][$reaction] ?? 0;
                                ?>
                                <form
                                    class="reaction-form"
                                    method="post"
                                    action="/forum/sujets/<?= e($topic['id']) ?>/reaction"
                                    data-reaction-form
                                >
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="post_id" value="<?= e($postId) ?>">
                                    <input type="hidden" name="reaction" value="<?= e($reaction) ?>">
                                    <button
                                        class="reaction <?= $isMine ? 'reaction--active' : '' ?>"
                                        type="submit"
                                        data-reaction
                                        aria-pressed="<?= $isMine ? 'true' : 'false' ?>"
                                    >
                                        <?= $view->include('components.icon', ['name' => $def['icon'], 'class' => 'reaction__icon']) ?>
                                        <?= e($def['label']) ?>
                                        <span class="reaction__count" data-reaction-count><?= e($reactionCount) ?></span>
                                    </button>
                                </form>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <span class="post__own-note"><?= e($post['like_count']) ?> réaction<?= $post['like_count'] > 1 ? 's' : '' ?></span>
                        <?php endif; ?>
                    </div>
                </footer>
            </div>
        </article>
    <?php endforeach; ?>
</div>

<?= $view->include('components.pagination', [
    'url' => '/forum/sujets/' . $topic['id'],
    'page' => $thread['page'],
    'pages' => $thread['pages'],
]) ?>

<?php if ($canReply && !$isLocked) : ?>
    <section class="reply">
        <h2 class="reply__title">Votre réponse</h2>

        <form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/repondre" data-reply-form>
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <?= $view->include('components.editor', [
                'name' => 'content',
                'label' => 'Votre réponse',
                'hint' => 'Markdown accepté : **gras**, *italique*, ~~barré~~, `code`, liens, @mention, images et vidéos.',
                'required' => true,
                'draftKey' => 'forum-reply-' . $topic['id'],
            ]) ?>

            <div class="form-actions">
                <button class="button button--primary" type="submit">Répondre</button>
            </div>
        </form>
    </section>
<?php elseif ($isLocked) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'lock',
        'title' => 'Sujet verrouillé',
        'text' => 'La discussion est close, les nouvelles réponses sont désactivées.',
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
