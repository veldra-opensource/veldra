<?php

declare(strict_types=1);

/**
 * Lecture d'une actualité (annonce officielle).
 *
 * C'est la page de destination des notifications d'annonce : un membre clique
 * sur la cloche et atterrit sur le post lui-même.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $announcement
 */

$view->extend('layouts.app');
$view->start('content');
?>
<article class="card announcement announcement--detail">
    <header class="announcement__head">
        <h1 class="announcement__title"><?= e($announcement['title']) ?></h1>
        <p class="announcement__meta">
            par <?= member_link((string) $announcement['author_name']) ?>
            · <?= e(relative_time((string) $announcement['created_at'])) ?>
        </p>
    </header>

    <div class="markdown"><?= $announcement['content_rendered'] ?></div>
</article>

<p class="announcement__back">
    <a class="button button--ghost" href="/">Retour à l'accueil</a>
</p>
<?php $view->stop(); ?>
