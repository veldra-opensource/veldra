<?php

declare(strict_types=1);

/**
 * Journal des décisions du staff.
 *
 * Tableau en lecture seule : la traçabilité ne se corrige pas et ne se
 * supprime pas. Les filtres restent dans l'URL pour partager une lecture ;
 * l'export CSV reprend les filtres courants.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $data
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$filters = $data['filters'];
$query = [
    'staff' => $filters['staff_id'] === null ? '' : (string) $filters['staff_id'],
    'action' => $filters['action'] ?? '',
    'cible' => $filters['cible'] ?? '',
];
$exportUrl = '/moderation/journal/export?' . http_build_query(array_filter($query, static fn ($v) => $v !== ''));
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Journal de modération</h1>
        <p class="page__subtitle">
            <?= e((string) $data['total']) ?> décision<?= (int) $data['total'] > 1 ? 's' : '' ?> enregistrée<?= (int) $data['total'] > 1 ? 's' : '' ?>.
        </p>
    </div>
    <div class="form__actions">
        <a class="button button--ghost button--small" href="<?= e($exportUrl) ?>">
            Exporter en CSV
        </a>
    </div>
</header>

<form class="card form" method="get" action="/moderation/journal">
    <div class="admin-dossier">
        <div class="field">
            <label class="field__label" for="filtre-staff">Auteur</label>
            <select class="field__input" id="filtre-staff" name="staff">
                <option value="">Tous les auteurs</option>
                <?php foreach ($filters['staffs'] as $staff) : ?>
                    <option value="<?= e($staff['id']) ?>"<?= (string) $filters['staff_id'] === (string) $staff['id'] ? ' selected' : '' ?>>
                        <?= e($staff['username']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label class="field__label" for="filtre-action">Action</label>
            <select class="field__input" id="filtre-action" name="action">
                <option value="">Toutes les actions</option>
                <?php foreach ($filters['actions'] as $action) : ?>
                    <option value="<?= e($action) ?>"<?= $filters['action'] === $action ? ' selected' : '' ?>>
                        <?= $view->include('partials.moderation-action', ['action' => $action]) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label class="field__label" for="filtre-cible">Cible</label>
            <input class="field__input" id="filtre-cible" type="text" name="cible"
                   value="<?= e($filters['cible'] ?? '') ?>" maxlength="40"
                   placeholder="user-42, torrent-7…">
            <p class="field__hint">Préfixe « user- », « torrent- »… suivi de l'identifiant.</p>
        </div>
    </div>

    <div class="form__actions">
        <button class="button button--primary button--small" type="submit">Filtrer</button>
        <a class="button button--ghost button--small" href="/moderation/journal">Réinitialiser</a>
    </div>
</form>

<?php if ($data['items'] === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'book',
        'title' => 'Aucune décision',
        'text' => 'Aucune entrée ne correspond à ces filtres.',
    ]) ?>
<?php else : ?>
    <div class="card table">
        <table>
            <thead>
            <tr>
                <th>Quand</th>
                <th>Qui</th>
                <th>Action</th>
                <th>Objet</th>
                <th>Détail</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($data['items'] as $entry) : ?>
                <tr>
                    <td><?= e(relative_time((string) $entry['created_at'])) ?></td>
                    <td>
                        <?php if ($entry['staff_name'] !== null && $filters['staff_id'] === null) : ?>
                            <a href="/moderation/journal?staff=<?= e((string) $entry['staff_id'] ?? '') ?>">
                                <?= e($entry['staff_name']) ?>
                            </a>
                        <?php else : ?>
                            <?= e(\AtlasTorrent\Support\ModerationActor::name($entry['staff_name'], (string) $entry['action'])) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= $view->include('partials.moderation-action', ['action' => $entry['action']]) ?></td>
                    <td>
                        <?php if ($entry['target_type'] === 'user' && $entry['target_id'] !== null) : ?>
                            <a href="/administration/utilisateurs/<?= e((string) $entry['target_id']) ?>">
                                <?= e($entry['target_type']) ?>#<?= e((string) $entry['target_id']) ?>
                            </a>
                        <?php elseif ($entry['target_type'] !== null) : ?>
                            <?= e($entry['target_type']) ?>#<?= e((string) ($entry['target_id'] ?? '')) ?>
                        <?php else : ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($entry['detail'] ?? '') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/journal',
        'page' => $data['page'],
        'pages' => $data['pages'],
        'query' => array_filter($query, static fn ($v) => $v !== ''),
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
