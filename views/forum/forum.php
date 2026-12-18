<?php

declare(strict_types=1);

/**
 * Liste des sujets d'un forum.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $forum
 * @var array{item: array<int, mixed>, page: int, pages: int, total: int, perPage: int} $topics
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');

$items = $topics['items'];
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/forum">Forum</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <a class="breadcrumb__link" href="/forum#forum-category-<?= e($forum['category_slug']) ?>"><?= e($forum['category_name']) ?></a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current"><?= e($forum['name']) ?></span>
</nav>

<header class="page__header">
    <div>
        <h1 class="page__title"><?= e($forum['name']) ?></h1>
        <?php if ($forum['description'] !== null) : ?>
            <p class="page__subtitle"><?= e($forum['description']) ?></p>
        <?php endif; ?>
    </div>

    <?php if ($can('forum.create_topic')) : ?>
        <a class="button button--primary" href="/forum/<?= e($forum['slug']) ?>/nouveau">Nouveau sujet</a>
    <?php endif; ?>
</header>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'message',
        'title' => 'Aucun sujet',
        'text' => $can('forum.create_topic')
            ? 'Soyez le premier à lancer une discussion dans ce forum.'
            : 'Aucune discussion n’a encore été ouverte ici.',
    ]) ?>
<?php else : ?>
    <div class="topic-list" role="list">
        <?php foreach ($items as $topic) : ?>
            <article class="topic-row<?= (int) ($topic['has_unread'] ?? 0) === 1 ? ' topic-row--unread' : '' ?>" role="listitem">
                <div class="topic-row__main">
                    <div class="topic-row__flags" aria-hidden="true">
                        <?php if ((int) $topic['is_pinned'] === 1) : ?>
                            <span class="topic-row__flag topic-row__flag--pin" title="Sujet épinglé">
                                <?= $view->include('components.icon', ['name' => 'pin']) ?>
                            </span>
                        <?php endif; ?>
                        <?php if ((int) $topic['is_locked'] === 1) : ?>
                            <span class="topic-row__flag topic-row__flag--lock" title="Sujet verrouillé">
                                <?= $view->include('components.icon', ['name' => 'lock']) ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <?php if ((int) ($topic['has_unread'] ?? 0) === 1) : ?>
                        <span class="topic-row__new" title="Nouveaux messages">Nouveau</span>
                    <?php endif; ?>

                    <a class="topic-row__title" href="/forum/sujets/<?= e($topic['id']) ?>">
                        <?= e($topic['title']) ?>
                    </a>

                    <p class="topic-row__meta">
                        par <?= member_link((string) $topic['author_name']) ?> · <?= e(relative_time($topic['created_at'])) ?>
                    </p>
                </div>

                <div class="topic-row__counts">
                    <span>
                        <strong><?= e($topic['post_count']) ?></strong> message<?= $topic['post_count'] > 1 ? 's' : '' ?>
                    </span>
                    <span>
                        <strong><?= e(number_format($topic['views'], 0, ',', ' ')) ?></strong> vue<?= $topic['views'] > 1 ? 's' : '' ?>
                    </span>
                </div>

                <div class="topic-row__last">
                    <span class="topic-row__last-author">
                        <?= $topic['last_poster_name'] !== null ? member_link((string) $topic['last_poster_name']) : '—' ?>
                    </span>
                    <span class="topic-row__last-date">
                        <?= $topic['last_post_at'] !== null ? e(relative_time($topic['last_post_at'])) : '' ?>
                    </span>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/forum/' . $forum['slug'],
        'page' => $topics['page'],
        'pages' => $topics['pages'],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
