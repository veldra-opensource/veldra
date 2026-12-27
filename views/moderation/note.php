<?php

declare(strict_types=1);

/**
 * Lecture d'une note du staff — page dédiée pour les notes longues.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $note
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <p class="page__back">
            <a href="/moderation/chat">← Retour au chat</a>
        </p>
        <h1 class="page__title"><?= e((string) $note['title']) ?></h1>
        <p class="page__subtitle">
            Par <?= e((string) ($note['author_name'] ?? 'Inconnu')) ?>
            · créée le <?= e((string) $note['created_at']) ?>
            <?php if ($note['updated_at'] !== $note['created_at']) : ?>
                · modifiée le <?= e((string) $note['updated_at']) ?>
            <?php endif; ?>
        </p>
    </div>
    <form method="post" action="/moderation/notes/<?= e((string) $note['id']) ?>/supprimer"
          data-confirm="Supprimer cette note ?">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <button class="button button--danger button--small" type="submit">Supprimer</button>
    </form>
</header>

<section class="card staff-note staff-note--<?= e((string) $note['color']) ?> staff-note--full">
    <div class="markdown"><?= nl2br(e((string) $note['content'])) ?></div>
</section>
<?php $view->stop(); ?>
