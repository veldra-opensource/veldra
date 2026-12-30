<?php

declare(strict_types=1);

/**
 * Modification d'un message.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $topic
 * @var array<string, mixed> $post
 */

$view->extend('layouts.app');
$view->start('content');
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/forum">Forum</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <a class="breadcrumb__link" href="/forum/<?= e($topic['forum_slug']) ?>"><?= e($topic['forum_name']) ?></a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <a class="breadcrumb__link" href="/forum/sujets/<?= e($topic['id']) ?>"><?= e($topic['title']) ?></a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current">Modifier</span>
</nav>

<header class="page__header">
    <div>
        <h1 class="page__title">Modifier le message</h1>
        <p class="page__subtitle">La modification est signalée aux autres membres.</p>
    </div>
</header>

<form method="post" action="/forum/sujets/<?= e($topic['id']) ?>/messages/<?= e($post['id']) ?>">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

    <div class="form">
        <?= $view->include('components.editor', [
            'name' => 'content',
            'label' => 'Message',
            'hint' => 'Markdown accepté : **gras**, *italique*, ~~barré~~, `code`, liens, @mention, images, vidéos, alignement, couleurs, tailles et spoiler (boutons de la barre d’outils).',
            'required' => true,
            'value' => (string) $post['content'],
        ]) ?>

        <div class="form-actions">
            <a class="button button--ghost" href="/forum/sujets/<?= e($topic['id']) ?>#post-<?= e($post['id']) ?>">Annuler</a>
            <button class="button button--primary" type="submit">Enregistrer</button>
        </div>
    </div>
</form>
<?php $view->stop(); ?>
