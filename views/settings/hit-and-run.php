<?php

declare(strict_types=1);

/**
 * Hit & Run du membre, dans ses réglages.
 *
 * La page montre d'abord les INFRACTIONS : les téléchargements privés dont le
 * seed exigé n'a pas été atteint avant l'échéance, et la sanction appliquée
 * automatiquement (ANTI_ABUSE.md) : rappel, avertissement, avertissement
 * sévère, puis restriction du compte.
 *
 * Le seed réel est mesuré par le tracker — supprimer le torrent avant
 * l'échéance se traduit par un seed qui n'avance plus. L'historique complet
 * (onglet « Historique ») conserve les lignes remplies et en cours.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{items: array<int, array<string, mixed>>, stats: array<string, int>, total: int, pages: int} $data
 * @var int $page
 * @var string $scope
 * @var int $requiredHours
 * @var int $graceDays
 * @var int $restrictionLevel
 * @var array<int, int> $restrictionSteps
 * @var int $decayDays
 * @var array<int, string> $restrictionLevels
 * @var array<int, string> $restrictionDetails
 * @var array{staff: bool, pending: bool, next_at: ?int, next_level: ?int, normal_at: ?int} $schedule
 */

$view->extend('layouts.app');
$view->start('content');

$items = $data['items'];
$stats = $data['stats'];

$labels = [
    'pending' => ['En cours', 'info'],
    'cleared' => ['Rempli', 'success'],
    'expired' => ['Infraction', 'danger'],
    'waived' => ['Levé', 'neutral'],
    'cancelled' => ['Annulé', 'neutral'],
];

ob_start();
?>
<section class="rewards-stats">
    <?= $view->include('components.stat-card', [
        'icon' => 'close',
        'label' => 'Infractions',
        'value' => (string) $stats['expired'],
        'hint' => 'seed non atteint avant l\'échéance, sanction appliquée',
    ]) ?>
    <?= $view->include('components.stat-card', [
        'icon' => 'shield',
        'label' => 'Restriction',
        'value' => $restrictionLevel > 0 ? 'Niveau ' . $restrictionLevel : 'Aucune',
        'hint' => 'posée automatiquement après plusieurs infractions',
        'tone' => $restrictionLevel > 0 ? 'danger' : 'neutral',
    ]) ?>
</section>

<section class="card hnr-tiers">
    <h3 class="settings__section">Les paliers</h3>
    <div class="hnr-tiers__grid">
        <div>
            <p class="hnr-tiers__title">Sanction selon le nombre d'infractions</p>
            <ol class="hnr-tiers__list">
                <li><strong>1re</strong> infraction : rappel</li>
                <li><strong>2e</strong> : avertissement</li>
                <li><strong>3e</strong> : avertissement sévère</li>
                <?php foreach ($restrictionSteps as $seuil => $palier) : ?>
                    <li>
                        <strong><?= e($seuil) ?>e</strong> : restriction niveau <?= e($palier) ?>
                        (<?= e($restrictionLevels[$palier] ?? '') ?>)
                        <?php if ($palier >= 3) : ?>
                            <span class="badge badge--danger">Téléchargement bloqué</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="hnr-tiers__note">Chaque infraction est oubliée <?= e($decayDays) ?> jours après son échéance : le niveau redescend alors tout seul. Les infractions plus récentes, elles, restent comptées.</p>
        </div>
        <div>
            <p class="hnr-tiers__title">Niveaux de restriction</p>
            <ul class="hnr-tiers__list hnr-tiers__levels">
                <?php foreach ($restrictionLevels as $niveau => $libelle) : ?>
                    <li class="<?= $niveau === $restrictionLevel ? 'hnr-tiers__current' : '' ?>">
                        <span class="hnr-tip" tabindex="0" aria-describedby="hnr-tip-<?= e($niveau) ?>">
                            <strong><?= e($niveau) ?></strong> · <?= e($libelle) ?>
                            <span class="hnr-tip__icon" aria-hidden="true">?</span>
                            <span class="hnr-tip__bubble" role="tooltip" id="hnr-tip-<?= e($niveau) ?>"><?= e($restrictionDetails[$niveau] ?? '') ?></span>
                        </span>
                        <?php if ($niveau >= 3) : ?>
                            <span class="badge badge--danger">Téléchargement bloqué</span>
                        <?php elseif ($niveau === $restrictionLevel) : ?>
                            <span class="badge badge--info">Votre niveau</span>
                        <?php endif; ?>
                        <?php if ($niveau === $restrictionLevel && $niveau > 0) : ?>
                            <span class="hnr-tiers__decay">
                                <?php if ($schedule['staff']) : ?>
                                    Posée par le staff : elle ne redescend pas seule.
                                <?php elseif ($schedule['pending']) : ?>
                                    Vos infractions ont expiré : retour au niveau inférieur dans l'heure.
                                <?php else : ?>
                                    <?php $jours = static fn (?int $t): string => $t === null ? '—' : (string) max(1, (int) ceil(($t - time()) / 86400)); ?>
                                    <?php if ($schedule['next_at'] !== null && $schedule['next_level'] > 0) : ?>
                                        Niveau <?= e($schedule['next_level']) ?> dans <?= e($jours($schedule['next_at'])) ?> j ·
                                    <?php endif; ?>
                                    Retour à la normale dans <?= e($jours($schedule['normal_at'])) ?> j
                                    <span class="hnr-tiers__decay-note">sans nouvelle infraction</span>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="hnr-tiers__note">
                Le niveau 3 et plus bloque le téléchargement. Au-delà de
                <?= e(array_key_last($restrictionSteps)) ?> infractions, le compte reste bloqué ;
                seul le staff peut aller plus loin ou lever la restriction.
            </p>
        </div>
    </div>
