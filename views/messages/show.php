<?php

declare(strict_types=1);

/**
 * Fil d'une conversation : réponse, messages (du plus récent au plus ancien), participants.
 *
 * Aucune action de suppression n'est proposée : un message se corrige. Quitter
 * la conversation ne supprime rien pour les autres membres.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $thread
 * @var int|null $editing Identifiant du message en cours de correction.
 * @var string $csrfToken
 * @var AtlasTorrent\Models\User|null $currentUser
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');

$conversation = $thread['conversation'];
$conversationId = (int) $conversation['id'];
$messages = $thread['items'];
$members = $thread['members'];
$isGroup = $thread['is_group'];
$isOwner = $thread['is_owner'];
$isArchived = $thread['is_archived'];
$currentUserId = (int) ($currentUser?->id ?? 0);

$others = array_values(array_filter(
    $members,
    static fn (array $m): bool => (int) $m['user_id'] !== $currentUserId,
));

$subject = trim((string) $conversation['subject']);
$title = $subject !== ''
    ? $subject
    : implode(', ', array_map(static fn (array $m): string => (string) $m['username'], $others));
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/messages">Messages</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current"><?= e($title !== '' ? $title : 'Conversation') ?></span>
</nav>

<header class="page__header page__header--wrap">
    <div class="conversation-head">
        <?php if ($isGroup) : ?>
            <span class="conversation-head__group" aria-hidden="true">
                <?= $view->include('components.icon', ['name' => 'users']) ?>
            </span>
        <?php else : ?>
            <?= $view->include('components.avatar', [
                'username' => (string) ($others[0]['username'] ?? '?'),
                'path' => ($others[0]['avatar_path'] ?? null) !== null ? (string) $others[0]['avatar_path'] : null,
                'size' => 'lg',
            ]) ?>
        <?php endif; ?>

        <div>
            <h1 class="page__title"><?= e($title !== '' ? $title : 'Conversation') ?></h1>
            <p class="page__subtitle">
                <?= $isGroup
                    ? e(count($members)) . ' participants'
                    : 'avec ' . e($others[0]['username'] ?? '—') ?>
            </p>
        </div>
    </div>

    <div class="topic-actions">
        <?= $view->include('messages.partials.members', [
            'conversation' => $conversation,
            'members' => $members,
            'isOwner' => $isOwner,
            'isGroup' => $isGroup,
            'currentUserId' => $currentUserId,
        ]) ?>

        <?php if ($isGroup && $isOwner) : ?>
            <details class="rename">
                <summary class="button button--ghost">Renommer</summary>
                <form class="rename__form" method="post" action="/messages/<?= e($conversationId) ?>/renommer">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label class="sr-only" for="nom-groupe">Nom du groupe</label>
                    <input class="field__input" id="nom-groupe" type="text" name="subject"
                           value="<?= e($subject) ?>" maxlength="190" placeholder="Nom du groupe">
                    <button class="button button--primary button--small" type="submit">Enregistrer</button>
                </form>
            </details>
        <?php endif; ?>

        <form method="post" action="/messages/<?= e($conversationId) ?>/<?= $isArchived ? 'desarchiver' : 'archiver' ?>">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button--ghost" type="submit"><?= $isArchived ? 'Restaurer' : 'Archiver' ?></button>
        </form>

        <?php if ($isGroup) : ?>
            <?php // On ne quitte que ce qu'on a rejoint : un échange à deux
                  // s'archive, il ne se quitte pas. ?>
            <form method="post" action="/messages/<?= e($conversationId) ?>/quitter"
                  data-confirm="Quitter ce groupe ? Les autres membres conserveront le fil.">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost button--danger" type="submit">Quitter le groupe</button>
            </form>
        <?php endif; ?>
    </div>
</header>

<?php // Le fil est à rebours : la réponse se place en haut, près des derniers
      // messages. « Répondre » ou « Citer » la déplace sous le message visé. ?>
<section class="reply pm-reply" id="repondre" data-reply-box>
    <h2 class="reply__title">Votre réponse</h2>

    <form method="post" action="/messages/<?= e($conversationId) ?>/repondre">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.editor', [
            'name' => 'content',
            'label' => 'Votre réponse',
            'hint' => 'Markdown accepté : **gras**, *italique*, ~~barré~~, `code`, liens et images.',
            'required' => true,
            'draftKey' => 'messages-reply-' . $conversationId,
            'previewUrl' => '/messages/preview',
            'uploadUrl' => '/messages/attachments/depot',
            'allowUpload' => $can('message.attach'),
        ]) ?>

        <div class="form-actions">
            <button class="button button--primary" type="submit">Envoyer</button>
            <button class="button button--ghost" type="button" data-reply-reset hidden>Remettre en haut</button>
        </div>
    </form>
</section>

<?php if ($messages === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'inbox',
        'title' => 'Aucun message',
        'text' => 'Cette conversation est vide.',
    ]) ?>
<?php else : ?>
    <div class="thread" role="list">
        <?php foreach ($messages as $message) : ?>
            <?php if ($message['is_system']) : ?>
                <p class="thread__system" id="message-<?= e($message['id']) ?>">
                    <?= e($message['content']) ?>
                    <span class="thread__system-time"><?= e(relative_time($message['created_at'])) ?></span>
                </p>
                <?php continue; ?>
            <?php endif; ?>

            <article class="pm<?= $message['is_own'] ? ' pm--own' : '' ?>" id="message-<?= e($message['id']) ?>">
                <aside class="pm__author">
                    <?= $view->include('components.avatar', [
                        'username' => (string) $message['sender_name'],
                        'path' => $message['sender_avatar'] !== null ? (string) $message['sender_avatar'] : null,
                        'size' => 'md',
                    ]) ?>
                </aside>

                <div class="pm__content">
                    <header class="pm__head">
                        <span class="pm__name"><a class="member-link" href="/profil/pseudo/<?= e(rawurlencode((string) $message['sender_name'])) ?>"><?= e($message['sender_name']) ?></a></span>
                        <span class="pm__date"><?= e(relative_time($message['created_at'])) ?></span>

                        <?php if ($message['is_edited']) : ?>
                            <span class="pm__edited" title="Modifié le <?= e($message['edited_at']) ?>">modifié</span>
                        <?php endif; ?>

                        <button type="button" class="post__tool" data-reply-here>Répondre</button>
                        <button type="button" class="post__tool" data-reply-here data-quote
                                data-quote-author="<?= e($message['sender_name']) ?>"
                                data-quote-source="<?= e($message['content']) ?>">Citer</button>

                        <?php if (!$message['is_own']) : ?>
                            <a class="post__tool"
                               href="/signaler?type=message&amp;id=<?= e($conversationId) ?>">Signaler</a>
                        <?php endif; ?>

                        <?php if ($message['can_edit'] && $editing !== (int) $message['id']) : ?>
                            <a class="post__tool" href="/messages/<?= e($conversationId) ?>?modifier=<?= e($message['id']) ?>#message-<?= e($message['id']) ?>">
                                Modifier
                            </a>
                        <?php endif; ?>
                    </header>

                    <?php if ($editing === (int) $message['id']) : ?>
                        <form class="pm__edit" method="post"
                              action="/messages/<?= e($conversationId) ?>/messages/<?= e($message['id']) ?>/modifier">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

                            <label class="sr-only" for="edition-<?= e($message['id']) ?>">Corriger le message</label>
                            <textarea class="field__input pm__edit-area" id="edition-<?= e($message['id']) ?>"
                                      name="content" rows="5" required><?= e($message['content']) ?></textarea>

                            <div class="form-actions">
                                <button class="button button--primary button--small" type="submit">Enregistrer</button>
                                <a class="button button--ghost button--small" href="/messages/<?= e($conversationId) ?>">Annuler</a>
                            </div>
                        </form>
                    <?php else : ?>
                        <div class="pm__body markdown"><?= $message['content_rendered'] ?></div>
                    <?php endif; ?>

                    <?php if ($message['is_own']) : ?>
                        <span class="pm__status<?= $message['is_read'] ? ' pm__status--read' : '' ?>">
                            <?= $view->include('components.icon', [
                                'name' => $message['is_read'] ? 'double-check' : 'check',
                                'class' => 'pm__status-icon',
                            ]) ?>
                            <?= $message['is_read']
                                ? ($message['read_at'] !== null ? 'Vu ' . e(relative_time($message['read_at'])) : 'Vu')
                                : 'Envoyé' ?>
                        </span>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/messages/' . $conversationId,
        'page' => $thread['page'],
        'pages' => $thread['pages'],
    ]) ?>
<?php endif; ?>

<?php $view->stop(); ?>
