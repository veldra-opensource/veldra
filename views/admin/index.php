<?php

declare(strict_types=1);

/**
 * Page d'accueil de l'administration.
 *
 * Chaque carte mène à un module. Le bandeau maintenance signale si le site
 * est hors ligne.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $modules
 * @var list<array{label: string, value: int, url: string, tone: string}> $alertes
 * @var bool $maintenance
 * @var bool $two_factor_fresh
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Administration</h1>
        <p class="page__subtitle">Gestion du site et de ses paramètres.</p>
    </div>
</header>

<?php if (!$two_factor_fresh) : ?>
    <div class="alert alert--warning" role="alert">
        Votre mot de passe doit être re-vérifié pour exercer les droits
        d'administration :
        <a href="/administration/verifier">confirmer maintenant</a>.
    </div>
<?php endif; ?>

<?php if ($maintenance) : ?>
    <div class="alert alert--warning" role="alert">
        Le mode maintenance est actif : le site est inaccessible au public.
    </div>
<?php endif; ?>

<?php // Ce qui attend une décision, avant le menu : sans ces chiffres, il
      // fallait ouvrir chaque module pour découvrir qu'il n'y avait rien à y
      // faire — ou l'inverse. ?>
<?php if ($alertes !== []) : ?>
    <div class="stats-grid">
        <?php foreach ($alertes as $alerte) : ?>
            <?= $view->include('components.stat-card', [
                'icon' => 'alert',
                'label' => $alerte['label'],
                'value' => number_format($alerte['value'], 0, ',', ' '),
                'tone' => $alerte['tone'],
                'hint' => $alerte['value'] === 0 ? 'rien en attente' : 'à traiter',
                'link' => $alerte['value'] > 0 ? $alerte['url'] : null,
            ]) ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($modules === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'lock',
        'title' => 'Aucun accès',
        'text' => 'Vous n\'avez pas de permission d\'administration.',
    ]) ?>
<?php else : ?>
    <div class="hub">
        <?php foreach ($modules as $module) : ?>
            <a class="card card--interactive hub__item" href="<?= e($module['url']) ?>"
               <?php if ($module['id'] === $active ?? '') : ?>aria-current="page"<?php endif; ?>>
                <div class="hub__icon">
                    <?= $view->include('components.icon', ['name' => $module['icon'], 'class' => 'hub__svg']) ?>
                </div>
                <div class="hub__body">
                    <h2 class="hub__title">
                        <?= e($module['label']) ?>
                        <?php if (($module['badge'] ?? null) !== null) : ?>
                            <span class="hub__badge"><?= e($module['badge']) ?></span>
                        <?php endif; ?>
                    </h2>
                    <p class="hub__desc"><?= e($module['description']) ?></p>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php $view->stop(); ?>
