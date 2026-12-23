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
 * @var array<int, array{title: string, state: string, missing: array<int, string>, details: array<int, array{group: string, values: string}>, notes: array<int, string>}> $pendingSheets
 * @var int $pendingTotal
 * @var int $pendingMatching
 * @var int $page
 * @var int $pages
 * @var bool $onlyTodo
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
    <p class="settings__note">
        <?php if ($onlyTodo) : ?>
            <a href="/migration/suivi/<?= e((string) $member) ?>">Toutes les fiches</a>
            · À compléter ou à vérifier seulement (<?= e((string) $pendingMatching) ?>)
        <?php else : ?>
            Toutes les fiches ·
            <a href="/migration/suivi/<?= e((string) $member) ?>?filtre=completer">À compléter ou à vérifier seulement</a>
        <?php endif; ?>
    </p>
    <?php if ($pendingSheets === []) : ?>
        <p class="settings__note"><?= $onlyTodo ? 'Aucune fiche à compléter ni à vérifier.' : 'Aucune fiche en attente dans le registre.' ?></p>
    <?php else : ?>
        <ul class="settings__breakdown settings__sheets">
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
                    <?php if ($sheet['details'] !== [] || $sheet['notes'] !== []) : ?>
                        <details class="settings__sheet-details">
                            <summary>Détail de la fiche proposée</summary>
                            <?php foreach ($sheet['details'] as $detail) : ?>
                                <p><strong><?= e($detail['group']) ?></strong> : <?= e($detail['values']) ?></p>
                            <?php endforeach; ?>
                            <?php foreach ($sheet['notes'] as $note) : ?>
                                <p><em><?= e($note) ?></em></p>
                            <?php endforeach; ?>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?= $view->include('components.pagination', [
            'url' => '/migration/suivi/' . $member,
            'page' => $page,
            'pages' => $pages,
            'query' => $onlyTodo ? ['filtre' => 'completer'] : [],
        ]) ?>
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
