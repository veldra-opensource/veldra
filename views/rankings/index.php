<?php

declare(strict_types=1);

/**
 * Classements communautaires.
 *
 * Un classement à la fois, sélectionné par onglets (segmented control). Chaque
 * panneau affiche un titre explicite, une explication de la métrique, puis un
 * tableau à colonnes (Rang, Membre, Valeur) — le top 3 est mis en couleur mais
 * reste dans le tableau : la cohérence prime sur le décor.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array{id: string, title: string, icon: string, rows: array<int, array<string, mixed>>}> $rankings
 */

$view->extend('layouts.app');
$view->start('content');

$valueFor = static function (string $rankingId, array $row): string {
    return match ($rankingId) {
        'seed' => format_duration((int) $row['seedtime_seconds']),
        'upload' => format_bytes((int) $row['uploaded'] + (int) ($row['credited_upload'] ?? 0)),
        'reputation' => number_format((int) $row['reputation'], 0, ',', ' ') . ' pts',
        'oldest' => short_date($row['created_at'] ?? null),
        'contributors' => e($row['uploads']) . ' torrent' . ((int) $row['uploads'] > 1 ? 's' : ''),
        default => '',
    };
};

$metricLabel = static fn (string $rankingId): string => match ($rankingId) {
    'seed' => 'Temps de seed',
    'upload' => 'Volume uploadé',
    'reputation' => 'Réputation',
    'oldest' => 'Inscrit le',
    'contributors' => 'Torrents publiés',
    default => '',
};

$metricHint = static fn (string $rankingId): string => match ($rankingId) {
    'seed' => 'Les membres qui partagent le plus longtemps.',
    'upload' => 'Les membres qui ont le plus envoyé de données.',
    'reputation' => 'Les membres les plus respectés de la communauté.',
    'oldest' => 'Les membres présents depuis le plus longtemps.',
    'contributors' => 'Les membres qui ont publié le plus de torrents.',
    default => '',
};

$rankClass = static fn (int $position): string => match (true) {
    $position === 0 => 'ranking-table__row--gold',
    $position === 1 => 'ranking-table__row--silver',
    $position === 2 => 'ranking-table__row--bronze',
    default => '',
};
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Classements</h1>
        <p class="page__subtitle">Les membres qui font vivre la communauté.</p>
    </div>
</header>

<div class="rankings" data-rankings>
    <nav class="rankings__tabs" data-rankings-tabs role="tablist" aria-label="Classements">
        <?php foreach ($rankings as $index => $ranking) : ?>
            <button class="rankings__tab" type="button" role="tab"
                    data-ranking-tab="<?= e($ranking['id']) ?>"
                    aria-selected="<?= $index === 0 ? 'true' : 'false' ?>"
                    aria-controls="panneau-<?= e($ranking['id']) ?>"
                    id="onglet-<?= e($ranking['id']) ?>">
                <?= $view->include('components.icon', ['name' => $ranking['icon'], 'class' => 'rankings__tab-icon']) ?>
                <span><?= e($ranking['title']) ?></span>
            </button>
        <?php endforeach; ?>
    </nav>

    <?php foreach ($rankings as $index => $ranking) : ?>
        <section class="ranking-panel" data-ranking-panel="<?= e($ranking['id']) ?>"
                 role="tabpanel" id="panneau-<?= e($ranking['id']) ?>"
                 aria-labelledby="onglet-<?= e($ranking['id']) ?>"
                 <?= $index === 0 ? '' : 'hidden' ?>>
            <div class="ranking-headline">
                <span class="ranking-headline__icon" aria-hidden="true">
                    <?= $view->include('components.icon', ['name' => $ranking['icon']]) ?>
                </span>
                <div>
                    <h2 class="ranking-headline__title"><?= e($ranking['title']) ?></h2>
                    <p class="ranking-headline__hint"><?= e($metricHint($ranking['id'])) ?></p>
                </div>
            </div>

            <?php if ($ranking['rows'] === []) : ?>
                <div class="card">
                    <p class="empty__text">Pas encore de données.</p>
                </div>
            <?php else : ?>
                <table class="ranking-table">
                    <thead>
                        <tr>
                            <th scope="col" class="ranking-table__th ranking-table__th--rank">Rang</th>
                            <th scope="col" class="ranking-table__th">Membre</th>
                            <th scope="col" class="ranking-table__th ranking-table__th--value"><?= e($metricLabel($ranking['id'])) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ranking['rows'] as $position => $row) : ?>
                            <tr class="ranking-table__row <?= $rankClass($position) ?>">
                                <td class="ranking-table__cell ranking-table__cell--rank">
                                    <span class="ranking-table__medal"><?= e((string) ($position + 1)) ?></span>
                                </td>
                                <td class="ranking-table__cell ranking-table__cell--member">
                                    <?= $view->include('components.avatar', [
                                        'username' => (string) $row['username'],
                                        'path' => $row['avatar_path'] !== null ? (string) $row['avatar_path'] : null,
                                    ]) ?>
                                    <span class="ranking-table__name"><?= member_link((string) $row['username']) ?></span>
                                </td>
                                <td class="ranking-table__cell ranking-table__cell--value">
                                    <?= $valueFor($ranking['id'], $row) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php $view->stop(); ?>
