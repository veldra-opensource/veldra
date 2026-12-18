<?php

declare(strict_types=1);

/**
 * Liste publique des actualités (annonces officielles).
 *
 * L'accueil ne montre plus les annonces : il renvoie ici, où chaque post
 * apparaît en extrait et s'ouvre sur sa propre page. Les annonces masquées
 * ne sont jamais listées.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $items
 * @var int $page
 * @var int $pages
 * @var int $total
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Actualités</h1>
        <p class="page__subtitle">Les annonces officielles du site, de la plus récente à la plus ancienne.</p>
    </div>
</header>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'megaphone',
        'title' => 'Aucune actualité',
        'text' => 'Les annonces officielles apparaîtront ici.',
    ]) ?>
<?php else : ?>
    <div class="announcements">
        <?php foreach ($items as $announcement) : ?>
            <article class="card announcement">
                <header class="announcement__head">
                    <h2 class="announcement__title">
                        <a class="announcement__link" href="/annonces/<?= e($announcement['id']) ?>">
                            <?= e($announcement['title']) ?>
                        </a>
                    </h2>
                    <p class="announcement__meta">
                        par <?= member_link((string) $announcement['author_name']) ?>
                        · <?= e(relative_time((string) $announcement['created_at'])) ?>
                    </p>
                </header>

                <div class="markdown announcement__excerpt"><?= $announcement['content_rendered'] ?></div>

                <a class="announcement__more" href="/annonces/<?= e($announcement['id']) ?>">
                    Lire la suite
                    <span class="showcase__link-arrow" aria-hidden="true">→</span>
                </a>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/annonces',
        'page' => $page,
        'pages' => $pages,
        'query' => [],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
