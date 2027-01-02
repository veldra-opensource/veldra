<?php

declare(strict_types=1);

/**
 * Carte générique.
 *
 * Enveloppe visuelle commune à tous les blocs. Le contenu arrive déjà rendu
 * dans $body : la carte ne connaît rien de ce qu'elle affiche.
 *
 * @var string $body Fragment HTML déjà échappé par l'appelant.
 * @var string|null $title
 * @var string|null $action Fragment HTML déjà échappé par l'appelant (jamais une saisie membre).
 * @var string|null $modifier
 * @var string|null $class
 */

$title ??= null;
$action ??= null;
$modifier ??= null;
$class ??= null;
?>
<section class="card<?= $modifier !== null ? ' card--' . e($modifier) : '' ?><?= $class !== null ? ' ' . e($class) : '' ?>">
    <?php if ($title !== null || $action !== null) : ?>
        <header class="card__header">
            <?php if ($title !== null) : ?>
                <h2 class="card__title"><?= e($title) ?></h2>
            <?php endif; ?>
            <?= $action ?? '' ?>
        </header>
    <?php endif; ?>

    <div class="card__body"><?= $body ?></div>
</section>
