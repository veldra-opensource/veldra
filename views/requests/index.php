<?php

declare(strict_types=1);

/**
 * Demandes de contenu : liste des titres réclamés par la communauté.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{items: array<int, array<string, mixed>>, page: int, pages: int, total: int} $pagination
 * @var int $currentUserId
 * @var bool $isStaff
 */

$view->extend('layouts.app');
$view->start('content');

$items = $pagination['items'];
?>
<header class="page__header page__header--wrap">
    <div>
        <h1 class="page__title">Demandes de contenu</h1>
        <p class="page__subtitle">
            <?= e($pagination['total']) ?> demande<?= $pagination['total'] > 1 ? 's' : '' ?>
            — réclamez un titre absent du catalogue.
        </p>
    </div>

    <a class="button button--primary" href="/demandes/creer">
        <?= $view->include('components.icon', ['name' => 'sparkle', 'class' => 'button__icon']) ?>
        Nouvelle demande
    </a>
</header>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'search',
        'title' => 'Aucune demande',
        'text' => 'Soyez le premier à réclamer un contenu.',
    ]) ?>
<?php else : ?>
    <div class="request-list">
        <?php foreach ($items as $item) : ?>
            <?php $filled = $item['status'] === 'filled'; ?>
            <article class="card request<?= $filled ? ' request--filled' : '' ?>">
                <a class="request__thumb" href="/demandes/<?= e($item['id']) ?>" tabindex="-1" aria-hidden="true">
                    <?php if (($item['sheet']['poster'] ?? null) !== null) : ?>
                        <img src="<?= e($item['sheet']['poster']) ?>" alt="" loading="lazy">
                    <?php else : ?>
                        <?= $view->include('components.icon', ['name' => 'image', 'class' => 'request__empty']) ?>
                    <?php endif; ?>
                </a>

                <div class="request__main">
                    <h2 class="request__title">
                        <a href="/demandes/<?= e($item['id']) ?>"><?= e($item['title']) ?></a>
                        <?php if ($item['year'] !== null) : ?>
                            <span class="request__year">(<?= e((string) $item['year']) ?>)</span>
                        <?php endif; ?>
                    </h2>

                    <p class="request__tags">
                        <span class="badge <?= $filled ? 'badge--success' : 'badge--warning' ?>"><?= $filled ? 'Remplie' : 'Ouverte' ?></span>
                        <?php if ($item['category_name'] !== null) : ?>
                            <span class="badge badge--info"><?= e($item['category_name']) ?></span>
                        <?php endif; ?>
                        <?php if ($item['resolution'] !== null) : ?>
                            <span class="badge badge--accent"><?= e($item['resolution']) ?></span>
                        <?php endif; ?>
                        <?php if ((int) $item['vote_count'] > 0) : ?>
                            <span class="badge badge--neutral"><?= e((string) (int) $item['vote_count']) ?> « moi aussi »</span>
                        <?php endif; ?>
                        <?php if ((int) $item['bounty'] > 0) : ?>
                            <span class="badge badge--success"><?= e(number_format((int) $item['bounty'], 0, ',', ' ')) ?> pts</span>
                        <?php endif; ?>
                    </p>

                    <p class="request__meta">
                        <?= $view->include('requests.partials.author', ['item' => $item, 'currentUserId' => $currentUserId, 'isStaff' => $isStaff]) ?>
                        · <?= e(relative_time($item['created_at'])) ?>
                    </p>

                    <?php if ($filled && $item['torrent_id'] !== null) : ?>
                        <p class="request__filled">
                            Remplie par
                            <a href="/torrents/<?= e($item['torrent_id']) ?>"><?= e($item['torrent_title']) ?></a>
                        </p>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/demandes',
        'page' => $pagination['page'],
        'pages' => $pagination['pages'],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
