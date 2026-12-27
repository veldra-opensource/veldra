<?php

declare(strict_types=1);

/**
 * Formulaire de team (création ou édition), gestion de la composition.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed>|null $team
 * @var array<int, array<string, mixed>> $members
 * @var array<string, string> $animations
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$team ??= null;
$isEdit = $team !== null;

$colorValue = $isEdit && $team['color'] !== null ? (string) $team['color'] : '#4f7cff';
$animation = $isEdit && ($team['animation'] ?? null) !== null ? (string) $team['animation'] : 'none';

$action = $isEdit
    ? '/moderation/teams/' . (int) $team['id'] . '/modifier'
    : '/moderation/teams/stocker';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $isEdit ? 'Modifier — ' . e((string) $team['name']) : 'Nouvelle team' ?></h1>
        <p class="page__subtitle">
            <?= $isEdit
                ? 'Profil, composition et publication directe de la team.'
                : 'Un groupe de membres autour d\'un centre d\'intérêt partagé.' ?>
        </p>
    </div>
</header>

<form class="form card" method="post" action="<?= e($action) ?>">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

    <?php if (!$isEdit) : ?>
        <fieldset class="field team-owner" data-team-owner>
            <legend class="field__label">Responsable de la team</legend>

            <div class="team-owner__choices">
                <label class="team-owner__choice">
                    <input type="radio" name="owner" value="self" checked data-team-owner-mode>
                    <span>Moi-même</span>
                </label>

                <label class="team-owner__choice">
                    <input type="radio" name="owner" value="member" data-team-owner-mode>
                    <span>Un autre membre</span>
                </label>
            </div>

            <div class="team-owner__field" data-team-owner-field hidden>
                <?= $view->include('components.field', [
                    'name' => 'owner_username',
                    'label' => 'Pseudo du responsable',
                    'hint' => 'Tapez les premières lettres : les pseudos correspondants sont proposés.',
                    'attributes' => [
                        'maxlength' => 32,
                        'autocomplete' => 'off',
                        'data-username-suggest' => '',
                    ],
                ]) ?>
            </div>
        </fieldset>
    <?php endif; ?>

    <?= $view->include('components.field', [
        'name' => 'name',
        'label' => 'Nom de la team',
        'required' => true,
        'value' => $isEdit ? (string) $team['name'] : null,
        'attributes' => ['maxlength' => 64, 'autocomplete' => 'off'],
    ]) ?>

    <?= $view->include('components.field', [
        'name' => 'description',
        'label' => 'Description',
        'type' => 'textarea',
        'rows' => 5,
        'value' => $isEdit && $team['description'] !== null ? (string) $team['description'] : null,
        'attributes' => ['maxlength' => 1000],
        'hint' => 'Décrivez le thème de la team : publié publiquement.',
    ]) ?>

    <?= $view->include('components.color-sync', [
        'name' => 'color',
        'label' => 'Couleur de la team',
        'value' => $isEdit && $team['color'] !== null ? (string) $team['color'] : null,
    ]) ?>

    <div class="field">
        <span class="field__label">Animation du marqueur</span>

        <div class="anim-grid" role="radiogroup" aria-label="Animation du marqueur">
            <?php foreach ($animations as $key => $label) : ?>
                <label class="anim-card<?= $animation === $key ? ' anim-card--active' : '' ?>">
                    <input
                        type="radio"
                        name="animation"
                        value="<?= e($key) ?>"
                        <?= $animation === $key ? 'checked' : '' ?>
                        class="anim-card__input"
                    >
                    <span class="anim-card__mark anim-card__mark--<?= e($key) ?>" data-badge-color="<?= e($colorValue) ?>" aria-hidden="true"></span>
                    <span class="anim-card__label"><?= e($label) ?></span>
                </label>
            <?php endforeach; ?>
        </div>

        <p class="field__hint">Un effet léger sur le marqueur de la team. Se désactive si l'animation est réduite.</p>
    </div>

    <div class="form__actions">
        <a class="button button--ghost" href="/moderation/teams">Annuler</a>
        <button class="button button--primary" type="submit">
            <?= $isEdit ? 'Enregistrer les modifications' : 'Créer la team' ?>
        </button>
    </div>
</form>

<?php if ($isEdit) : ?>
    <section class="card staff-team__section">
        <h2 class="page__title staff-team__subtitle">Membres</h2>

        <?php if ($members === []) : ?>
            <p class="field__hint">Aucun membre.</p>
        <?php else : ?>
            <div class="table">
                <table>
                    <thead>
                        <tr>
                            <th>Membre</th>
                            <th>Rôle</th>
                            <th class="table__actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($members as $member) : ?>
                            <tr>
                                <td><?= e((string) $member['username']) ?></td>
                                <td>
                                    <span class="badge <?= $member['role'] === 'leader' ? 'badge--success' : 'badge--neutral' ?>">
                                        <?= $member['role'] === 'leader' ? 'Responsable' : 'Membre' ?>
                                    </span>
                                </td>
                                <td class="table__actions">
                                    <?php if ($member['role'] !== 'leader') : ?>
                                        <form method="post" action="/moderation/teams/<?= (int) $team['id'] ?>/membres/<?= (int) $member['id'] ?>/responsable" class="staff-team__inline-form">
                                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                            <button class="button button--ghost button--small" type="submit">Nommer responsable</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" action="/moderation/teams/<?= (int) $team['id'] ?>/membres/<?= (int) $member['id'] ?>/retirer" class="staff-team__inline-form">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <button class="button button--ghost button--small" type="submit">Retirer</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <form method="post" action="/moderation/teams/<?= (int) $team['id'] ?>/membres" class="staff-team__add-form">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <?= $view->include('components.field', [
                'name' => 'username',
                'label' => 'Ajouter un membre',
                'hint' => 'Pseudo exact du membre à ajouter.',
                'attributes' => [
                    'maxlength' => 32,
                    'autocomplete' => 'off',
                    'data-username-suggest' => '',
                ],
            ]) ?>
            <div class="form__actions">
                <button class="button button--primary button--small" type="submit">Ajouter</button>
            </div>
        </form>
    </section>

    <section class="card staff-team__section staff-team__section--danger">
        <h2 class="page__title staff-team__subtitle">Zone dangereuse</h2>
        <p class="field__hint">Supprimer la team retire sa composition ; ses torrents sont conservés, détachés de la team.</p>
        <form method="post" action="/moderation/teams/<?= (int) $team['id'] ?>/supprimer" data-confirm="Supprimer définitivement cette team ?">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button--danger" type="submit">Supprimer la team</button>
        </form>
    </section>
<?php endif; ?>

<?php $view->stop(); ?>
