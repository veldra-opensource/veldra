<?php

declare(strict_types=1);

/**
 * Liste des objectifs du tableau de bord.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $goals
 * @var array<string, string> $metrics
 * @var array<string, string> $periods
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Objectifs</h1>
        <p class="page__subtitle">
            Des cibles proposées sur le tableau de bord de chaque membre. Seules les métriques
            comptées par date acceptent une période « mois » ou « semaine ».
        </p>
    </div>
    <a class="button button--primary" href="/moderation/objectifs/creer">
        Nouvel objectif
    </a>
</header>

<?php if ($goals === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'target',
        'title' => 'Aucun objectif',
        'text' => 'Créez le premier objectif : il sera proposé sur tous les tableaux de bord.',
    ]) ?>
<?php else : ?>
    <div class="table card">
        <table>
            <thead>
                <tr>
                    <th>Objectif</th>
                    <th>Métrique</th>
                    <th>Cible</th>
                    <th>Période</th>
                    <th>Récompense</th>
                    <th>État</th>
                    <th class="table__actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($goals as $goal) : ?>
                    <tr>
                        <td>
                            <strong><?= e((string) $goal['title']) ?></strong>
                            <?php if (($goal['description'] ?? null) !== null && $goal['description'] !== '') : ?>
                                <p class="muted"><?= e((string) $goal['description']) ?></p>
                            <?php endif; ?>
                        </td>
                        <td><?= e($metrics[(string) $goal['metric']] ?? (string) $goal['metric']) ?></td>
                        <td><?= e((string) $goal['target']) ?></td>
                        <td><?= e($periods[(string) $goal['period']] ?? (string) $goal['period']) ?></td>
                        <td>
                            <?php if (($goal['bonus_points'] ?? null) !== null) : ?>
                                <?= e(number_format((float) $goal['bonus_points'], 2, ',', ' ')) ?> pts
                            <?php else : ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge <?= (int) $goal['is_active'] === 1 ? 'badge--success' : 'badge--neutral' ?>">
                                <?= (int) $goal['is_active'] === 1 ? 'Actif' : 'Inactif' ?>
                            </span>
                        </td>
                        <td class="table__actions">
                            <a class="button button--ghost button--small" href="/moderation/objectifs/<?= (int) $goal['id'] ?>/modifier">Modifier</a>
                            <form method="post" action="/moderation/objectifs/<?= (int) $goal['id'] ?>/basculer">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button--ghost button--small" type="submit">
                                    <?= (int) $goal['is_active'] === 1 ? 'Désactiver' : 'Activer' ?>
                                </button>
                            </form>
                            <form method="post" action="/moderation/objectifs/<?= (int) $goal['id'] ?>/supprimer"
                                  data-confirm="Supprimer cet objectif ?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button--danger button--small" type="submit">Supprimer</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php $view->stop(); ?>
