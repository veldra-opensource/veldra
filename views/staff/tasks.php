<?php

declare(strict_types=1);

/**
 * État des tâches planifiées.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var list<array{name: string, interval: int, last: ?int, late: bool, error: ?string}> $rows
 * @var int $problems
 */

$view->extend('layouts.app');
$view->start('content');

$duree = static function (int $minutes): string {
    if ($minutes >= 1440) {
        return (int) round($minutes / 1440) . ' j';
    }

    if ($minutes >= 60) {
        return (int) round($minutes / 60) . ' h';
    }

    return $minutes . ' min';
};
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Tâches planifiées</h1>
        <p class="page__subtitle">
            Le cron appelle <code>bin/cron</code> chaque minute ; chaque tâche
            s’exécute selon son intervalle. Une tâche en retard signale que le
            cron ne tourne plus, ou qu’elle échoue à chaque passage.
        </p>
    </div>
</header>

<?php if ($problems > 0) : ?>
    <div class="alert alert--warning" role="alert">
        <?= (int) $problems ?> tâche<?= $problems > 1 ? 's' : '' ?> en retard ou impossible à charger.
        Vérifiez <code>storage/logs/cron.log</code> sur le serveur.
    </div>
<?php else : ?>
    <div class="alert alert--success" role="status">
        Toutes les tâches sont passées dans leur intervalle.
    </div>
<?php endif; ?>

<div class="card">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Tâche</th>
                <th scope="col">Intervalle</th>
                <th scope="col">Dernière exécution</th>
                <th scope="col">État</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <th scope="row"><code><?= e($row['name']) ?></code></th>
                    <td><?= $row['error'] === null ? e($duree($row['interval'])) : '—' ?></td>
                    <td>
                        <?php if ($row['last'] === null) : ?>
                            jamais
                        <?php else : ?>
                            <?= e(relative_time(date('Y-m-d H:i:s', $row['last']))) ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($row['error'] !== null) : ?>
                            <span class="badge badge--danger">ne se charge pas</span>
                            <span class="field__help"><?= e($row['error']) ?></span>
                        <?php elseif ($row['late']) : ?>
                            <span class="badge badge--warning">en retard</span>
                        <?php else : ?>
                            <span class="badge badge--success">à jour</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php $view->stop(); ?>
