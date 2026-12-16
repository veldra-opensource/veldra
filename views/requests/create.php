<?php

declare(strict_types=1);

/**
 * Nouvelle demande de contenu.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array{id: int, name: string}> $categories
 * @var array<int, string> $resolutions
 * @var int $bountyMin
 * @var int $bountyMax
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Nouvelle demande</h1>
        <p class="page__subtitle">Réclamez un titre absent du catalogue.</p>
    </div>
</header>

<form method="post" action="/demandes">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

    <div class="form">
        <?= $view->include('components.field', [
            'name' => 'title',
            'label' => 'Titre',
            'type' => 'text',
            'hint' => 'Le titre exact du film, de la série, de l\'album ou du logiciel recherché.',
            'required' => true,
            'autofocus' => true,
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'year',
            'label' => 'Année de sortie',
            'type' => 'number',
            'hint' => 'Pour distinguer les homonymes (ex. 2024). Facultatif.',
            'attributes' => ['min' => '1888', 'max' => '2100'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'reference_url',
            'label' => 'Lien de référence',
            'type' => 'url',
            'hint' => 'Un lien TMDB (themoviedb.org/movie/… ou /tv/…) affiche automatiquement l\'affiche, le synopsis et la distribution. IMDB, AlloCiné… restent acceptés. Facultatif.',
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'description',
            'label' => 'Description',
            'type' => 'textarea',
            'rows' => 5,
            'hint' => 'Précisions utiles : année, version, langue, qualité souhaitée… (facultatif)',
        ]) ?>

        <div class="field">
            <label class="field__label" for="champ-category_id">Catégorie</label>
            <select class="field__input" id="champ-category_id" name="category_id">
                <option value="">— Aucune préférence —</option>
                <?php foreach ($categories as $category) : ?>
                    <option value="<?= e((string) $category['id']) ?>"><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="field__hint">La catégorie où le contenu devrait être publié. (facultatif)</p>
        </div>

        <div class="field">
            <label class="field__label" for="champ-resolution">Qualité souhaitée</label>
            <select class="field__input" id="champ-resolution" name="resolution">
                <option value="">— Peu importe —</option>
                <?php foreach ($resolutions as $resolution) : ?>
                    <option value="<?= e($resolution) ?>"><?= e($resolution) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="field__hint">La résolution minimale que vous attendez. (facultatif)</p>
        </div>

        <div class="field">
            <label class="field__label" for="champ-bounty">Prime (points)</label>
            <input class="field__input" type="number" id="champ-bounty" name="bounty" min="0" max="<?= e((string) $bountyMax) ?>" placeholder="0">
            <p class="field__hint">Facultatif, de <?= e((string) $bountyMin) ?> à <?= e((string) $bountyMax) ?> points. Retirés de votre solde tout de suite, versés à l'uploader qui remplit la demande, rendus seulement si le staff supprime la demande. Une demande publiée ne peut plus être retirée par son auteur.</p>
        </div>

        <div class="field field--checkbox">
            <input class="field__checkbox" type="checkbox" id="champ-anonymous" name="anonymous" value="1">
            <label class="field__label" for="champ-anonymous">Demande anonyme</label>
        </div>
        <p class="field__hint">Votre pseudo n'apparaît ni dans la liste ni sur la fiche. Le staff le voit toujours.</p>

        <div class="form-actions">
            <a class="button button--ghost" href="/demandes">Annuler</a>
            <button class="button button--primary" type="submit">Publier la demande</button>
        </div>
    </div>
</form>
<?php $view->stop(); ?>
