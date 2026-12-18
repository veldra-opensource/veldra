<?php

declare(strict_types=1);

/**
 * Mes envois : tous les torrents uploadés par le membre connecté.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $uploads
 * @var int $total
 * @var int $page
 * @var int $pages
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Mes envois</h1>
        <p class="page__subtitle">
            <?= e($total) ?> torrent<?= $total > 1 ? 's' : '' ?> uploadé<?= $total > 1 ? 's' : '' ?> · visible par vous seul.
        </p>
    </div>
    <a class="button button--ghost button--small" href="/upload">Publier un torrent</a>
</header>

<?php if ($uploads === []) : ?>
    <p class="empty__text">Vous n'avez encore rien uploadé.</p>
<?php else : ?>
    <section class="card">
        <ul class="upload__queue">
            <?php foreach ($uploads as $envoi) : ?>
                <?php
                [$label, $tone] = match ((string) $envoi['status']) {
                    'active' => ['En ligne', 'success'],
                    'pending' => ['En attente de validation', 'warning'],
                    default => ['Refusé ou retiré', 'danger'],
                };
                $lien = $envoi['status'] === 'active'
                    ? '/torrents/' . $envoi['id']
                    : '/torrents/' . $envoi['id'] . '/modifier';
                ?>
                <li class="upload__queue-item">
                    <a class="upload__queue-title" href="<?= e($lien) ?>"><?= e($envoi['title']) ?></a>
                    <span class="upload__queue-meta">
                        <?= e($envoi['category_name']) ?>
                        · <?= e(format_bytes((int) $envoi['size_bytes'])) ?>
                        · <?= e(short_date($envoi['created_at'] ?? null)) ?>
                        <?php if ($envoi['status'] === 'active') : ?>
                            · <?= e((int) $envoi['seeders']) ?> seed<?= (int) $envoi['seeders'] > 1 ? 's' : '' ?>
                        <?php endif; ?>
                    </span>
                    <?= $view->include('components.badge', ['label' => $label, 'tone' => $tone]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <?= $view->include('components.pagination', [
        'url' => '/mes-envois',
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
