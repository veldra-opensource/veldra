<?php

declare(strict_types=1);

/**
 * Nouveau sujet.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $forum
 */

$view->extend('layouts.app');
$view->start('content');
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/forum">Forum</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <a class="breadcrumb__link" href="/forum/<?= e($forum['slug']) ?>"><?= e($forum['name']) ?></a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current">Nouveau sujet</span>
</nav>

<header class="page__header">
    <div>
        <h1 class="page__title">Nouveau sujet</h1>
        <p class="page__subtitle">Dans « <?= e($forum['name']) ?> ».</p>
    </div>
</header>

<form method="post" action="/forum/<?= e($forum['slug']) ?>/sujets">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

    <div class="form">
        <?= $view->include('components.field', [
            'name' => 'title',
            'label' => 'Titre',
            'type' => 'text',
            'hint' => 'Un titre clair et précis aide les autres membres à vous répondre.',
            'required' => true,
            'autofocus' => true,
        ]) ?>

        <?= $view->include('components.editor', [
            'name' => 'content',
            'label' => 'Message',
            'hint' => 'Markdown accepté : **gras**, *italique*, ~~barré~~, `code`, liens, @mention, images, vidéos, alignement, couleurs, tailles et spoiler (boutons de la barre d’outils).',
            'required' => true,
            'draftKey' => 'forum-create-' . $forum['id'],
        ]) ?>

        <div class="form-actions">
            <a class="button button--ghost" href="/forum/<?= e($forum['slug']) ?>">Annuler</a>
            <button class="button button--primary" type="submit">Publier le sujet</button>
        </div>
    </div>
</form>
<?php $view->stop(); ?>
