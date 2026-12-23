<?php

declare(strict_types=1);

/**
 * Page « À compléter » : une fiche de l'ancien site, dépliable.
 *
 * Montre la fiche telle qu'elle apparaîtra sur Veldra une fois publiée, ce qui
 * manque encore pour respecter les règles de l'upload, et de quoi le compléter.
 * Le serveur revérifie tout à l'envoi : l'aperçu ne sert qu'à guider.
 *
 * @var array<string, mixed> $item
 * @var string $username
 * @var array<int, string> $categoryNames
 * @var array<int, array<int, array<string, mixed>>> $groups
 */

$id = (int) $item['id'];
$p = $item['proposal'];
$legacy = $item['legacy'];
$categoryId = (int) ($p['category_id'] ?? 0);
$chosen = array_flip(array_map('intval', (array) $p['attributes']));
$field = static fn (string $name): string => 't[' . $id . '][' . $name . ']';
?>
<details class="migration-torrent<?= $item['missing'] !== [] ? ' is-incomplete' : '' ?>" data-migration-torrent
         data-file-issue="<?= e($p['file_issue'] ?? '') ?>" data-already-exists="<?= $p['already_exists'] ? '1' : '0' ?>">
    <summary class="migration-torrent__summary">
        <input type="hidden" name="<?= e($field('include')) ?>" value="0">
        <input class="migration-torrent__include" type="checkbox" name="<?= e($field('include')) ?>" value="1"
               <?= $item['include'] ? 'checked' : '' ?> <?= $p['file_issue'] !== null ? 'disabled' : '' ?> aria-label="Reprendre ce torrent" data-migration-include>
        <span class="migration-torrent__name"><?= e($p['title']) ?></span>
        <span class="migration-torrent__kind"><?= $item['kind'] === 'favorites' ? 'Favori' : 'Votre upload' ?></span>
        <span class="migration-torrent__state" data-migration-state>
            <?= $p['file_issue'] !== null ? e($p['file_issue']) : ($p['already_exists'] ? 'Déjà sur Veldra' : ($item['missing'] === [] ? 'Complet' : 'Il manque : ' . e(implode(', ', $item['missing'])))) ?>
        </span>
    </summary>

    <div class="migration-torrent__body">
        <?php // La fiche telle qu'elle apparaîtra sur Veldra une fois publiée. ?>
        <article class="migration-sheet" aria-label="Aperçu de la fiche">
            <div class="migration-sheet__poster">
                <span class="migration-torrent__noposter">Pas d’image</span>
            </div>

            <div class="migration-sheet__main">
                <span class="team-tag team-tag--solo">
                    <span class="team-tag__name"><?= e($username) ?></span>
                    <span class="team-tag__suffix" data-migration-team-label>publication individuelle</span>
                </span>
                <h2 class="migration-sheet__title" data-sheet-title><?= e($p['title']) ?></h2>
                <p class="migration-sheet__meta">
                    <span class="badge badge--info" data-sheet-category><?= e($categoryNames[$categoryId] ?? 'Catégorie à choisir') ?></span>
                    <span><?= e(format_bytes((int) ($legacy['file_size'] ?? 0))) ?></span>
                    <span>Ancien site : <?= e(short_date((string) ($legacy['uploaded_at'] ?? ''))) ?></span>
                </p>

                <?php if ($item['missing'] !== []) : ?>
                    <p class="migration-sheet__missing" data-sheet-missing>
                        Il manque : <?= e(implode(', ', $item['missing'])) ?>.
                        Complétez-le juste en dessous.
                    </p>
                <?php else : ?>
                    <p class="migration-sheet__missing" data-sheet-missing hidden></p>
                <?php endif; ?>

                <?php foreach (($p['notes'] ?? []) as $note) : ?>
                    <p class="migration-sheet__note"><?= e($note) ?></p>
                <?php endforeach; ?>

                <section class="card migration-sheet__block">
                    <h3 class="card__title">Caractéristiques</h3>
                    <div class="torrent-attrs" data-sheet-attributes>
                        <?php foreach ($groups[$categoryId] ?? [] as $group) :
                            $names = array_map(static fn (array $v): string => (string) $v['name'], array_values(array_filter($group['values'], static fn (array $v): bool => isset($chosen[(int) $v['id']]))));
                            if ($names === [] && !$group['required']) {
                                continue;
                            }
                            ?>
                            <div class="torrent-attrs__group">
                                <p class="torrent-attrs__label"><?= e($group['name']) ?></p>
                                <p class="torrent-attrs__values">
                                    <?php if ($names === []) : ?>
                                        <span class="migration-sheet__hole">il manque cette information</span>
                                    <?php else : ?>
                                        <?php foreach ($names as $name) : ?>
                                            <span class="torrent-attrs__value"><?= e($name) ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="card migration-sheet__block">
                    <h3 class="card__title">Description</h3>
                    <div class="markdown" data-sheet-description><?= $item['description_html'] ?></div>
                </section>
            </div>
        </article>

        <details class="migration-edit" <?= $item['missing'] !== [] ? 'open' : '' ?>>
            <summary><?= $item['missing'] !== [] ? 'Compléter ce torrent' : 'Corriger ce torrent' ?></summary>

            <button class="button button--ghost button--small" type="button" data-migration-edit-all hidden>Modifier tous les champs</button>
            <div class="migration-torrent__fields">
                <div class="field" data-migration-edit-field="title">
                    <label class="field__label" for="t<?= e($id) ?>-title">Titre</label>
                    <input class="field__input" id="t<?= e($id) ?>-title" name="<?= e($field('title')) ?>"
                           value="<?= e($p['title']) ?>" maxlength="255" data-migration-title>
                </div>

                <div class="field" data-migration-edit-field="category">
                    <label class="field__label" for="t<?= e($id) ?>-cat">Catégorie</label>
                    <select class="field__input" id="t<?= e($id) ?>-cat" name="<?= e($field('category_id')) ?>" data-migration-category>
                        <option value="0">Choisir…</option>
                        <?php foreach ($categoryNames as $cid => $cname) : ?>
                            <option value="<?= e($cid) ?>" <?= $cid === $categoryId ? 'selected' : '' ?>><?= e($cname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="migration-torrent__attributes" data-migration-attributes data-field="<?= e($field('attributes')) ?>">
                    <?php foreach ($groups[$categoryId] ?? [] as $group) :
                        $gid = (int) $group['id'];
                        $name = $field('attributes') . '[' . $gid . '][]';
                        $missing = $group['required'] && array_filter($group['values'], static fn (array $v): bool => isset($chosen[(int) $v['id']])) === [];
                        ?>
                        <fieldset class="migration-attr<?= $missing ? ' is-missing' : '' ?>" data-group="<?= e($gid) ?>" data-required="<?= $group['required'] ? '1' : '0' ?>" data-name="<?= e($group['name']) ?>">
                            <legend><?= e($group['name']) ?><?= $group['required'] ? ' *' : '' ?></legend>
                            <?php foreach ($group['values'] as $value) : ?>
                                <label class="migration-attr__value">
                                    <input type="<?= $group['multiple'] ? 'checkbox' : 'radio' ?>" name="<?= e($name) ?>"
                                           value="<?= e($value['id']) ?>" <?= isset($chosen[(int) $value['id']]) ? 'checked' : '' ?>>
                                    <?= e($value['name']) ?>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </div>

                <div class="field" data-migration-edit-field="description">
                    <label class="field__label" for="t<?= e($id) ?>-desc">Description (Markdown, 20 caractères au moins)</label>
                    <textarea class="field__input" id="t<?= e($id) ?>-desc" name="<?= e($field('description')) ?>"
                              rows="6" maxlength="20000" data-migration-description><?= e($p['description']) ?></textarea>
                </div>
            </div>
        </details>
    </div>
</details>
