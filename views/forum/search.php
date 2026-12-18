<?php

declare(strict_types=1);

/**
 * Résultats de recherche dans le forum.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{query: string, items: array<int, mixed>, page: int, pages: int, total: int} $results
 */

$view->extend('layouts.app');
$view->start('content');

$query = $results['query'];
$items = $results['items'];
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/forum">Forum</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current">Recherche</span>
</nav>

<header class="page__header">
    <div>
        <h1 class="page__title">Recherche dans le forum</h1>
        <p class="page__subtitle">Titre de sujet et contenu des messages.</p>
    </div>

    <form class="forum-search" method="get" action="/forum/recherche" role="search">
        <label class="sr-only" for="forum-q">Rechercher un sujet</label>
        <input class="field__input forum-search__input" type="search" id="forum-q" name="q" value="<?= e($query) ?>" placeholder="Rechercher un sujet…">
        <button class="button button--primary" type="submit">Rechercher</button>
    </form>
</header>

<?php if ($query === '') : ?>
    <?= $view->include('components.empty', [
        'icon' => 'search',
        'title' => 'Saisissez une recherche',
        'text' => 'Un mot clé, un pseudo ou un extrait de message suffit.',
    ]) ?>
<?php elseif ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'search',
        'title' => 'Aucun résultat',
        'text' => 'Aucun sujet ne correspond à « ' . $query . ' ». Essayez des mots plus courts.',
    ]) ?>
<?php else : ?>
    <p class="results-count">
        <?= e($results['total']) ?> résultat<?= $results['total'] > 1 ? 's' : '' ?>
        pour « <?= e($query) ?> ».
    </p>

    <div class="topic-list" role="list">
        <?php foreach ($items as $topic) : ?>
            <article class="topic-row topic-row--search" role="listitem">
                <div class="topic-row__main">
                    <a class="topic-row__title" href="/forum/sujets/<?= e($topic['id']) ?>">
                        <?= e($topic['title']) ?>
                    </a>

                    <p class="topic-row__meta">
                        dans <?= e($topic['forum_name']) ?>
                        · par <?= member_link((string) $topic['author_name']) ?>
                        · <?= e(relative_time($topic['created_at'])) ?>
                    </p>
                </div>

                <div class="topic-row__counts">
                    <span>
                        <strong><?= e($topic['post_count']) ?></strong> message<?= $topic['post_count'] > 1 ? 's' : '' ?>
                    </span>
                </div>

                <div class="topic-row__last">
                    <span class="topic-row__last-date">
                        <?= $topic['last_post_at'] !== null ? e(relative_time($topic['last_post_at'])) : '' ?>
                    </span>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/forum/recherche',
        'page' => $results['page'],
        'pages' => $results['pages'],
        'query' => ['q' => $query],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
