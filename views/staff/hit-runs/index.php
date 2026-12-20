<?php

declare(strict_types=1);

/**
 * Hit & Run vu du staff.
 *
 * La vue par défaut liste les INFRACTIONS : les membres qui n'ont pas seedé
 * dans les délais et la sanction appliquée automatiquement (ANTI_ABUSE.md) —
 * rappel, avertissement, avertissement sévère, restriction. La levée (waive)
 * reste possible : elle sort la ligne du passif du membre (réhabilitation).
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{items: array<int, array<string, mixed>>, total: int, pages: int} $data
 * @var string $statut
 * @var string $membre
 * @var list<string> $statuts
 * @var int $page
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$items = $data['items'];

$labels = [
    'pending' => ['En cours', 'info'],
    'cleared' => ['Rempli', 'success'],
    'expired' => ['Infraction', 'danger'],
    'waived' => ['Levé', 'neutral'],
    'cancelled' => ['Annulé', 'neutral'],
];

// Une obligation en cours se lit d'après le seed relevé en direct par le
// tracker : en seed, ou en attente de seed. Tracker muet : « En cours ».
$seedLabels = [
    'seeding' => ['En seed', 'success'],
    'waiting' => ['En attente de seed', 'warning'],
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Hit &amp; Run</h1>
        <p class="page__subtitle"><?= e($data['total']) ?> infraction(s) au total. La sanction appliquée est visible sur chaque ligne ; lever une dette la retire du passif du membre.</p>
    </div>
</header>

<?php $filtreMembre = $membre === '' ? '' : '&membre=' . rawurlencode($membre); ?>
<form class="torrent-filters" method="get" action="/moderation/hit-and-run" role="search">
    <input type="hidden" name="statut" value="<?= e($statut) ?>">
    <label class="sr-only" for="hr-membre">Filtrer par membre</label>
    <input class="field__input torrent-filters__input" type="search" id="hr-membre" name="membre"
           value="<?= e($membre) ?>" maxlength="32" placeholder="Pseudo du membre…">
    <button class="button button--primary" type="submit">Filtrer</button>
    <?php if ($membre !== '') : ?>
        <a class="button button--ghost" href="/moderation/hit-and-run?statut=<?= e($statut) ?>">Tous les membres</a>
    <?php endif; ?>
</form>

<nav class="tabs" aria-label="Filtre par statut">
    <a class="tabs__link <?= $statut === 'tous' ? 'tabs__link--active' : '' ?>" href="/moderation/hit-and-run?statut=tous<?= e($filtreMembre) ?>">Tous</a>
    <?php foreach ($statuts as $s) : ?>
        <?php [$label] = $labels[$s] ?? [$s, 'neutral']; ?>
        <a class="tabs__link <?= $statut === $s ? 'tabs__link--active' : '' ?>" href="/moderation/hit-and-run?statut=<?= e($s) ?><?= e($filtreMembre) ?>">
            <?= e($label) ?>
        </a>
    <?php endforeach; ?>
</nav>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'check',
        'title' => 'Rien ici',
        'text' => 'Aucune obligation ne correspond à ce filtre.',
    ]) ?>
<?php else : ?>
    <section class="card">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Membre</th>
                        <th scope="col">Torrent</th>
                        <th scope="col">Seed requis</th>
                        <th scope="col">Seed restant</th>
                        <th scope="col">Échéance</th>
                        <th scope="col">Sanction</th>
                        <th scope="col">Statut</th>
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item) : ?>
                        <?php
                        [$label, $tone] = $labels[$item['status']] ?? ['Inconnu', 'neutral'];
                        $seedState = (string) ($item['seed_state'] ?? '');
                        [$label, $tone] = $seedLabels[$seedState] ?? [$label, $tone];
                        $reste = $item['seedtime_remaining_seconds'] ?? null;
                        $sanctionLevel = (int) ($item['sanction_level'] ?? 0);
                        $sanctionTone = $sanctionLevel >= 4 ? 'danger' : ($sanctionLevel >= 2 ? 'warning' : 'neutral');
                        ?>
                        <tr>
                            <td><?= e($item['user_name']) ?></td>
                            <td>
                                <a class="table__link" href="/torrents/<?= (int) $item['torrent_id'] ?>">
                                    <?= e($item['torrent_title']) ?>
                                </a>
                            </td>
                            <td><?= e(format_duration((int) $item['seedtime_required_seconds'])) ?></td>
                            <td>
                                <?php if ($item['status'] === 'expired') : ?>
                                    <?php $fait = $item['seedtime_done_seconds'] ?? null; ?>
                                    <?php if ($fait === null) : ?>
                                        <span class="table__muted">—</span>
                                    <?php else : ?>
                                        <span class="table__muted">seedé :</span> <?= e(format_duration((int) $fait)) ?>
                                    <?php endif; ?>
                                <?php elseif ($reste === null) : ?>
                                    <span class="table__muted">—</span>
                                <?php elseif ($seedState === 'seeding') : ?>
                                    <span data-seed-countdown="<?= (int) $reste ?>"><?= e(format_duration((int) $reste)) ?></span>
                                <?php else : ?>
                                    <?= e(format_duration((int) $reste)) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= e(date('d/m/Y H:i', (int) strtotime((string) $item['deadline_at']))) ?>
                                <?php if (($item['grace_extended_at'] ?? null) !== null) : ?>
                                    <span class="table__muted">(sursis accordé)</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($sanctionLevel > 0) : ?>
                                    <?= $view->include('components.badge', [
                                        'label' => (string) $item['sanction_label'],
                                        'tone' => $sanctionTone,
                                    ]) ?>
                                    <?php if (isset($item['sanctioned_at']) && $item['sanctioned_at'] !== null) : ?>
                                        <span class="table__muted"><?= e(date('d/m/Y', (int) strtotime((string) $item['sanctioned_at']))) ?></span>
                                    <?php endif; ?>
                                <?php else : ?>
                                    <span class="table__muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $view->include('components.badge', ['label' => $label, 'tone' => $tone]) ?></td>
                            <td class="table__actions">
                                <?php if (in_array($item['status'], ['pending', 'expired'], true)) : ?>
                                    <form method="post" action="/moderation/hit-and-run/<?= (int) $item['id'] ?>/lever">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <button class="button button--small button--subtle" type="submit">Lever</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?= $view->include('components.pagination', [
        'page' => $page,
        'pages' => $data['pages'],
        'url' => '/moderation/hit-and-run',
        'query' => $membre === '' ? ['statut' => $statut] : ['statut' => $statut, 'membre' => $membre],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
<?php $view->start('scripts'); ?>
<script src="/assets/js/hit-and-run-staff.js" defer></script>
<?php $view->stop(); ?>
