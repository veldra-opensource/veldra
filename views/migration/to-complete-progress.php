<?php

declare(strict_types=1);

/**
 * Page « À compléter » : reprise des fiches cochées, lot par lot.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var int $queued
 * @var int $processed
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Reprise des fiches</h1>
        <p class="page__subtitle">
            Gardez cette page ouverte jusqu'à la fin : <?= e($queued) ?> fiche(s) à reprendre.
            Si elle se ferme, rouvrez-la : la reprise continue où elle s'est arrêtée.
        </p>
    </div>
</header>

<section class="migration card" data-migration-progress data-step-url="/migration/completer/etape">
    <?= $view->include('components.progress', [
        'percent' => (int) round(100 * $processed / max(1, $queued)),
        'label' => 'Fiches reprises',
        'value' => $processed . ' / ' . $queued,
    ]) ?>

    <ul class="migration__log" data-migration-log aria-live="polite"></ul>

    <p class="migration__error" data-migration-error hidden>
        La reprise s'est interrompue.
        <button class="button button--ghost button--small" type="button" data-migration-retry>Reprendre</button>
    </p>

    <form method="post" action="/migration/completer" data-migration-retry-failed hidden>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <button type="submit" class="button button--primary" name="retry_failed" value="1">Réessayer les fiches en erreur</button>
    </form>

    <a class="button button--primary button--block" href="/migration/completer" data-migration-finish hidden>Retour aux fiches à compléter</a>
</section>
<?php $view->stop(); ?>
