<?php

declare(strict_types=1);

/**
 * Torrents en ligne dont le titre contredit la fiche.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $items
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var int $fixable Publications du filtre pour lesquelles le titre tranche (bouton possible).
 * @var string $authorFilter Pseudo canonique dont on ne voit que les torrents, vide pour tous.
 * @var list<array{username: string, total: int}> $authors Auteurs ayant des divergences.
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Fiches à vérifier</h1>
        <p class="page__subtitle">
            <?= $total === 0
                ? 'Aucun torrent en ligne ne contredit sa fiche.'
                : e($total) . ' torrent' . ($total > 1 ? 's' : '') . ' en ligne dont le titre contredit la fiche. Le contrôle ne connaît pas la taille du fichier : jetez un œil avant de corriger.' ?>
        </p>
    </div>
</header>

<nav class="tabs" aria-label="Contrôles des fiches">
    <a class="tabs__link tabs__link--active" href="/moderation/fiches">Fiches à vérifier</a>
    <a class="tabs__link" href="/moderation/fiches/titres">Titres non convertis</a>
</nav>

<form method="get" action="/moderation/fiches" class="queue__author-filter">
    <label class="queue__author-label" for="sheets-author">Auteur</label>
    <input class="field__input queue__author-input" type="text" id="sheets-author" name="auteur" list="sheets-authors"
           value="<?= e($authorFilter) ?>" maxlength="50" placeholder="Voir un seul auteur" autocomplete="off">
    <datalist id="sheets-authors">
        <?php foreach ($authors as $author) : ?>
            <option value="<?= e($author['username']) ?>"><?= e($author['username'] . ' (' . $author['total'] . ')') ?></option>
        <?php endforeach; ?>
    </datalist>
    <button class="button button--ghost button--small" type="submit">Filtrer</button>
    <?php if ($authorFilter !== '') : ?>
        <a class="button button--ghost button--small" href="/moderation/fiches">Tous les auteurs</a>
    <?php endif; ?>
</form>

<?php if ($authorFilter !== '' && $total > 0) : ?>
    <form method="post" action="/moderation/fiches/prevenir" class="sheets__notify"
          data-confirm="Envoyer à cet auteur un message qui récapitule ses torrents à vérifier ?">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="auteur" value="<?= e($authorFilter) ?>">
        <input class="field__input sheets__notify-intro" type="text" name="intro" maxlength="500"
               placeholder="Mot pour l’auteur (facultatif)" aria-label="Mot d’introduction du message">
        <button class="button button--ghost button--small" type="submit">
            Prévenir l’auteur (récapitulatif)
        </button>
    </form>
<?php endif; ?>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'inbox',
        'title' => 'Rien à vérifier',
        'text' => 'Titres et fiches s’accordent pour tous les torrents en ligne de ce filtre.',
    ]) ?>
<?php else : ?>
    <?php $selectable = count(array_filter($items, static fn (array $item): bool => $item['fix'] !== null)); ?>
    <form id="sheets-bulk" method="post" action="/moderation/fiches/aligner" class="queue__bulk">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <div class="queue__bulk-bar">
            <label class="queue__select-all">
                <input type="checkbox" id="sheets-select-all" aria-label="Tout sélectionner sur cette page"
                       <?= $selectable === 0 ? 'disabled' : '' ?>>
                <span>Tout sélectionner sur cette page</span>
            </label>
            <?php if ($selectable === 0) : ?>
                <span class="muted">Aucune ligne de cette page n'a de correction automatique : reprends-les une par une (« Renommer » ou « Modifier » sur le torrent).</span>
            <?php endif; ?>
            <span class="queue__bulk-count" id="sheets-count">0 sélectionné(s)</span>
            <div class="queue__bulk-actions">
                <button class="button button--primary button--small" type="submit" id="sheets-align-btn" disabled
                        title="Pour chaque torrent coché dont la source de fiche contredit le titre, met la fiche sur la source du titre. L'ancienne valeur est journalisée.">
                    Mettre les fiches sur les titres
                </button>
            </div>
        </div>
    </form>

    <div class="sheets__list">
        <?php foreach ($items as $item) : ?>
            <article class="card sheets__item">
                <input type="checkbox" class="sheets__checkbox" name="torrent_ids[]" value="<?= e($item['id']) ?>"
                       form="sheets-bulk" aria-label="Sélectionner <?= e($item['title']) ?>"
                       <?= $item['fix'] === null ? 'disabled' : '' ?>>
                <div class="sheets__body">
                    <h2 class="sheets__title"><a href="/torrents/<?= e($item['id']) ?>"><?= e($item['title']) ?></a></h2>
                    <p class="queue__meta">
                        <?= e(format_bytes((int) $item['size_bytes'])) ?> · par <?= e($item['uploader_name']) ?> · <?= e(relative_time((string) $item['created_at'])) ?>
                    </p>
                    <?php foreach ($item['mismatches'] as $message) : ?>
                        <p class="sheets__mismatch"><span class="badge badge--warning">Divergence</span> <?= e($message) ?></p>
                    <?php endforeach; ?>
                    <form method="post" action="/moderation/fiches/<?= e($item['id']) ?>/titre" class="sheets__rename">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="previous" value="<?= e($item['title']) ?>">
                        <input class="field__input sheets__rename-input" type="text" name="title" maxlength="255"
                               value="<?= e($item['title_suggestion']) ?>" aria-label="Nouveau titre de <?= e($item['title']) ?>">
                        <button class="button button--ghost button--small" type="submit">Renommer</button>
                    </form>
                    <p class="muted sheets__fix">
                        <?= $item['fix'] !== null
                            ? 'Proposition : mettre la source de la fiche sur « ' . e($item['fix']) . ' ».'
                            : 'Pas de correction automatique : à voir à la main (« Modifier » sur le torrent).' ?>
                    </p>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/fiches',
        'query' => array_filter(['auteur' => $authorFilter], static fn (string $v): bool => $v !== ''),
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
<?php $view->start('scripts'); ?>
<script src="/assets/js/published-sheets.js" defer></script>
<?php $view->stop(); ?>
