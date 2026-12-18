<?php

declare(strict_types=1);

/**
 * Avertissements émis par la modération.
 *
 * Deux vues sur une page : les avertissements en cours et l'historique. Le
 * formulaire d'émission demande le pseudo du membre, résolu ensuite par le
 * service — jamais un identifiant brut manipulé à la main.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $data
 * @var array<int, string> $levels
 * @var string $prefill Pseudo à préremplir (lien depuis un profil).
 * @var string $csrfToken
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Avertissements</h1>
        <p class="page__subtitle">
            <?= e($data['counts']['active']) ?> en cours, <?= e($data['counts']['history']) ?> au total.
        </p>
    </div>
</header>

<?php if ($can('moderation.warn')) : ?>
    <section class="card">
        <h3 class="settings__section">Émettre un avertissement</h3>
        <form class="form" method="post" action="/moderation/avertissements/emettre">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <div class="form__row">
                <?= $view->include('components.field', [
                    'name' => 'username',
                    'label' => 'Pseudo du membre',
                    'value' => ($prefill ?? '') !== '' ? (string) $prefill : null,
                    'required' => true,
                    'hint' => 'Tapez les premières lettres : les pseudos correspondants sont proposés.',
                    'attributes' => [
                        'maxlength' => 60,
                        'autocomplete' => 'off',
                        'data-username-suggest' => '',
                    ],
                ]) ?>

                <div class="field">
                    <label class="field__label" for="champ-level">Gravité</label>
                    <select class="field__input" id="champ-level" name="level" required>
                        <?php foreach ($levels as $valeur => $libelle) : ?>
                            <option value="<?= e($valeur) ?>"><?= e($libelle) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label class="field__label" for="champ-expires">Expiration</label>
                    <input class="field__input" id="champ-expires" type="datetime-local" name="expires_at">
                    <p class="field__hint" id="champ-expires-aide">Laisser vide pour un avertissement sans fin.</p>
                </div>
            </div>

            <?= $view->include('components.field', [
                'name' => 'reason',
                'label' => 'Motif',
                'type' => 'textarea',
                'rows' => 3,
                'required' => true,
                'hint' => 'Visible du membre averti : formuler un comportement, jamais un jugement.',
                'attributes' => ['maxlength' => 255],
            ]) ?>

            <div class="form__actions">
                <button class="button button--primary" type="submit">Émettre l’avertissement</button>
            </div>
        </form>
    </section>
<?php endif; ?>

<nav class="tabs" aria-label="Filtres des avertissements">
    <a class="tabs__link<?= $data['view'] === 'active' ? ' tabs__link--active' : '' ?>"
       aria-current="<?= $data['view'] === 'active' ? 'page' : 'false' ?>"
       href="/moderation/avertissements?vue=active">
        En cours <span class="results__count"><?= e($data['counts']['active']) ?></span>
    </a>
    <a class="tabs__link<?= $data['view'] === 'history' ? ' tabs__link--active' : '' ?>"
       aria-current="<?= $data['view'] === 'history' ? 'page' : 'false' ?>"
       href="/moderation/avertissements?vue=history">
        Historique <span class="results__count"><?= e($data['counts']['history']) ?></span>
    </a>
</nav>

<?php if ($data['items'] === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'shield',
        'title' => 'Aucun avertissement',
        'text' => $data['view'] === 'active'
            ? 'Aucun avertissement en cours. Le calme règne.'
            : 'Aucun avertissement dans l\'historique.',
    ]) ?>
<?php else : ?>
    <div class="card table">
        <table>
            <thead>
            <tr>
                <th>Membre</th>
                <th>Gravité</th>
                <th>Motif</th>
                <th>Émis</th>
                <th>Expiration</th>
                <th>Émetteur</th>
                <?php if ($data['view'] === 'active') : ?><th></th><?php endif; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($data['items'] as $warning) : ?>
                <tr>
                    <td><?= e($warning['target_name']) ?></td>
                    <td><?= e($levels[$warning['level']] ?? $warning['level']) ?></td>
                    <td><?= e($warning['reason']) ?></td>
                    <td><?= e(relative_time((string) $warning['issued_at'])) ?></td>
                    <td>
                        <?php if ($warning['expires_at'] !== null) : ?>
                            <?= e(relative_time((string) $warning['expires_at'])) ?>
                        <?php else : ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($warning['issuer_name']) ?></td>
                    <?php if ($data['view'] === 'active') : ?>
                        <td class="table__actions">
                            <?php if ($can('moderation.warn')) : ?>
                                <form method="post" action="/moderation/avertissements/<?= e($warning['id']) ?>/lever">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit"
                                            data-confirm="Lever cet avertissement ?">
                                        Lever
                                    </button>
                                </form>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/avertissements',
        'page' => $data['page'],
        'pages' => $data['pages'],
        'query' => ['vue' => $data['view']],
    ]) ?>
<?php endif; ?>
<?php $view->stop(); ?>
