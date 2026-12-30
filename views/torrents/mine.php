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
 * @var string $search Mots cherchés dans les titres (vide : pas de recherche).
 * @var bool $withoutSeeders Ne montrer que les envois en ligne sans seedeur.
 */

$view->extend('layouts.app');
$view->start('content');

$filtre = $search !== '' || $withoutSeeders;
$conserve = array_filter([
    'q' => $search,
    'filtre' => $withoutSeeders ? 'sans-seedeur' : '',
], static fn (string $valeur): bool => $valeur !== '');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Mes envois</h1>
        <p class="page__subtitle">
            <?= e($total) ?> torrent<?= $total > 1 ? 's' : '' ?> <?= $filtre ? 'trouvé' : 'uploadé' ?><?= $total > 1 ? 's' : '' ?> · visible par vous seul.
        </p>
    </div>
    <a class="button button--ghost button--small" href="/upload">Publier un torrent</a>
</header>

<form class="uploads-search" method="get" action="/mes-envois" role="search">
    <div class="field">
        <label class="sr-only" for="envois-recherche">Titre</label>
        <input class="field__input" id="envois-recherche" type="search" name="q"
               value="<?= e($search) ?>" maxlength="80" placeholder="Rechercher dans mes envois">
    </div>
    <?php if ($withoutSeeders) : ?>
        <input type="hidden" name="filtre" value="sans-seedeur">
    <?php endif; ?>
    <button class="button button--primary" type="submit">Rechercher</button>
</form>

<div class="btn-group" role="group" aria-label="Filtres">
    <a class="button button--small <?= $withoutSeeders ? 'button--ghost' : 'button--primary' ?>"
       href="/mes-envois<?= $search !== '' ? '?' . e(http_build_query(['q' => $search])) : '' ?>">Tous</a>
    <a class="button button--small <?= $withoutSeeders ? 'button--primary' : 'button--ghost' ?>"
       href="/mes-envois?<?= e(http_build_query(array_filter(['q' => $search, 'filtre' => 'sans-seedeur']))) ?>">Sans seedeur</a>
</div>

<?php if ($uploads === []) : ?>
    <p class="empty__text">
        <?= $filtre ? 'Aucun envoi ne correspond.' : 'Vous n\'avez encore rien uploadé.' ?>
    </p>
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
        'query' => $conserve,
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
