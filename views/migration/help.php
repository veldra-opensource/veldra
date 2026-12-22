<?php

declare(strict_types=1);

/**
 * Suivi de la reprise des fiches d'un membre, pour l'aidant désigné.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var int $member
 * @var int $total
 * @var int $remaining
 * @var int $failed
 * @var array<int, array{title: string, state: string, missing: array<int, string>}> $pendingSheets
 * @var int $pendingTotal
 * @var string $csrfToken
 */

$states = [
    'ready' => ['Prête', 'badge--success'],
    'todo' => ['À compléter', 'badge--warning'],
    'file' => ['Fichier à vérifier', 'badge--warning'],
    'exists' => ['Déjà en ligne', 'badge--neutral'],
];

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <h1 class="page__title">Suivi de migration</h1>
</header>
<section class="card">
    <h2 class="settings__section">Fiches en attente (<?= e((string) $pendingTotal) ?>)</h2>
    <?php if ($pendingSheets === []) : ?>
        <p class="settings__note">Aucune fiche en attente dans le registre.</p>
    <?php else : ?>
        <ul class="settings__breakdown">
            <?php foreach ($pendingSheets as $sheet) : ?>
                <?php [$label, $tone] = $states[$sheet['state']] ?? $states['todo']; ?>
                <li>
                    <span><?= e($sheet['title'] !== '' ? $sheet['title'] : 'Sans titre') ?></span>
                    <span>
                        <span class="badge <?= e($tone) ?>"><?= e($label) ?></span>
                        <?php if ($sheet['missing'] !== []) : ?>
                            <?= e(implode(', ', $sheet['missing'])) ?>
                        <?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($pendingTotal > count($pendingSheets)) : ?>
            <p class="settings__note">
                Les <?= e((string) count($pendingSheets)) ?> premières fiches sont détaillées
                sur <?= e((string) $pendingTotal) ?>.
            </p>
        <?php endif; ?>
    <?php endif; ?>
</section>
<section class="card">
    <dl>
        <dt>Fiches dans le lot</dt><dd><?= e((string) $total) ?></dd>
        <dt>Fiches restantes</dt><dd><?= e((string) $remaining) ?></dd>
        <dt>Fiches en erreur</dt><dd><?= e((string) $failed) ?></dd>
    </dl>
    <?php if ($remaining === 0 && $failed > 0): ?>
        <form method="post" action="/migration/suivi/<?= e((string) $member) ?>/reessayer">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button type="submit" class="button button--primary">Remettre les échecs en file</button>
        </form>
        <p>Le membre devra ouvrir sa page de reprise pour traiter les fiches.</p>
    <?php endif; ?>
</section>
<?php $view->stop(); ?>
