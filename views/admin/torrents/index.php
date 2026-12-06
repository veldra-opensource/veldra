<?php

declare(strict_types=1);

/**
 * Administration du catalogue : chercher et agir sur n'importe quel torrent.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var list<array<string, mixed>> $items
 * @var string $search
 * @var string $statut
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var bool $peutFreeleech
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$statuts = [
    '' => 'Tous les statuts',
    'active' => 'En ligne',
    'pending' => 'En attente',
    'removed' => 'Retirés',
];

$tons = ['active' => 'success', 'pending' => 'warning', 'removed' => 'danger'];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Torrents</h1>
        <p class="page__subtitle">
            <?= e(number_format($total, 0, ',', ' ')) ?> résultat<?= $total > 1 ? 's' : '' ?> ·
            en ligne, en attente et retirés
        </p>
    </div>

    <?php if ($peutCorrigerTitres) : ?>
        <a class="button button--secondary button--small" href="/administration/torrents/titres">Corriger les titres</a>
    <?php endif; ?>
    <a class="button button--secondary button--small" href="/administration/diagnostic/catalogue">
        Santé du catalogue
    </a>
</header>

<section class="card">
    <form class="diagnostic__form" method="get" action="/administration/torrents">
        <div class="field">
            <label class="field__label" for="q">Titre, pseudo, identifiant ou info_hash</label>
            <input class="field__input" id="q" type="search" name="q"
                   value="<?= e($search) ?>" maxlength="190" autocomplete="off">
        </div>

        <div class="field">
            <label class="field__label" for="statut">Statut</label>
            <select class="field__input" id="statut" name="statut">
                <?php foreach ($statuts as $valeur => $libelle) : ?>
                    <option value="<?= e($valeur) ?>" <?= $statut === $valeur ? 'selected' : '' ?>>
                        <?= e($libelle) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <button class="button button--primary" type="submit">Chercher</button>
    </form>
</section>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'search',
        'title' => 'Aucun torrent',
        'text' => $search !== ''
            ? 'Rien ne correspond à cette recherche.'
            : 'Le catalogue est vide.',
    ]) ?>
<?php else : ?>
    <section class="card">
        <div class="table">
            <table>
                <thead>
                <tr>
                    <th>Torrent</th>
                    <th>Statut</th>
                    <th>Taille</th>
                    <th>S / L</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $item) : ?>
                    <?php $statutTorrent = (string) $item['status']; ?>
                    <tr>
                        <td>
                            <a href="/torrents/<?= e($item['id']) ?>"><?= e($item['title']) ?></a>
                            <p class="muted">
                                n° <?= e($item['id']) ?>
                                · <?= e($item['category_name'] ?? 'sans catégorie') ?>
                                · par <?= e(
                                    ($item['uploader_retired_at'] ?? null) !== null
                                        ? 'Uploader retiré'
                                        : ($item['uploader_name'] ?? 'compte supprimé'),
                                ) ?>
                                <?php if ((int) $item['is_public'] === 1) : ?>
                                    · public
                                <?php endif; ?>
                                <?php if ((int) $item['is_freeleech'] === 1) : ?>
                                    · <strong>freeleech</strong>
                                <?php endif; ?>
                            </p>
                        </td>
                        <td>
                            <?= $view->include('components.badge', [
                                'label' => $statuts[$statutTorrent] ?? $statutTorrent,
                                'tone' => $tons[$statutTorrent] ?? 'neutral',
                            ]) ?>
                        </td>
                        <td><?= e(format_bytes((int) $item['size_bytes'])) ?></td>
                        <td><?= e($item['seeders']) ?> / <?= e($item['leechers']) ?></td>
                        <td>
                            <div class="admin-torrents__actions">
                                <a class="button button--small button--ghost"
                                   href="/torrents/<?= e($item['id']) ?>/modifier">Modifier</a>

                                <a class="button button--small button--ghost"
                                   href="/administration/diagnostic/torrents/<?= e($item['id']) ?>">Essaim</a>

                                <?php if ($peutFreeleech) : ?>
                                    <form method="post"
                                          action="/administration/torrents/<?= e($item['id']) ?>/freeleech">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <button class="button button--small button--ghost" type="submit">
                                            <?= (int) $item['is_freeleech'] === 1 ? 'Ôter freeleech' : 'Freeleech' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($statutTorrent !== 'removed') : ?>
                                    <form method="post" action="/torrents/<?= e($item['id']) ?>/supprimer">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <button class="button button--small button--danger" type="submit"
                                                data-confirm="Retirer ce torrent du catalogue ?">
                                            Retirer
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?= $view->include('components.pagination', [
        'url' => '/administration/torrents',
        'query' => ['q' => $search, 'statut' => $statut],
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
