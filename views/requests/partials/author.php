<?php

declare(strict_types=1);

/**
 * Auteur d'une demande : « Anonyme » pour tous, sauf pour lui-même et le staff.
 *
 * @var array<string, mixed> $item
 * @var int $currentUserId
 * @var bool $isStaff
 */

$anonyme = (int) $item['anonymous'] === 1;
$soi = (int) $item['user_id'] === $currentUserId;
?>
<?php if (!$anonyme) : ?>
    par <strong><?= member_link((string) $item['requester_name']) ?></strong>
<?php elseif ($soi) : ?>
    par <strong>vous</strong> (anonyme)
<?php elseif ($isStaff) : ?>
    par <strong><?= e($item['requester_name']) ?></strong> (anonyme)
<?php else : ?>
    par <strong>Anonyme</strong>
<?php endif; ?>
