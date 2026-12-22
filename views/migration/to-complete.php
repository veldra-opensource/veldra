<?php

declare(strict_types=1);

/**
 * Page « À compléter » : les fiches de l'ancien site que le membre doit
 * compléter avant leur reprise sur Veldra.
 *
 * Chaque fiche se déplie : titre, catégorie, attributs et description,
 * devinés depuis l'ancien site et modifiables. Un torrent incomplet se
 * complète ici, ou se décoche. Rien n'est publié avant « Reprendre ».
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $csrfToken
 * @var string $username
 * @var array<int, array<string, mixed>> $items
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var int $perPage
 * @var array<int, array<string, mixed>> $teams
 * @var array<int, array<string, mixed>> $categories
 * @var array<int, array<int, array<string, mixed>>> $groups
 */

$view->extend('layouts.app');
$view->start('content');

$complete = count(array_filter($items, static fn (array $item): bool => $item['missing'] === []));
$categoryNames = [];
foreach ($categories as $category) {
    $categoryNames[(int) $category['id']] = (string) $category['name'];
}
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Fiches à compléter</h1>
        <p class="page__subtitle">
            Ces fiches de l'ancien site seront ajoutées au compte <strong><?= e($username) ?></strong>.
            Dépliez-en une pour vérifier sa fiche : les champs obligatoires manquants s'affichent en premier.
        </p>
    </div>
</header>

<section class="migration migration--preview card">
    <?php if ($items === []) : ?>
        <p class="migration__empty">Aucune fiche à compléter.</p>
    <?php else : ?>
        <p class="migration__hint" data-migration-tally>
            <?= e($complete) ?> sur <?= e(count($items)) ?> torrent(s) complet(s).
        </p>
        <?php if ($pages > 1) : ?>
            <p class="migration__hint">
                Fiches <?= e(($page - 1) * $perPage + 1) ?> à <?= e(($page - 1) * $perPage + count($items)) ?>
                sur <?= e($total) ?>. Les fiches reprises quittent la liste : les suivantes
                prennent leur place.
            </p>
        <?php endif; ?>
        <div class="migration__bulk">
            <button class="button button--ghost button--small" type="button" data-migration-all="1">Tout cocher</button>
            <button class="button button--ghost button--small" type="button" data-migration-all="0">Tout décocher</button>
            <button class="button button--ghost button--small" type="button" data-migration-incomplete>Décocher les incomplets</button>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="/migration/completer" data-migration-preview
          data-groups="<?= e(json_encode($groups, JSON_UNESCAPED_UNICODE)) ?>">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="page" value="<?= e($page) ?>">

        <?php if ($teams !== []) : ?>
            <div class="field">
                <label class="field__label" for="migration-team">Team pour vos publications</label>
                <select class="field__input" id="migration-team" name="team_id">
                    <option value="0">Publication individuelle</option>
                    <?php foreach ($teams as $team) : ?>
                        <option value="<?= e($team['id']) ?>"><?= e($team['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <details data-migration-bulk-fields hidden>
            <summary>Compléter des champs par lot</summary>
            <p>Chaque valeur s'applique uniquement aux torrents cochés où ce champ est obligatoire et vide.</p>
            <div data-migration-bulk-options></div>
        </details>

        <div class="migration__torrents">
            <?php foreach ($items as $item) : ?>
                <?= $view->include('migration._sheet', [
                    'item' => $item,
                    'username' => $username,
                    'categoryNames' => $categoryNames,
                    'groups' => $groups,
                ]) ?>
            <?php endforeach; ?>
        </div>

        <?php if ($items !== []) : ?>
            <button class="button button--primary button--block" type="submit" data-migration-validate>Reprendre les fiches cochées</button>
        <?php endif; ?>
    </form>

    <?= $view->include('components.pagination', [
        'url' => '/migration/completer',
        'page' => $page,
        'pages' => $pages,
    ]) ?>
</section>
<?php $view->stop(); ?>
