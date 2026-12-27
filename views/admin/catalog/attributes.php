<?php

declare(strict_types=1);

/**
 * Gestion des attributs d'une catégorie : groupes et valeurs.
 *
 * Le sélecteur choisit la catégorie ; le formulaire d'en-tête crée un groupe
 * (ou l'édite si `?groupe=` est fourni), chaque groupe liste ses valeurs avec
 * leur usage, et un second formulaire ajoute une valeur (ou l'édite si
 * `?valeur=` est fourni).
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $categories
 * @var int $category_id
 * @var array<int, array<string, mixed>> $groups
 * @var array<string, mixed>|null $editionGroup
 * @var array<string, mixed>|null $editionValue
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$editionGroup ??= null;
$editionValue ??= null;

$groupCible = $editionGroup ?? [];
$groupNom = (string) ($groupCible['name'] ?? '');
$groupSlug = (string) ($groupCible['slug'] ?? '');
$groupPosition = (string) ($groupCible['position'] ?? '100');
$groupMultiple = (int) ($groupCible['multiple'] ?? 0) === 1;
$groupRequired = (int) ($groupCible['required'] ?? 0) === 1;
$groupAction = $editionGroup === null
    ? '/administration/catalogue/attributs/groupes/stocker'
    : '/administration/catalogue/attributs/groupes/' . (int) $editionGroup['id'];

$valueCible = $editionValue ?? [];
$valueNom = (string) ($valueCible['name'] ?? '');
$valueSlug = (string) ($valueCible['slug'] ?? '');
$valuePosition = (string) ($valueCible['position'] ?? '100');
$valueGroupId = (int) ($valueCible['group_id'] ?? 0);
$valueAction = $editionValue === null
    ? '/administration/catalogue/attributs/valeurs/stocker'
    : '/administration/catalogue/attributs/valeurs/' . (int) $editionValue['id'];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Attributs</h1>
        <p class="page__subtitle">
            <a class="page__back" href="/administration/catalogue">&larr; Catalogue</a>
        </p>
    </div>
</header>

<form class="form form--inline" method="get" action="/administration/catalogue/attributs" role="search">
    <div class="field">
        <label class="field__label" for="attr-categorie">Catégorie</label>
        <select class="field__input" id="attr-categorie" name="categorie" data-autosubmit>
            <?php foreach ($categories as $category) : ?>
                <option value="<?= e((string) $category['id']) ?>" <?= $category_id === (int) $category['id'] ? 'selected' : '' ?>>
                    <?= e($category['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
</form>

<?php if ($category_id === 0) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'torrent',
        'title' => 'Aucune catégorie',
        'text' => 'Créez d\'abord une catégorie pour y rattacher des attributs.',
    ]) ?>
<?php else : ?>
    <form class="form" method="post" action="<?= e($groupAction) ?>">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="categorie" value="<?= e((string) $category_id) ?>">
        <section class="card settings__card">
            <h3 class="settings__section">
                <?= $editionGroup === null ? 'Nouveau groupe d\'attributs' : 'Modifier le groupe — ' . e($editionGroup['name']) ?>
            </h3>

            <div class="field">
                <label class="field__label" for="grp-nom">Nom du groupe</label>
                <input class="field__input" id="grp-nom" type="text" name="name"
                       value="<?= e($groupNom) ?>" maxlength="80" required
                       placeholder="Résolution, Source, Langue…">
            </div>

            <div class="field">
                <label class="field__label" for="grp-slug">Slug</label>
                <input class="field__input" id="grp-slug" type="text" name="slug"
                       value="<?= e($groupSlug) ?>" maxlength="60" placeholder="laissez vide pour générer">
            </div>

            <div class="field">
                <label class="field__label" for="grp-position">Position</label>
                <input class="field__input" id="grp-position" type="number" name="position"
                       value="<?= e($groupPosition) ?>" min="0" max="9999">
            </div>

            <label class="field field--checkbox">
                <input class="field__checkbox" type="checkbox" name="is_multiple" value="1" <?= $groupMultiple ? 'checked' : '' ?>>
                <span class="field__label">Plusieurs valeurs possibles</span>
            </label>

            <label class="field field--checkbox">
                <input class="field__checkbox" type="checkbox" name="is_required" value="1" <?= $groupRequired ? 'checked' : '' ?>>
                <span class="field__label">Obligatoire à la publication</span>
            </label>

            <div class="form-actions">
                <button class="button button--primary" type="submit">
                    <?= $editionGroup === null ? 'Créer le groupe' : 'Enregistrer' ?>
                </button>
                <?php if ($editionGroup !== null) : ?>
                    <a class="button button--ghost"
                       href="/administration/catalogue/attributs?categorie=<?= e((string) $category_id) ?>">Annuler</a>
                <?php endif; ?>
            </div>
        </section>
    </form>

    <?php foreach ($groups as $group) : ?>
        <section class="card settings__card">
            <h3 class="settings__section">
                <?= e($group['name']) ?>
                <span class="muted">— <?= e($group['slug']) ?></span>
                <?php if ($group['required']) : ?><span class="badge badge--warning">obligatoire</span><?php endif; ?>
                <?php if ($group['multiple']) : ?><span class="badge badge--neutral">multiple</span><?php endif; ?>
            </h3>

            <?php if ($group['values'] === []) : ?>
                <p class="settings__note">Aucune valeur pour l'instant.</p>
            <?php else : ?>
                <div class="settings__list">
                    <?php foreach ($group['values'] as $value) : ?>
                        <div class="settings__row">
                            <div>
                                <strong><?= e($value['name']) ?></strong>
                                <span class="muted"><code><?= e($value['slug']) ?></code></span>
                            </div>
                            <div class="settings__facts">
                                <?php if ((int) $value['uses'] > 0) : ?>
                                    <span class="muted"><?= e((string) $value['uses']) ?> torrent<?= (int) $value['uses'] > 1 ? 's' : '' ?></span>
                                <?php endif; ?>
                                <a class="button button--ghost button--small"
                                   href="/administration/catalogue/attributs?categorie=<?= e((string) $category_id) ?>&valeur=<?= e((string) $value['id']) ?>">Modifier</a>
                                <form method="post"
                                      action="/administration/catalogue/attributs/valeurs/<?= e((string) $value['id']) ?>/supprimer"
                                      data-confirm="Supprimer « <?= e($value['name']) ?> » ?">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="categorie" value="<?= e((string) $category_id) ?>">
                                    <button class="button button--danger button--small" type="submit">Supprimer</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form class="form form--inline" method="post" action="<?= e($valueAction) ?>">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="categorie" value="<?= e((string) $category_id) ?>">
                <input type="hidden" name="groupe" value="<?= e((string) $group['id']) ?>">
                <?php if ($editionValue !== null && $valueGroupId === (int) $group['id']) : ?>
                    <div class="field">
                        <label class="sr-only" for="val-nom-<?= e((string) $group['id']) ?>">Nom de la valeur</label>
                        <input class="field__input" id="val-nom-<?= e((string) $group['id']) ?>" type="text" name="name"
                               value="<?= e($valueNom) ?>" maxlength="80" required>
                    </div>
                    <div class="field">
                        <label class="sr-only" for="val-slug-<?= e((string) $group['id']) ?>">Slug</label>
                        <input class="field__input" id="val-slug-<?= e((string) $group['id']) ?>" type="text" name="slug"
                               value="<?= e($valueSlug) ?>" maxlength="60">
                    </div>
                    <div class="field">
                        <label class="sr-only" for="val-pos-<?= e((string) $group['id']) ?>">Position</label>
                        <input class="field__input" id="val-pos-<?= e((string) $group['id']) ?>" type="number" name="position"
                               value="<?= e($valuePosition) ?>" min="0" max="9999">
                    </div>
                    <button class="button button--primary" type="submit">Enregistrer</button>
                    <a class="button button--ghost"
                       href="/administration/catalogue/attributs?categorie=<?= e((string) $category_id) ?>">Annuler</a>
                <?php else : ?>
                    <div class="field">
                        <label class="sr-only" for="val-new-<?= e((string) $group['id']) ?>">Nouvelle valeur</label>
                        <input class="field__input" id="val-new-<?= e((string) $group['id']) ?>" type="text" name="name"
                               maxlength="80" placeholder="Ajouter une valeur (ex. 1080p)">
                    </div>
                    <button class="button button--ghost button--small" type="submit">Ajouter</button>
                <?php endif; ?>
            </form>

            <div class="settings__actions">
                <a class="button button--ghost button--small"
                   href="/administration/catalogue/attributs?categorie=<?= e((string) $category_id) ?>&groupe=<?= e((string) $group['id']) ?>">Modifier le groupe</a>
                <form method="post"
                      action="/administration/catalogue/attributs/groupes/<?= e((string) $group['id']) ?>/supprimer"
                      data-confirm="Supprimer le groupe « <?= e($group['name']) ?> » et ses valeurs ?">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="categorie" value="<?= e((string) $category_id) ?>">
                    <button class="button button--danger button--small" type="submit">Supprimer le groupe</button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php $view->stop(); ?>
