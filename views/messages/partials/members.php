<?php

declare(strict_types=1);

/**
 * Panneau de gestion des participants.
 *
 * Tout membre peut inviter — une conversation privée n'est pas un espace
 * administré. Seul le propriétaire retire quelqu'un ou renomme le groupe,
 * sans quoi n'importe qui pourrait vider le groupe d'un autre.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $conversation
 * @var array<int, array<string, mixed>> $members
 * @var bool $isOwner
 * @var bool $isGroup
 * @var int $currentUserId
 * @var string $csrfToken
 */

$conversationId = (int) $conversation['id'];
$full = count($members) >= AtlasTorrent\Services\Messages\ConversationMembershipService::MAX_MEMBERS;
?>
<section class="members dropdown-host" data-component="dropdown">
    <button class="members__trigger" type="button" aria-haspopup="menu" aria-expanded="false" data-dropdown-trigger>
        <?= $view->include('components.icon', ['name' => 'users', 'class' => 'button__icon']) ?>
        <?= e(count($members)) ?> participant<?= count($members) > 1 ? 's' : '' ?>
        <span class="account__caret" aria-hidden="true"></span>
    </button>

    <div class="dropdown dropdown--wide" role="menu" data-dropdown-panel hidden>
        <div class="dropdown__header">
            <strong>Participants</strong>
        </div>

        <ul class="members__list">
            <?php foreach ($members as $member) : ?>
                <?php $isSelf = (int) $member['user_id'] === $currentUserId; ?>
                <li class="members__item">
                    <?= $view->include('components.avatar', [
                        'username' => (string) $member['username'],
                        'path' => $member['avatar_path'] !== null ? (string) $member['avatar_path'] : null,
                    ]) ?>

                    <span class="members__name">
                        <?= member_link((string) $member['username']) ?><?= $isSelf ? ' (vous)' : '' ?>
                        <?php if ((string) $member['role'] === 'owner') : ?>
                            <?= $view->include('components.badge', ['label' => 'Gestionnaire', 'tone' => 'warning']) ?>
                        <?php endif; ?>
                    </span>

                    <?php if ($isOwner && !$isSelf) : ?>
                        <span class="members__actions">
                            <form method="post"
                                  action="/messages/<?= e($conversationId) ?>/transfert/<?= e($member['user_id']) ?>"
                                  data-confirm="Confier la gestion du groupe à <?= e($member['username']) ?> ?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="post__tool" type="submit" title="Confier la gestion">
                                    <?= $view->include('components.icon', ['name' => 'crown', 'class' => 'button__icon']) ?>
                                </button>
                            </form>

                            <form method="post"
                                  action="/messages/<?= e($conversationId) ?>/membres/<?= e($member['user_id']) ?>/retirer"
                                  data-confirm="Retirer <?= e($member['username']) ?> de la conversation ?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="post__tool post__tool--danger" type="submit" title="Retirer">
                                    <?= $view->include('components.icon', ['name' => 'user-minus', 'class' => 'button__icon']) ?>
                                </button>
                            </form>
                        </span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="dropdown__separator" role="separator"></div>

        <?php if ($full) : ?>
            <p class="members__notice">
                Ce groupe a atteint sa limite de
                <?= e(AtlasTorrent\Services\Messages\ConversationMembershipService::MAX_MEMBERS) ?> participants.
            </p>
        <?php else : ?>
            <form class="members__add" method="post" action="/messages/<?= e($conversationId) ?>/membres">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <label class="sr-only" for="ajout-membre">Pseudo à ajouter</label>
                <input class="field__input" id="ajout-membre" type="text" name="username"
                       placeholder="Ajouter un membre…" maxlength="32" autocomplete="off" required>
                <button class="button button--primary button--small" type="submit">Ajouter</button>
            </form>

            <?php if (!$isGroup) : ?>
                <p class="members__notice">
                    Ajouter quelqu'un transformera cet échange en groupe.
                </p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
