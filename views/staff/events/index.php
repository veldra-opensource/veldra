<?php

declare(strict_types=1);

/**
 * Liste des événements et concours communautaires.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $events
 * @var array<string, array{label: string, description: string, action: string}> $types
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Événements</h1>
        <p class="page__subtitle">
            Des concours ouverts sur une période bornée, classement calculé sur des actions datées,
            prix versés automatiquement en points bonus à la clôture.
        </p>
    </div>
    <a class="button button--primary" href="/moderation/evenements/creer">Nouvel événement</a>
</header>

<?php if ($events === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'trophy',
        'title' => 'Aucun événement',
        'text' => 'Créez le premier concours : il apparaît sur la page publique et les tableaux de bord.',
    ]) ?>
<?php else : ?>
    <div class="table card">
        <table>
            <thead>
                <tr>
                    <th>Événement</th>
                    <th>Type</th>
                    <th>Période</th>
                    <th>Prix</th>
                    <th>État</th>
                    <th class="table__actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($events as $event) : ?>
                    <tr>
                        <td>
                            <strong><?= e((string) $event['title']) ?></strong>
                            <?php if (($event['description'] ?? null) !== null && $event['description'] !== '') : ?>
                                <p class="muted"><?= e((string) $event['description']) ?></p>
                            <?php endif; ?>
                        </td>
                        <td><?= e((string) $event['type_label']) ?></td>
                        <td>
                            <?= e(date('d/m/Y H:i', strtotime((string) $event['starts_at']))) ?><br>
                            <span class="muted">→ <?= e(date('d/m/Y H:i', strtotime((string) $event['ends_at']))) ?></span>
                        </td>
                        <td>
                            <?php
                            $prizes = [];
                            if (($event['prize_first'] ?? null) !== null) {
                                $prizes[] = '1er : ' . number_format((float) $event['prize_first'], 0, ',', ' ') . ' pts';
                            }
                            if (($event['prize_second'] ?? null) !== null) {
                                $prizes[] = '2e : ' . number_format((float) $event['prize_second'], 0, ',', ' ') . ' pts';
                            }
                            if (($event['prize_third'] ?? null) !== null) {
                                $prizes[] = '3e : ' . number_format((float) $event['prize_third'], 0, ',', ' ') . ' pts';
                            }
                            ?>
                            <?php if ($prizes !== []) : ?>
                                <?= e(implode('<br>', $prizes)) ?>
                            <?php else : ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge <?= match ($event['state']) {
                                'running' => 'badge--success',
                                'upcoming' => 'badge--info',
                                'finished' => 'badge--neutral',
                                'cancelled' => 'badge--danger',
                                default => 'badge--neutral',
                            } ?>">
                                <?= e((string) $event['state_label']) ?>
                            </span>
                        </td>
                        <td class="table__actions">
                            <?php if ($event['state'] !== 'cancelled' && $event['state'] !== 'finished') : ?>
                                <a class="button button--ghost button--small" href="/moderation/evenements/<?= (int) $event['id'] ?>/modifier">Modifier</a>
                            <?php endif; ?>
                            <?php if ($event['state'] === 'running' || $event['state'] === 'passed') : ?>
                                <form method="post" action="/moderation/evenements/<?= (int) $event['id'] ?>/cloturer"
                                      data-confirm="Clôturer ce concours ? Les prix seront versés automatiquement.">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit">Clôturer</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($event['state'] !== 'cancelled' && $event['state'] !== 'finished') : ?>
                                <form method="post" action="/moderation/evenements/<?= (int) $event['id'] ?>/annuler"
                                      data-confirm="Annuler ce concours ? Aucun prix ne sera versé.">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit">Annuler</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($event['state'] === 'cancelled' || $event['state'] === 'upcoming') : ?>
                                <form method="post" action="/moderation/evenements/<?= (int) $event['id'] ?>/supprimer"
                                      data-confirm="Supprimer définitivement cet événement ?">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--danger button--small" type="submit">Supprimer</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php $view->stop(); ?>
