<?php

declare(strict_types=1);

/**
 * Publications refusées, à remettre en attente si le refus était à tort.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var list<array{id: int, title: string, action: string, detail: ?string, refused_at: string}> $items
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Torrents refusés</h1>
        <p class="page__subtitle">
            <?= $total === 0
                ? 'Aucune publication refusée à rouvrir.'
                : e($total) . ' refus, du plus récent au plus ancien. Remettre en attente la renvoie dans la file, qui exige toujours le seed.' ?>
        </p>
    </div>
    <a class="button button--ghost button--small" href="/moderation/torrents">Retour à la file</a>
</header>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'book',
        'title' => 'Aucun refus',
        'text' => 'Rien à remettre en attente.',
    ]) ?>
<?php else : ?>
    <div class="card table">
        <table>
            <thead>
            <tr>
                <th>Action</th>
                <th>Refusé</th>
                <th>Torrent</th>
                <th>Détail</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item) : ?>
                <tr>
                    <td>
                        <form method="post" action="/moderation/torrents/<?= e((string) $item['id']) ?>/remettre-en-attente">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button button--primary button--small" type="submit">Remettre en attente</button>
                        </form>
                    </td>
                    <td><?= e(relative_time($item['refused_at'])) ?></td>
                    <td>#<?= e((string) $item['id']) ?> — <?= e($item['title']) ?></td>
                    <td>
                        <?= $view->include('partials.moderation-action', ['action' => $item['action']]) ?>
                        <?php if (($item['detail'] ?? '') !== '') : ?>
                            <br><span class="muted"><?= e((string) $item['detail']) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/torrents/refuses',
        'page' => $page,
        'pages' => $pages,
        'query' => [],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
