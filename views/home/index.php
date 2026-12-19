<?php

declare(strict_types=1);

/**
 * Accueil : ce qui vient d'arriver sur le site.
 *
 * Deux vitrines, sans pagination : l'accueil donne envie d'entrer dans le
 * catalogue, il ne le remplace pas. Chaque vitrine renvoie vers le catalogue
 * déjà filtré sur ce qu'elle montre — cliquer prolonge la liste au lieu de la
 * remplacer par une autre.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User|null $currentUser
 * @var array<int, array<string, mixed>> $latest
 * @var array<int, array<string, mixed>> $exclusives
 * @var string $vueExclusive
 * @var string $vueLatest
 * @var array<int, array{id: int, name: string}> $categories
 * @var list<int> $hiddenCategoryIds
 */

$view->extend('layouts.app');
$view->start('content');

$prenom = ($currentUser ?? null) !== null ? $currentUser->username : null;

$presentations = [
    'cartes' => ['icon' => 'view-cards', 'label' => 'Cartes'],
    'liste' => ['icon' => 'view-list', 'label' => 'Liste'],
    'galerie' => ['icon' => 'view-gallery', 'label' => 'Galerie'],
];

// Une vitrine se décrit par des données : ajouter « les plus partagés » demain
// tiendra en une entrée, pas en un bloc de balises recopié.
$vitrines = [
    [
        'items' => $exclusives,
        'icon' => 'sparkle',
        'title' => 'Les exclusivités du site',
        'intro' => 'Encodées, montées ou produites ici. On ne les trouve nulle part ailleurs.',
        'url' => '/torrents?exclusif=1',
        'link' => 'Toutes les exclusivités',
        'empty' => 'Aucune exclusivité pour l\'instant. La première viendra d\'un membre — peut-être vous.',
        'modifier' => 'showcase--exclusive',
        'pref' => 'display.home_exclusive_view',
        'vue' => $vueExclusive,
    ],
    [
        'items' => $latest,
        'icon' => 'torrent',
        'title' => 'Les dernières sorties',
        'intro' => 'Les publications les plus récentes, toutes catégories confondues.',
        'url' => '/torrents?tri=recent',
        'link' => 'Tout le catalogue',
        'empty' => 'Le catalogue est encore vide.',
        'modifier' => '',
        'pref' => 'display.home_latest_view',
        'vue' => $vueLatest,
        'filtre' => true,
    ],
];
?>
<section class="hero">
    <div class="hero__glow" aria-hidden="true"></div>

    <a class="button button--ghost button--small hero__news" href="/annonces">
        <?= $view->include('components.icon', ['name' => 'megaphone', 'class' => 'button__icon']) ?>
        Actualités
    </a>

    <div class="hero__content">
        <p class="hero__eyebrow">Bienvenue<?= $prenom !== null ? ', ' . e($prenom) : '' ?></p>

        <h1 class="hero__title">
            Tout ce qui compte, <span class="hero__accent">partagé entre nous.</span>
        </h1>

        <p class="hero__text">
            Un catalogue tenu par ses membres, sans publicité ni traçage.
            Ce que vous regardez ne regarde que vous.
        </p>

        <div class="hero__actions">
            <a class="button button--primary button--small" href="/torrents">
                <?= $view->include('components.icon', ['name' => 'torrent', 'class' => 'button__icon']) ?>
                Parcourir le catalogue
            </a>

            <a class="button button--ghost button--small" href="/torrents?exclusif=1">
                <?= $view->include('components.icon', ['name' => 'sparkle', 'class' => 'button__icon']) ?>
                Voir les exclusivités
            </a>
        </div>
    </div>
</section>

<?php foreach ($vitrines as $vitrine) : ?>
    <?php
    $vue = $vitrine['vue'];
    $clef = $vitrine['pref'];
    ?>
    <section class="showcase <?= e($vitrine['modifier']) ?>">
        <div class="showcase__head">
            <h2 class="showcase__title">
                <?= $view->include('components.icon', [
                    'name' => $vitrine['icon'],
                    'class' => 'showcase__icon',
                ]) ?>
                <?= e($vitrine['title']) ?>
            </h2>

            <div class="showcase__actions">
                <?php if (($vitrine['filtre'] ?? false) && ($categories ?? []) !== []) : ?>
                    <?= $view->include('partials.home-categories', [
                        'categories' => $categories,
                        'hiddenCategoryIds' => $hiddenCategoryIds ?? [],
                    ]) ?>
                <?php endif; ?>

                <nav class="viewswitch viewswitch--compact" role="group" aria-label="Présentation">
                    <?php foreach ($presentations as $cle => $presentation) : ?>
                        <?php $actif = $vue === $cle; ?>
                        <button class="viewswitch__button <?= $actif ? 'viewswitch__button--active' : '' ?>"
                                type="button"
                                title="<?= e($presentation['label']) ?>"
                                data-pref="<?= e($clef) ?>"
                                data-pref-value="<?= e($cle) ?>"
                                data-pref-reload
                                aria-checked="<?= $actif ? 'true' : 'false' ?>">
                            <?= $view->include('components.icon', [
                                'name' => $presentation['icon'],
                                'class' => 'viewswitch__icon',
                            ]) ?>
                            <span class="sr-only"><?= e($presentation['label']) ?></span>
                        </button>
                    <?php endforeach; ?>
                </nav>

                <a class="showcase__link" href="<?= e($vitrine['url']) ?>">
                    <?= e($vitrine['link']) ?>
                    <span class="showcase__link-arrow" aria-hidden="true">→</span>
                </a>
            </div>
        </div>

        <p class="showcase__intro"><?= e($vitrine['intro']) ?></p>

        <?php if ($vitrine['items'] === []) : ?>
            <p class="showcase__empty"><?= e($vitrine['empty']) ?></p>
        <?php else : ?>
            <div class="torrents torrents--<?= e($vue) ?>" data-hover-preview>
                <?php foreach ($vitrine['items'] as $torrent) : ?>
                    <?= $view->include('partials.torrent-item', ['torrent' => $torrent, 'mode' => $vue]) ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<div class="torrent-preview" data-preview hidden aria-hidden="true">
    <img class="torrent-preview__image" src="" alt="" data-preview-image>
    <p class="torrent-preview__title" data-preview-title></p>
</div>
<?php $view->stop(); ?>
