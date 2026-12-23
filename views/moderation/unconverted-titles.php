<?php

declare(strict_types=1);

/**
 * Fiches reprises dont le titre n'est pas encore à la convention.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var list<array{id: int, username: string}> $members
 * @var int $memberId
 * @var list<array{id: int, title: string, status: string, proposed: string|null, reason: string|null}> $items
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var int $toFix
 * @var int $toCheck
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Titres non convertis</h1>
        <p class="page__subtitle">
            <?= $total === 0
                ? 'Tous les titres des fiches reprises de ce membre sont à la convention.'
                : e($toFix) . ' avec une proposition, ' . e($toCheck) . ' à vérifier à la main. Les noms de fichiers et le NFO ont été recoupés avec la fiche.' ?>
        </p>
    </div>
</header>

<nav class="tabs" aria-label="Contrôles des fiches">
    <a class="tabs__link" href="/moderation/fiches">Fiches à vérifier</a>
    <a class="tabs__link tabs__link--active" href="/moderation/fiches/titres">Titres non convertis</a>
</nav>

<form method="get" action="/moderation/fiches/titres" class="queue__author-filter">
    <label class="queue__author-label" for="titles-member">Membre</label>
    <select class="field__input queue__author-input" id="titles-member" name="membre">
        <?php foreach ($members as $member) : ?>
            <option value="<?= e($member['id']) ?>" <?= $member['id'] === $memberId ? 'selected' : '' ?>><?= e($member['username']) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="button button--ghost button--small" type="submit">Voir</button>
</form>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'inbox',
        'title' => 'Rien à convertir',
        'text' => 'Aucune fiche reprise de ce membre n’a un titre à corriger.',
    ]) ?>
<?php else : ?>
    <div class="sheets__list">
        <?php foreach ($items as $item) : ?>
            <article class="card sheets__item">
                <div class="sheets__body">
                    <h2 class="sheets__title"><a href="/torrents/<?= e($item['id']) ?>"><?= e($item['title']) ?></a></h2>
                    <p class="sheets__mismatch">
                        <?php if ($item['status'] === 'a_corriger') : ?>
                            <span class="badge badge--success">Proposition</span> Titre sûr déduit de la fiche : relisez puis renommez.
                        <?php else : ?>
                            <span class="badge badge--warning">À vérifier</span> <?= e((string) $item['reason']) ?>
                        <?php endif; ?>
                    </p>
                    <form method="post" action="/moderation/fiches/titres/<?= e($item['id']) ?>/titre?membre=<?= e($memberId) ?>" class="sheets__rename">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="previous" value="<?= e($item['title']) ?>">
                        <input class="field__input sheets__rename-input" type="text" name="title" maxlength="255"
                               value="<?= e($item['proposed'] ?? $item['title']) ?>" aria-label="Nouveau titre de <?= e($item['title']) ?>">
                        <button class="button button--ghost button--small" type="submit">Renommer</button>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/fiches/titres',
        'query' => ['membre' => (string) $memberId],
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
