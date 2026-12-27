<?php

declare(strict_types=1);

/**
 * Catalogue des torrents : grille filtrable et paginée.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $browse
 * @var string $viewMode Présentation choisie : cartes, liste ou galerie.
 * @var array<int, array{id: int, name: string, slug: string}> $allTags
 * @var list<string> $tagsChoisis Slugs des tags sélectionnés.
 * @var string|null $periode Période de mise en ligne filtrée (24h, 7j).
 * @var bool $masquerMesEnvois Les torrents publiés par le membre sont masqués.
 */

$view->extend('layouts.app');
$view->start('content');

$items = $browse['items'] ?? [];
$categories = $browse['categories'] ?? [];
$activeCategory = $browse['activeCategory'] ?? null;
$activePath = $browse['activePath'] ?? [];
$query = (string) ($browse['query'] ?? '');
$freeleechOnly = (bool) ($browse['freeleechOnly'] ?? false);
$exclusiveOnly = (bool) ($browse['exclusiveOnly'] ?? false);
$attributeGroups = $browse['attributeGroups'] ?? [];
$attributeFilters = $browse['attributeFilters'] ?? [];
$allTags = $allTags ?? [];
$tagsChoisis = $tagsChoisis ?? [];
$sort = (string) ($browse['sort'] ?? 'recent');
$periode = $periode ?? null;
$masquerMesEnvois = (bool) ($masquerMesEnvois ?? false);
$vue = in_array($viewMode ?? '', ['cartes', 'liste', 'galerie'], true) ? $viewMode : 'cartes';
$page = (int) ($browse['page'] ?? 1);
$pages = (int) ($browse['pages'] ?? 1);
$activeSlug = $activeCategory !== null ? (string) $activeCategory['slug'] : null;

$periodOptions = [
    '' => 'Toutes les dates',
    '24h' => 'Dernières 24 h',
    '7j' => '7 derniers jours',
];

$sortOptions = [
    'recent' => 'Mise en ligne récente',
    'seeders' => 'Plus de seedeurs',
    'leechers' => 'Plus de leechers',
    'size' => 'Plus gros',
    'name' => 'Nom',
];

// Filtres actifs, décrits une fois : ils doivent survivre à un changement de
// catégorie comme à un changement de page, sinon cliquer sur « Films » depuis
// les exclusivités ramènerait tout le catalogue.
$filtres = [
    'q' => $query,
    'categorie' => $activeSlug,
    'freeleech' => $freeleechOnly ? '1' : null,
    'exclusif' => $exclusiveOnly ? '1' : null,
    'tri' => $sort,
    'periode' => $periode,
    'masquer_mes_envois' => $masquerMesEnvois ? '1' : null,
    'attr' => $attributeFilters !== [] ? $attributeFilters : null,
    'tags' => $tagsChoisis !== [] ? $tagsChoisis : null,
    // Absente de l'URL en présentation par défaut : un lien partagé ne doit pas
    // imposer une mise en page à celui qui le reçoit.
    'vue' => $vue !== 'cartes' ? $vue : null,
];

// Changer de catégorie remet les attributs à zéro : ceux de « Films » n'ont
// aucun sens sous « Musique », et les traîner ne renverrait aucun résultat.
$categoryUrlFiltres = static fn (string $slug): array => array_filter(
    ['categorie' => $slug, 'attr' => null] + $filtres,
    static fn ($value): bool => $value !== null && $value !== '',
);

/**
 * Bascule une valeur d'attribut dans l'URL : cliquer une facette active
 * l'ajoute, cliquer une facette active la retire.
 */
$attributeUrl = static function (string $groupSlug, string $valueSlug) use ($filtres, $attributeFilters): string {
    $courants = $attributeFilters;
    $valeurs = $courants[$groupSlug] ?? [];

    $valeurs = in_array($valueSlug, $valeurs, true)
        ? array_values(array_diff($valeurs, [$valueSlug]))
        : [...$valeurs, $valueSlug];

    if ($valeurs === []) {
        unset($courants[$groupSlug]);
    } else {
        $courants[$groupSlug] = $valeurs;
    }

    return '/torrents?' . http_build_query(array_filter(
        ['attr' => $courants !== [] ? $courants : null] + $filtres,
        static fn ($value): bool => $value !== null && $value !== '',
    ));
};

// $extra en premier : dans une union de tableaux, c'est l'opérande de gauche
// qui l'emporte, et l'appelant doit pouvoir écraser un filtre courant.
$filterQuery = static fn (array $extra): array => array_filter(
    $extra + $filtres,
    static fn ($value): bool => $value !== null && $value !== '',
);

$categoryUrl = static fn (string $slug): string => '/torrents?' . http_build_query(
    $categoryUrlFiltres($slug),
);
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Torrents</h1>
        <p class="page__subtitle">Le catalogue de la communauté, filtré par catégorie.</p>
    </div>
</header>

<?php if (($browse['freeleechActive'] ?? false) === true) : ?>
    <div class="alert alert--freeleech" role="status">
        <?php $raison = (string) ($browse['freeleechReason'] ?? 'Freeleech en cours'); ?>
        <?= e($raison) ?> — aucun ratio ne sera débité pendant cet événement.
    </div>
