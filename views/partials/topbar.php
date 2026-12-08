<?php

declare(strict_types=1);

/**
 * Barre supérieure : recherche globale, notifications, compte.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User|null $currentUser
 * @var string $csrfToken
 * @var string $active Identifiant de l'entrée de navigation en cours.
 */

$csrfToken ??= '';
$active ??= '';
$can ??= static fn (string $permission): bool => false;

if (($currentUser ?? null) === null) {
    return;
}

// Ce que couvre la recherche globale. L'ordre est celui de la phrase affichée.
$portees = [
    'torrents' => 'un torrent',
    'members' => 'un membre',
    'forum' => 'un sujet',
];

// Une page dotée de sa propre recherche ne se cite pas ici : deux champs
// promettant la même chose sur le même écran, c'est une hésitation de plus à
// chaque frappe. La recherche globale, elle, continue de tout couvrir.
unset($portees[$active]);

$placeholder = 'Rechercher ' . implode(', ', $portees) . '…';
?>
<header class="topbar">
    <button class="topbar__toggle" type="button" data-sidebar-toggle aria-label="Ouvrir la navigation" aria-expanded="false">
        <?= $view->include('components.icon', ['name' => 'menu', 'class' => 'button__icon']) ?>
    </button>

    <div class="topbar__center">
        <?= $view->include('partials.tracker-status', ['trackerStatus' => $trackerStatus ?? null]) ?>

        <form class="search" method="get" action="/recherche" role="search">
            <?= $view->include('components.icon', ['name' => 'search', 'class' => 'search__icon']) ?>
            <label class="sr-only" for="recherche-globale">Rechercher</label>
            <input
                class="search__input"
                id="recherche-globale"
                type="search"
                name="q"
                placeholder="<?= e($placeholder) ?>"
                autocomplete="off"
                data-search-input
                data-autocomplete
                data-endpoint="/recherche/suggestions"
                data-label="title"
                data-meta="meta"
                data-href="url"
            >
            <kbd class="search__shortcut">Ctrl K</kbd>
        </form>

        <?php // Masqué à qui ne peut pas publier : une porte fermée à clé vaut
              // mieux qu'une porte peinte sur un mur. Le droit réel reste vérifié
              // côté serveur. ?>
            <a class="button button--ghost button--small topbar__upload" href="/upload">
                <?= $view->include('components.icon', ['name' => 'upload', 'class' => 'button__icon']) ?>
                <span class="topbar__upload-label">Uploader</span>
            </a>
    </div>

    <div class="topbar__actions">
        <?= $view->include('partials.account-stats', ['user' => $currentUser]) ?>
        <?= $view->include('partials.notifications') ?>
        <?= $view->include('partials.account-menu', [
            'user' => $currentUser,
            'csrfToken' => $csrfToken,
            'active' => $active,
            'can' => $can,
        ]) ?>
    </div>
</header>
