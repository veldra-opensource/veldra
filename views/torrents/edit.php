<?php

declare(strict_types=1);

/**
 * Correction d'une publication en ligne, ou refusée pour la renvoyer en validation.
 *
 * Le fichier .torrent n'y figure pas : son hash identifie la release auprès de
 * tous les clients qui la partagent déjà. Changer le contenu demande une
 * nouvelle publication, pas une correction de celle-ci.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $torrent
 * @var array<string, mixed> $options
 * @var array<int, int> $selected
 * @var string|null $refus Notification de refus, si la publication a été refusée.
 * @var array<int, array<string, mixed>> $files
 * @var array<int, array<string, mixed>> $screenshots
 * @var int $maxScreenshots
 * @var string $csrfToken
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');

$can ??= static fn (string $permission): bool => false;
$categories = $options['categories'];
$attributsParCategorie = $options['attributes'];
$categorieActuelle = (int) $torrent['category_id'];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Modifier la publication</h1>
        <p class="page__subtitle">
            Le fichier, la taille et la liste des fichiers ne se corrigent pas :
            ils décrivent le contenu réel, que les clients partagent déjà.
        </p>
    </div>
</header>

<?php if ((string) $torrent['status'] === 'removed') : ?>
    <div class="alert alert--warning" role="alert">
        <?= e($refus ?? 'Cette publication a été retirée ou refusée.') ?>
        Corrigez-la puis enregistrez : elle repartira en validation auprès du staff.
    </div>
<?php endif; ?>

<div class="upload">
    <form class="card upload__form" method="post" action="/torrents/<?= e($torrent['id']) ?>/modifier"
          enctype="multipart/form-data">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="tmdb_id" value="<?= e($torrent['tmdb_id'] ?? '') ?>" data-tmdb-id>
        <input type="hidden" name="tmdb_type" value="<?= e($torrent['tmdb_type'] ?? '') ?>" data-tmdb-type>
        <input type="hidden" name="imdb_id" value="<?= e($torrent['imdb_id'] ?? '') ?>" data-imdb-id>
        <input type="hidden" name="tvdb_id" value="<?= e($torrent['tvdb_id'] ?? '') ?>" data-tvdb-id>
        <input type="hidden" name="musicbrainz_id" value="<?= e($torrent['musicbrainz_id'] ?? '') ?>" data-musicbrainz-id>

        <?php if ($options['teams'] !== []) : ?>
            <section class="upload__section">
                <h2 class="upload__section-title">Au nom de qui</h2>

                <div class="field">
                    <label class="field__label" for="team_id">Publier au nom d’une team</label>
                    <select class="field__input field__input--select" id="team_id" name="team_id">
                        <option value="">À titre individuel</option>
                        <?php foreach ($options['teams'] as $team) : ?>
                            <option value="<?= e($team['id']) ?>"
                                    <?= (int) ($torrent['team_id'] ?? 0) === (int) $team['id'] ? 'selected' : '' ?>>
                                <?= e($team['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </section>
        <?php endif; ?>

        <?= $view->include('partials.torrent-edit-media', [
            'torrent' => $torrent,
            'files' => $files,
            'screenshots' => $screenshots,
            'maxScreenshots' => $maxScreenshots,
        ]) ?>

        <section class="upload__section">
            <h2 class="upload__section-title">Le classement</h2>

            <div class="field">
                <label class="field__label" for="title">Titre affiché <span class="field__required">*</span></label>
                <input class="field__input" id="title" type="text" name="title" maxlength="255" required
                       value="<?= e($torrent['title']) ?>">
            </div>

            <?php
            // Dernier mot sur l'œuvre associée. Vide, c'est la correspondance
            // trouvée automatiquement qui reste en place.
            ?>
            <div class="field">
                <label class="field__label" for="tmdb_url">Lien TMDB</label>
                <input class="field__input" id="tmdb_url" type="text" name="tmdb_url" maxlength="255"
                       value="<?= e((string) ($tmdbUrl ?? '')) ?>"
                       placeholder="https://www.themoviedb.org/movie/603">
                <p class="field__hint">
                    Facultatif. Si l’œuvre associée n’est pas la bonne, collez ici le lien de la
                    fiche TMDB : c’est lui qui fera foi.
                </p>
            </div>

            <div class="field">
                <label class="field__label" for="category_id">Catégorie <span class="field__required">*</span></label>
                <select class="field__input field__input--select" id="category_id" name="category_id"
                        required data-category-select>
                    <?php foreach ($categories as $categorie) : ?>
                        <option value="<?= e($categorie['id']) ?>"
                                data-slug="<?= e($categorie['slug']) ?>"
                                <?= $categorieActuelle === (int) $categorie['id'] ? 'selected' : '' ?>>
                            <?= e($categorie['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="field__hint">
                    Changer de catégorie remet les détails à zéro : ceux d’une
                    catégorie n’ont pas de sens dans une autre.
                </p>
            </div>
        </section>

        <section class="upload__section" data-attribute-panels>
            <h2 class="upload__section-title">Les détails</h2>

            <p class="field__hint" data-attribute-placeholder hidden>Choisissez d’abord une catégorie.</p>

            <?php foreach ($categories as $categorie) : ?>
                <?php $groupes = $attributsParCategorie[(int) $categorie['id']] ?? []; ?>
                <?php if ($groupes === []) : ?>
                    <?php continue; ?>
                <?php endif; ?>

                <div class="attrs" data-attribute-panel="<?= e($categorie['id']) ?>" hidden>
                    <?php foreach ($groupes as $groupe) : ?>
                        <fieldset class="attrs__group">
                            <legend class="attrs__legend">
                                <?= e($groupe['name']) ?>
                                <?php if ($groupe['required']) : ?>
                                    <span class="field__required">*</span>
                                <?php endif; ?>
                                <span class="attrs__mode">
                                    <?= $groupe['multiple'] ? 'plusieurs choix' : 'un seul choix' ?>
                                </span>
                            </legend>

                            <div class="attrs__options">
                                <?php foreach ($groupe['values'] as $valeur) : ?>
                                    <label class="attrs__option">
                                        <input
                                            type="<?= $groupe['multiple'] ? 'checkbox' : 'radio' ?>"
                                            name="attributes[<?= e($groupe['slug']) ?>][]"
                                            value="<?= e($valeur['id']) ?>"
                                            <?= in_array((int) $valeur['id'], $selected, true) ? 'checked' : '' ?>>
                                        <span class="attrs__pill"><?= e($valeur['name']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">La description</h2>

            <?= $view->include('components.editor', [
                'name' => 'description',
                'label' => 'Description',
                'hint' => 'Markdown accepté : **gras**, *italique*, titres, listes, `code`, liens, alignement, couleurs, tailles et spoiler (boutons de la barre d’outils). 20 caractères minimum.',
                'required' => true,
                'rows' => 12,
                // Pas de brouillon en modification : il écraserait le texte
                // déjà publié au prochain chargement de la page.
                'allowUpload' => false,
                'value' => (string) $torrent['description'],
                'attributes' => ['minlength' => '20', 'maxlength' => '20000'],
                'errors' => $errors ?? [],
            ]) ?>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">Les options</h2>

            <label class="toggle">
                <input type="checkbox" name="is_exclusive" value="1"
                       <?= (int) $torrent['is_exclusive'] === 1 ? 'checked' : '' ?>>
                <span class="toggle__track" aria-hidden="true"></span>
                <span class="toggle__label">Exclusivité Veldra</span>
            </label>

            <?php if ($options['canFreeleech']) : ?>
                <label class="toggle">
                    <input type="checkbox" name="is_freeleech" value="1"
                           <?= (int) $torrent['is_freeleech'] === 1 ? 'checked' : '' ?>>
                    <span class="toggle__track" aria-hidden="true"></span>
                    <span class="toggle__label">Freeleech</span>
                </label>
            <?php endif; ?>
        </section>

        <div class="form-actions">
            <?php
            // La fiche du catalogue n'existe que pour une publication en ligne :
            // un dépôt en attente ou refusé y répondrait 404, on revient donc à
            // la liste des envois de son auteur.
            $retour = (string) $torrent['status'] === 'active'
                ? '/torrents/' . $torrent['id']
                : '/upload#mes-envois';
            ?>
            <a class="button button--ghost" href="<?= e($retour) ?>">Annuler</a>
            <button class="button button--primary" type="submit">Enregistrer</button>
        </div>
    </form>

    <aside class="upload__aside">
        <?php
        // Le type cherché part de la catégorie actuelle, mais se change dans le
        // panneau : un torrent refusé l'est parfois pour une catégorie fausse.
        $slugActuel = '';

        foreach ($categories as $categorie) {
            if ((int) $categorie['id'] === $categorieActuelle) {
                $slugActuel = (string) $categorie['slug'];
            }
        }

        $typeParCategorie = ['series' => 'tv', 'musique' => 'music', 'livres-bd' => 'book'];
        ?>
        <?= $view->include('partials.tmdb-panel', [
            'query' => (string) $torrent['title'],
            'kind' => $typeParCategorie[$slugActuel] ?? 'movie',
        ]) ?>

        <?php if ((string) $torrent['status'] !== 'removed') : ?>
        <section class="card danger-zone">
            <h2 class="settings__section danger-zone__title">Retirer du catalogue</h2>

            <p class="settings__note">
                Retirer ne supprime pas la release quand d’autres membres la
                seedent : elle reste au catalogue, mais ne vous est plus
                attribuée et vous ne pourrez plus la modifier. Elle ne quitte
                le catalogue que si plus personne ne la seede. Les
                commentaires et les favoris qui s’y rattachent sont conservés
                dans tous les cas : ils sont le travail d’autres membres.
            </p>

            <form method="post" action="/torrents/<?= e($torrent['id']) ?>/supprimer">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--danger button--small" type="submit"
                        data-confirm="Le torrent restera au catalogue tant que d’autres le seedent, mais il ne vous sera plus attribué. Retirer ?">
                    Retirer
                </button>
            </form>
        </section>
        <?php endif; ?>
    </aside>
</div>
<?php $view->stop(); ?>
