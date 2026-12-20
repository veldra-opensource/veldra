<?php

declare(strict_types=1);

/**
 * Historique Hit & Run d'un membre, réservé à la modération.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $user
 * @var array{items: array<int, array<string, mixed>>, stats: array<string, int>, total: int} $hrHistory
 */

$statuts = [
    'pending' => ['En cours', 'info'],
    'cleared' => ['Rempli', 'success'],
    'expired' => ['Infraction', 'danger'],
    'waived' => ['Levé', 'neutral'],
    'cancelled' => ['Annulé', 'neutral'],
];
$stats = $hrHistory['stats'];
?>
<section class="card">
    <header class="card__header"><h2 class="card__title">Hit &amp; Run</h2></header>

    <?php if ($hrHistory['total'] === 0) : ?>
        <p class="empty__text">Aucun Hit &amp; Run pour ce membre.</p>
    <?php else : ?>
        <p class="profile__list-meta">
            <?= e((string) $stats['expired']) ?> infraction(s)
            · <?= e((string) $stats['pending']) ?> en cours
            · <?= e((string) $stats['cleared']) ?> rempli(s)
            · <?= e((string) $stats['waived']) ?> levé(s)
        </p>

        <ul class="profile__list">
            <?php foreach ($hrHistory['items'] as $hr) : ?>
                <?php
                [$label, $tone] = $statuts[$hr['status']] ?? ['Inconnu', 'neutral'];
                $niveau = (int) ($hr['sanction_level'] ?? 0);
                ?>
                <li class="profile__list-item">
                    <a class="profile__list-title" href="/torrents/<?= (int) $hr['torrent_id'] ?>">
                        <?= e($hr['torrent_title']) ?>
                    </a>
                    <span class="profile__list-meta">
                        <?= $view->include('components.badge', ['label' => $label, 'tone' => $tone]) ?>
                        <?php if ($niveau > 0) : ?>
                            <?= $view->include('components.badge', [
                                'label' => (string) $hr['sanction_label'],
                                'tone' => $niveau >= 4 ? 'danger' : ($niveau >= 2 ? 'warning' : 'neutral'),
                            ]) ?>
                        <?php endif; ?>
                        · échéance <?= e(date('d/m/Y H:i', (int) strtotime((string) $hr['deadline_at']))) ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <a class="button button--ghost button--small" href="/moderation/hit-and-run?statut=tous&amp;membre=<?= e(rawurlencode($user->username)) ?>">
        Voir le détail et le seed
    </a>
</section>
