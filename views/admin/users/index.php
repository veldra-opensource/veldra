<?php

declare(strict_types=1);

/**
 * Gestion des membres, liste et recherche.
 *
 * Le champ de recherche filtre par pseudo. La liste reste une page : la
 * pagination remplace les résultats, rien ne s'accumule.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $data
 */

$view->extend('layouts.app');
$view->start('content');

$etat = $data['etat'] ?? '';
$isNeverActive = $etat === 'never_active';
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Utilisateurs</h1>
        <p class="page__subtitle">
            <?php if ($isNeverActive) : ?>
                <?= e($data['total']) ?> compte<?= $data['total'] > 1 ? 's' : '' ?> sans aucun partage
                (jamais actif<?= $data['total'] > 1 ? 's' : '' ?>).
            <?php else : ?>
                <?= e($data['total']) ?> membre<?= $data['total'] > 1 ? 's' : '' ?>
                <?= $data['query'] !== '' ? ' correspondant à « ' . e($data['query']) . ' »' : '' ?>.
            <?php endif; ?>
        </p>
    </div>
</header>

<div class="btn-group" role="group" aria-label="Filtres">
    <a class="button button--small <?= $isNeverActive ? 'button--primary' : 'button--ghost' ?>"
       href="/administration/utilisateurs">Tous</a>
    <a class="button button--small <?= $isNeverActive ? 'button--ghost' : 'button--primary' ?>"
       href="/administration/utilisateurs?etat=never_active">Comptes jamais actifs</a>
</div>

<form class="staff-search" method="get" action="/administration/utilisateurs" role="search">
    <div class="field">
        <label class="sr-only" for="champ-recherche">Pseudo</label>
        <input class="field__input" id="champ-recherche" type="search" name="q"
               value="<?= e($data['query']) ?>" maxlength="50" placeholder="Rechercher un pseudo">
    </div>
    <button class="button button--primary" type="submit">Rechercher</button>
</form>

<?php if ($data['items'] === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'users',
        'title' => 'Aucun résultat',
        'text' => $isNeverActive
            ? 'Aucun compte sans partage.'
            : ($data['query'] !== ''
                ? 'Aucun membre ne correspond à cette recherche.'
                : 'La liste est vide.'),
    ]) ?>
<?php else : ?>
    <div class="card table">
        <table>
            <thead>
            <tr>
                <th>Pseudo</th>
                <th>Rôle</th>
                <th>Restriction</th>
                <th>Réputation</th>
                <th>Inscrit</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($data['items'] as $member) : ?>
                <tr>
                    <td><?= member_link((string) $member['username']) ?></td>
                    <td><?= e($member['role_name'] ?? '—') ?></td>
                    <td>
                        <?php if ((int) $member['restriction_level'] > 0) : ?>
                            <span class="badge badge--danger">Niveau <?= e($member['restriction_level']) ?></span>
                        <?php else : ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($member['reputation']) ?></td>
                    <td><?= e(relative_time((string) $member['created_at'])) ?></td>
                    <td class="table__actions">
                        <a class="button button--ghost button--small" href="/administration/utilisateurs/<?= e($member['id']) ?>">
                            Dossier
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/administration/utilisateurs',
        'page' => $data['page'],
        'pages' => $data['pages'],
        'query' => $isNeverActive ? ['etat' => 'never_active'] : ['q' => $data['query']],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