<?php endif; ?>

<?php // L'événement d'upload s'annonce au même endroit que le freeleech : ce
      // sont deux avantages temporaires, on les cherche au même endroit. ?>
<?php if (($browse['uploadEventActive'] ?? false) === true) : ?>
    <div class="alert alert--upload-event" role="status">
        <strong><?= e((string) $browse['uploadEventLabel']) ?></strong> —
        tout ce que vous envoyez est crédité au-delà du réel
        <?php if (($browse['uploadEventUntil'] ?? null) !== null) : ?>
            jusqu’au <?= e(date('d/m/Y à H\hi', (int) strtotime((string) $browse['uploadEventUntil']))) ?>.
        <?php else : ?>
            jusqu’à nouvel ordre.
        <?php endif; ?>
    </div>
<?php endif; ?>

<form class="torrent-filters" method="get" action="/torrents" role="search">
    <?php // Marque un envoi du formulaire : l'état des cases fait alors foi (et est retenu). ?>
    <input type="hidden" name="filtres" value="1">
    <label class="sr-only" for="torrent-q">Rechercher un torrent</label>
    <input class="field__input torrent-filters__input" type="search" id="torrent-q" name="q"
           value="<?= e($query) ?>" placeholder="Rechercher un torrent…">

    <?php if ($activeSlug !== null) : ?>
        <input type="hidden" name="categorie" value="<?= e($activeSlug) ?>">
    <?php endif; ?>

    <label class="sr-only" for="torrent-tri">Trier par</label>
    <select class="field__input field__input--select" id="torrent-tri" name="tri">
        <?php foreach ($sortOptions as $value => $label) : ?>
            <option value="<?= e($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>

    <label class="sr-only" for="torrent-periode">Mis en ligne</label>
    <select class="field__input field__input--select" id="torrent-periode" name="periode">
        <?php foreach ($periodOptions as $value => $label) : ?>
            <option value="<?= e($value) ?>" <?= (string) $periode === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>

    <label class="toggle">
        <input type="checkbox" name="freeleech" value="1" <?= $freeleechOnly ? 'checked' : '' ?>>
        <span class="toggle__track" aria-hidden="true"></span>
        <span class="toggle__label">Freeleech</span>
    </label>

    <label class="toggle">
        <input type="checkbox" name="exclusif" value="1" <?= $exclusiveOnly ? 'checked' : '' ?>>
        <span class="toggle__track" aria-hidden="true"></span>
        <span class="toggle__label">Exclusivités</span>
    </label>

    <label class="toggle">
        <input type="checkbox" name="masquer_mes_envois" value="1" <?= $masquerMesEnvois ? 'checked' : '' ?>>
        <span class="toggle__track" aria-hidden="true"></span>
        <span class="toggle__label">Masquer mes envois</span>
    </label>

    <?php if ($allTags !== []) : ?>
        <label class="sr-only" for="torrent-tags">Tags</label>
        <select class="field__input field__input--select" id="torrent-tags" name="tags[]" multiple size="1"
                aria-label="Filtrer par tag">
            <option value="">— Tag —</option>
            <?php foreach ($allTags as $tag) : ?>
                <option value="<?= e($tag['slug']) ?>"
                    <?= in_array($tag['slug'], $tagsChoisis, true) ? 'selected' : '' ?>>
                    <?= e($tag['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>

    <button class="button button--primary" type="submit">Filtrer</button>
</form>

<nav class="category-chips" aria-label="Catégories">
    <?php
        // Index slug → nœud pour afficher la lignée active ligne à ligne.
        $bySlug = [];

        $indexTree = static function (array $nodes) use (&$indexTree, &$bySlug): void {
            foreach ($nodes as $node) {
                $bySlug[(string) $node['slug']] = $node;
                $indexTree($node['children']);
            }
        };
        $indexTree($categories);

        $renderChip = static function (array $node, bool $isActive, bool $pinned = false) use ($categoryUrl): void {
        ?>
            <a class="chip <?= $isActive ? 'chip--active' : '' ?> <?= $pinned ? 'chip--pinned' : '' ?>"
               href="<?= e($categoryUrl((string) $node['slug'])) ?>"
               <?= $isActive ? 'aria-current="page"' : '' ?>>
                <?= e($node['name']) ?>
                <?php if ($node['children'] !== []) : ?>
                    <span class="chip__caret" aria-hidden="true">▾</span>
                <?php endif; ?>
                <span class="chip__count"><?= e($node['torrent_count']) ?></span>
            </a>
        <?php
        };

        // Les catégories réservées au staff ne se rangent pas dans la file des
        // catégories ouvertes : elles sont d'une autre nature, et les mêler
        // ferait chercher plus longtemps ce qu'on vient réellement parcourir.
        // Elles partent donc à l'opposé de la ligne.
        $ouvertes = [];
        $epinglees = [];

        foreach ($categories as $category) {
            $reservee = ($category['upload_permission'] ?? null) !== null;
            $reservee ? $epinglees[] = $category : $ouvertes[] = $category;
        }
    ?>

    <div class="category-chips__row">
        <a class="chip <?= $activeSlug === null ? 'chip--active' : '' ?>"
           href="<?= e($categoryUrl('')) ?>"
           <?= $activeSlug === null ? 'aria-current="page"' : '' ?>>
            Toutes les catégories
        </a>
        <?php foreach ($ouvertes as $category) : ?>
            <?php $renderChip($category, ($activePath[0] ?? null) === $category['slug']); ?>
        <?php endforeach; ?>

        <?php foreach ($epinglees as $index => $category) : ?>
            <?php // Seule la première pousse : les suivantes se rangent derrière. ?>
            <?php $renderChip($category, ($activePath[0] ?? null) === $category['slug'], $index === 0); ?>
        <?php endforeach; ?>
    </div>

    <?php foreach ($activePath as $depth => $slug) : ?>
        <?php $node = $bySlug[$slug] ?? null; ?>
        <?php if ($node === null || $node['children'] === []) : continue; endif; ?>
        <div class="category-chips__row category-chips__row--nested">
            <span class="category-chips__crumb" aria-hidden="true"><?= e($node['name']) ?> ›</span>
            <?php foreach ($node['children'] as $child) : ?>
                <?php $renderChip($child, ($activePath[$depth + 1] ?? null) === $child['slug']); ?>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</nav>

<?php
$presentations = [
    'cartes' => ['icon' => 'view-cards', 'label' => 'Cartes'],
    'liste' => ['icon' => 'view-list', 'label' => 'Liste'],
    'galerie' => ['icon' => 'view-gallery', 'label' => 'Galerie'],
];
?>

<?php if ($attributeGroups !== []) : ?>
    <?php // Les facettes n'apparaissent qu'une catégorie choisie : hors d'elle,
          // « Résolution » et « Plateforme » n'auraient pas de sens commun. ?>
    <nav class="facets" aria-label="Filtres détaillés">
        <?php foreach ($attributeGroups as $groupe) : ?>
            <?php $actives = $attributeFilters[$groupe['slug']] ?? []; ?>
            <div class="facets__group">
                <p class="facets__label"><?= e($groupe['name']) ?></p>

                <div class="facets__values">
                    <?php foreach ($groupe['values'] as $valeur) : ?>
                        <?php $active = in_array($valeur['slug'], $actives, true); ?>
                        <a class="chip <?= $active ? 'chip--active' : '' ?>"
                           href="<?= e($attributeUrl($groupe['slug'], $valeur['slug'])) ?>"
                           <?= $active ? 'aria-current="true"' : '' ?>>
                            <?= e($valeur['name']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<div class="catalog-bar">
    <p class="catalog-bar__count">
        <?= e($browse['total'] ?? 0) ?> torrent<?= (int) ($browse['total'] ?? 0) > 1 ? 's' : '' ?>
        <?php // Rempli par catalog-news.js : la dernière visite n'est connue que du
              // navigateur, le serveur n'en garde aucune trace (Zero Log). ?>
        <span class="catalog-bar__new" data-new-count hidden></span>
        <button class="catalog-bar__seen" type="button" data-mark-seen hidden>Tout marquer comme vu</button>
    </p>

    <nav class="viewswitch" aria-label="Présentation">
        <?php foreach ($presentations as $cle => $presentation) : ?>
            <?php $actif = $vue === $cle; ?>
            <a class="viewswitch__button <?= $actif ? 'viewswitch__button--active' : '' ?>"
               <?php // Toujours explicite, « cartes » compris : sans paramètre,
                     // le serveur retomberait sur la préférence enregistrée et
                     // le bouton par défaut ne ferait rien. ?>
               href="/torrents?<?= e(http_build_query($filterQuery(['vue' => $cle]))) ?>"
               title="<?= e($presentation['label']) ?>"
               <?= $actif ? 'aria-current="true"' : '' ?>>
                <?= $view->include('components.icon', [
                    'name' => $presentation['icon'],
                    'class' => 'viewswitch__icon',
                ]) ?>
                <span class="sr-only"><?= e($presentation['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
</div>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'torrent',
        'title' => 'Aucun torrent trouvé',
        'text' => 'Modifiez vos filtres ou revenez plus tard : le catalogue s\'enrichit en continu.',
    ]) ?>
<?php else : ?>
    <div class="torrents torrents--<?= e($vue) ?>" data-hover-preview data-last-visit
         <?= $sort === 'recent' && $page === 1 ? 'data-last-visit-mark' : '' ?>
         <?= $page < $pages ? 'data-more-pages' : '' ?>>
        <?php foreach ($items as $torrent) : ?>
            <?= $view->include('partials.torrent-item', ['torrent' => $torrent, 'mode' => $vue]) ?>
        <?php endforeach; ?>
    </div>

    <div class="torrent-preview" data-preview hidden aria-hidden="true">
        <img class="torrent-preview__image" src="" alt="" data-preview-image>
        <p class="torrent-preview__title" data-preview-title></p>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/torrents',
        'query' => $filterQuery([]),
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
