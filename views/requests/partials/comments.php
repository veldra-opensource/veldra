<?php

declare(strict_types=1);

/**
 * Commentaires d'une demande de contenu.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $item
 * @var array<int, array<string, mixed>> $comments
 * @var int $currentUserId
 * @var bool $isStaff
 * @var string $csrfToken
 */
?>
<section class="card request-comments" id="commentaires">
    <h2 class="request-sheet__heading">Commentaires (<?= e((string) count($comments)) ?>)</h2>

    <form class="request-comments__form" method="post" action="/demandes/<?= e($item['id']) ?>/commentaires">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label class="sr-only" for="champ-comment">Votre commentaire</label>
        <textarea class="field__input" id="champ-comment" name="content" rows="3" maxlength="2000" required
                  placeholder="Une précision, une source, une version disponible…"></textarea>
        <button class="button button--primary button--small" type="submit">Commenter</button>
    </form>

    <?php if ($comments === []) : ?>
        <p class="request__meta">Aucun commentaire pour le moment.</p>
    <?php endif; ?>

    <?php foreach ($comments as $comment) : ?>
        <article class="request-comment">
            <header class="request-comment__header">
                <strong><?= member_link((string) $comment['username']) ?></strong>
                <span class="request__meta"><?= e(relative_time($comment['created_at'])) ?></span>
                <?php if ($isStaff || (int) $comment['user_id'] === $currentUserId) : ?>
                    <form method="post" data-confirm="Supprimer ce commentaire ?"
                          action="/demandes/<?= e($item['id']) ?>/commentaires/<?= e($comment['id']) ?>/supprimer">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button--ghost button--small" type="submit">Supprimer</button>
                    </form>
                <?php endif; ?>
            </header>
            <p class="request-comment__body"><?= nl2br(e($comment['content'])) ?></p>
        </article>
    <?php endforeach; ?>
</section>
