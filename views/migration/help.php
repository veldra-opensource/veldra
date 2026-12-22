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
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <h1 class="page__title">Suivi de migration</h1>
</header>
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