</section>

<nav class="tabs" aria-label="Vue Hit & Run">
    <a class="tabs__link <?= $scope === 'infractions' ? 'tabs__link--active' : '' ?>"
       href="/parametres/hit-and-run?scope=infractions">Infractions (<?= (int) $stats['expired'] ?>)</a>
    <a class="tabs__link <?= $scope === 'all' ? 'tabs__link--active' : '' ?>"
       href="/parametres/hit-and-run?scope=all">Historique</a>
</nav>

<?php if ($items === []) : ?>
    <?php if ($scope === 'infractions') : ?>
        <?= $view->include('components.empty', [
            'icon' => 'check',
            'title' => 'Aucune infraction',
            'text' => 'Tous vos téléchargements privés ont été seedés dans les délais. Continuez ainsi.',
        ]) ?>
    <?php else : ?>
        <?= $view->include('components.empty', [
            'icon' => 'clock',
            'title' => 'Aucun Hit &amp; Run',
            'text' => 'Vos téléchargements privés n\'ont pas encore généré d\'obligation — c\'est le moment idéal pour seed.',
        ]) ?>
    <?php endif; ?>
<?php else : ?>
    <section class="card">
        <div class="table hnr-table">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Torrent</th>
                        <th scope="col">Seed exigé</th>
                        <?php if ($scope === 'all') : ?>
                            <th scope="col">Seed actuel</th>
                        <?php endif; ?>
                        <th scope="col">Échéance</th>
                        <th scope="col">Sanction</th>
                        <th scope="col">Statut</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item) : ?>
                        <?php
                        $seedCurrent = $item['seedtime_current_seconds'] ?? null;
                        $seedRequired = (int) $item['seedtime_required_seconds'];
                        $pct = $seedCurrent !== null && $seedRequired > 0
                            ? (int) min(100, ($seedCurrent / $seedRequired) * 100)
                            : null;
                        $sanctionLevel = (int) ($item['sanction_level'] ?? 0);
                        $sanctionedAt = isset($item['sanctioned_at']) && $item['sanctioned_at'] !== null
                            ? (string) $item['sanctioned_at']
                            : null;
                        $sanctionTone = $sanctionLevel >= 4 ? 'danger' : ($sanctionLevel >= 2 ? 'warning' : 'neutral');
                        [$label, $tone] = $labels[$item['status']] ?? ['Inconnu', 'neutral'];
                        $enCours = $item['status'] === 'pending';
                        $resteSeed = $enCours ? max(0, $seedRequired - (int) ($seedCurrent ?? 0)) : 0;
                        $resteDelai = $enCours ? (int) strtotime((string) $item['deadline_at']) - time() : 0;
                        $attente = $enCours && (bool) ($item['awaiting_download'] ?? false);
                        $echue = $enCours && !$attente && $resteDelai <= 0;
                        if ($attente) {
                            $label = 'En attente';
                            $tone = 'neutral';
                        }
                        ?>
                        <tr>
                            <td>
                                <a class="table__link" href="/torrents/<?= (int) $item['torrent_id'] ?>">
                                    <?= e($item['torrent_title']) ?>
                                </a>
                                <span class="table__muted"><?= e(format_bytes((int) $item['torrent_size'])) ?></span>
                            </td>
                            <td><?= e(format_duration($seedRequired)) ?></td>
                            <?php if ($scope === 'all') : ?>
                                <td>
                                    <?php if ($seedCurrent === null) : ?>
                                        <span class="table__muted">—</span>
                                    <?php else : ?>
                                        <?= e(format_duration((int) $seedCurrent)) ?>
                                        <?php if ($pct !== null) : ?>
                                            <span class="table__muted">(<?= e($pct) ?> %)</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($attente) : ?>
                                        <span class="hnr-table__remaining">
                                            Rien téléchargé pour l'instant : l'obligation ne démarre qu'avec un vrai téléchargement
                                        </span>
                                    <?php elseif ($enCours && $echue) : ?>
                                        <?php /* L'évaluation ne tourne que toutes les quelques heures : tant qu'elle n'est pas passée, « Reste X de seed » et « Plus atteignable » seraient trompeurs. */ ?>
                                        <span class="hnr-table__remaining">
                                            Échéance dépassée : vérification au prochain passage automatique
                                        </span>
                                    <?php elseif ($enCours) : ?>
                                        <span class="hnr-table__remaining<?= $resteSeed === 0 ? ' hnr-table__remaining--done' : '' ?>">
                                            <?= $resteSeed === 0 ? 'Seed atteint' : 'Reste ' . e(format_duration($resteSeed)) . ' de seed' ?>
                                        </span>
                                        <?php if ($resteSeed > max(0, $resteDelai)) : ?>
                                            <span class="hnr-table__remaining hnr-table__remaining--late">
                                                Plus atteignable avant l'échéance
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <?= e(date('d/m/Y H:i', (int) strtotime((string) $item['deadline_at']))) ?>
                                <?php if ($enCours && $resteDelai > 0) : ?>
                                    <span class="hnr-table__remaining">
                                        <?= $resteDelai >= 86400
                                            ? 'Dans ' . e(intdiv($resteDelai, 86400)) . ' j ' . e(intdiv($resteDelai % 86400, 3600)) . ' h'
                                            : 'Dans ' . e(max(1, intdiv($resteDelai, 3600))) . ' h' ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($echue) : ?>
                                    <span class="hnr-table__remaining">Dépassée, en cours de vérification</span>
                                <?php endif; ?>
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
                                    <?php if ($sanctionedAt !== null) : ?>
                                        <span class="table__muted"><?= e(date('d/m/Y', (int) strtotime($sanctionedAt))) ?></span>
                                    <?php endif; ?>
                                <?php else : ?>
                                    <span class="table__muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $view->include('components.badge', ['label' => $label, 'tone' => $tone]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?= $view->include('components.pagination', [
        'page' => $page,
        'pages' => $data['pages'],
        'url' => '/parametres/hit-and-run',
        'query' => ['scope' => $scope],
    ]) ?>
<?php endif; ?>
<?php
echo $view->include('settings.partials.layout', [
    'heading' => 'Hit & Run',
    'intro' => sprintf(
        '%d h de seed sont exigées après chaque téléchargement privé, sous %d jours. Sans seed atteint à l\'échéance, une sanction est appliquée automatiquement : 1re fois : rappel · 2e : avertissement · 3e : avertissement sévère · ensuite : restriction du compte.',
        $requiredHours,
        $graceDays,
    ),
    'section' => 'hit-and-run',
    'body' => ob_get_clean(),
]);

$view->stop();
