<?php

declare(strict_types=1);

/**
 * Page des notifications.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{item: array<int, mixed>, page: int, pages: int, total: int} $pagination
 */

$view->extend('layouts.app');
$view->start('content');

$items = $pagination['items'];
$typeLabels = [
    'forum.reply' => 'Réponse de forum',
    'forum.mention' => 'Mention',
    'torrent.swarm_dead' => 'Essaim éteint',
    'announcement' => 'Actualité',
];
?>
<header class="page__header page__header--wrap">
    <div>
        <h1 class="page__title">Notifications</h1>
        <p class="page__subtitle">
            <?= e($pagination['total']) ?> notification<?= $pagination['total'] > 1 ? 's' : '' ?><?= ($pagination['unreadOnly'] ?? false) ? ' non lue' . ($pagination['total'] > 1 ? 's' : '') : '' ?>
        </p>

        <?php if (($pagination['unread'] ?? 0) > 0 || ($pagination['unreadOnly'] ?? false)) : ?>
            <nav class="tabs tabs--compact" aria-label="Filtrer les notifications">
                <a class="tabs__link<?= ($pagination['unreadOnly'] ?? false) ? '' : ' tabs__link--active' ?>" href="/notifications">Toutes</a>
                <a class="tabs__link<?= ($pagination['unreadOnly'] ?? false) ? ' tabs__link--active' : '' ?>" href="/notifications?filtre=non-lues">
                    Non lues<?= ($pagination['unread'] ?? 0) > 0 ? ' (' . e($pagination['unread']) . ')' : '' ?>
                </a>
            </nav>
        <?php endif; ?>
    </div>

    <?php if ($items !== []) : ?>
        <div class="page__header-actions">
            <form method="post" action="/notifications/marquer-tout-lu">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost" type="submit">Tout marquer comme lu</button>
            </form>

            <form method="post" action="/notifications/supprimer-tout" data-confirm="Supprimer toutes vos notifications ? Cette action est irréversible.">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--danger" type="submit">Supprimer tout</button>
            </form>
        </div>
    <?php endif; ?>
</header>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'inbox',
        'title' => 'Aucune notification',
        'text' => 'Les réponses à vos sujets, les mentions et les récompenses apparaîtront ici.',
    ]) ?>
<?php else : ?>
    <ul class="notification-list">
        <?php foreach ($items as $item) : ?>
            <li class="notification<?= (int) $item['is_read'] === 1 ? ' notification--read' : '' ?>">
                <a class="notification__link" href="/notifications/<?= e($item['id']) ?>/lire">
                    <span class="notification__dot" aria-hidden="true"></span>

                    <span class="notification__body">
                        <span class="notification__type">
                            <?= e($typeLabels[$item['type']] ?? 'Notification') ?>
                        </span>
                        <span class="notification__title"><?= e($item['title']) ?></span>
                        <span class="notification__time">
                            <?= $item['actor_name'] !== null ? 'par ' . e($item['actor_name']) . ' · ' : '' ?>
                            <?= e(relative_time($item['created_at'])) ?>
                        </span>
                    </span>
                </a>

                <?php if ((int) $item['is_read'] === 0) : ?>
                    <form class="notification__mark" method="post" action="/notifications/<?= e($item['id']) ?>/marquer-lu">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button
                            class="notification__check"
                            type="submit"
                            data-tooltip="Marquer comme lu"
                            data-tooltip-align="end"
                            aria-label="Marquer cette notification comme lue">
                            <?= $view->include('components.icon', ['name' => 'check']) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?= $view->include('components.pagination', [
        'url' => '/notifications',
        'page' => $pagination['page'],
        'pages' => $pagination['pages'],
        'query' => ($pagination['unreadOnly'] ?? false) ? ['filtre' => 'non-lues'] : [],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
