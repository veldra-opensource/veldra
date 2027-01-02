<?php

declare(strict_types=1);

/**
 * Publication d'un torrent.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array{
 *     categories: array<int, array<string, mixed>>,
 *     teams: array<int, array<string, mixed>>,
 *     canPublishDirectly: bool,
 *     canFreeleech: bool,
 *     openRequests: array<int, array<string, mixed>>
 * } $options
 * @var array<int, array<string, mixed>> $unpublished
 * @var array<string, mixed> $old Saisie précédente, repartagée après un refus.
 * @var array{id: int, title: string, status: string}|array{} $duplicate
 *     Publication identique déjà présente, quand le dépôt a été refusé pour doublon.
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$old ??= [];

$categories = $options['categories'];
$attributsParCategorie = $options['attributes'];
$anciensAttributs = is_array($old['attributes'] ?? null) ? $old['attributes'] : [];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Publier un torrent</h1>
        <p class="page__subtitle">
            <?= $options['canPublishDirectly']
                ? 'Votre publication est mise en ligne immédiatement.'
                : 'Votre publication sera relue par le staff avant sa mise en ligne.' ?>
        </p>
    </div>
</header>

<?php
// Dépôt refusé parce que la même empreinte existe déjà : plutôt qu'un simple
// refus, on montre la fiche existante et les deux façons d'en tirer parti —
// télécharger puis seeder, ou rejoindre le swarm avec les données déjà là.
$doublon = is_array($duplicate ?? null) && isset($duplicate['id']) ? $duplicate : null;
?>
<?php if ($doublon !== null) : ?>
    <div class="alert alert--danger" role="alert">
        <div>
            <p>
                <strong>Ce torrent existe déjà — c’est exactement le même fichier.</strong>
            </p>
            <p>
                L’empreinte de votre fichier correspond à une publication existante :
                il n’a pas été ajouté une seconde fois.
            </p>
            <?php if (($doublon['status'] ?? '') === 'active') : ?>
                <p>
                    <a href="/torrents/<?= (int) $doublon['id'] ?>"><?= e((string) $doublon['title']) ?></a>
                </p>
                <p>
                    Vous n’avez pas encore ce contenu ? Téléchargez le
                    <a href="/torrents/<?= (int) $doublon['id'] ?>/telecharger">.torrent de la fiche</a>
                    et mettez votre client en seed.
                </p>
                <p>
                    Vous l’avez déjà sur votre machine ? Pas besoin de retélécharger
                    les données : ouvrez le .torrent de la fiche dans votre client,
                    il reconnaîtra vos fichiers (même empreinte) et rejoindra le
                    swarm en seed sans rien retélécharger.
                </p>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if (!$options['canPublishDirectly']) : ?>
    <div class="alert alert--info" role="status">
        <span>
            <strong>Important : envoyer un torrent ne suffit pas.</strong>
            Mettez-le en partage dans votre client BitTorrent avec le tracker Veldra.
            Sans seed confirmé par le tracker, la validation est bloquée.
        </span>
    </div>
<?php endif; ?>

<div class="upload">
    <form class="card upload__form" method="post" action="/upload/stocker" enctype="multipart/form-data" data-live-errors>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="tmdb_id" value="" data-tmdb-id>
        <input type="hidden" name="tmdb_type" value="" data-tmdb-type>
        <input type="hidden" name="imdb_id" value="" data-imdb-id>
        <input type="hidden" name="tvdb_id" value="" data-tvdb-id>
        <input type="hidden" name="musicbrainz_id" value="" data-musicbrainz-id>

        <section class="card upload__versions" data-existing-versions aria-live="polite" hidden></section>

        <?= $view->include('components.help', [
            'title' => 'Publier un bon torrent',
            'items' => [
                'Le .torrent doit pointer vers une annonce privée : les torrents d\'autres trackers sont refusés.',
                'Renseignez le plus de métadonnées possible : le nom exact de la release, la catégorie, la langue.',
                'Une fois validé, modifier la fiche fait repasser le torrent en file d\'attente.',
                'Tant que le torrent n\'est pas seédé, il ne peut pas être mis en ligne : la preuve de seed est exigée.',
            ],
        ]) ?>

        <?php if (($options['openRequests'] ?? []) !== []) : ?>
            <section class="upload__section">
                <h2 class="upload__section-title">Répondre à une demande</h2>

                <div class="field">
                    <label class="field__label" for="request_id">Demande de la communauté</label>
                    <select class="field__input field__input--select" id="request_id" name="request_id">
                        <option value="">Aucune</option>
                        <?php foreach ($options['openRequests'] as $demande) : ?>
                            <option value="<?= e($demande['id']) ?>"
                                    <?= (int) ($old['request_id'] ?? 0) === (int) $demande['id'] ? 'selected' : '' ?>>
                                <?= e($demande['title']) ?>
                                <?= $demande['year'] !== null ? '(' . e($demande['year']) . ')' : '' ?>
                                <?= $demande['resolution'] !== null ? ' · ' . e($demande['resolution']) : '' ?>
                                <?= (int) $demande['bounty'] > 0 ? ' · prime ' . e($demande['bounty']) . ' pts' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="field__hint">
                        La demande est remplie, et la prime éventuelle versée, quand votre torrent est mis en ligne.
                        <a href="/demandes">Voir les demandes</a>
                    </p>
                </div>
            </section>
        <?php endif; ?>

        <?php
        // Au nom de qui l'on publie se décide avant de choisir le fichier :
        // c'est le cadre de la release, pas un détail de classement. La section
        // disparaît entièrement pour qui n'appartient à aucune team — proposer
        // « à titre individuel » comme unique choix ne demande rien à personne.
        ?>
        <?php if ($options['teams'] !== []) : ?>
            <section class="upload__section">
                <h2 class="upload__section-title">Au nom de qui</h2>

                <div class="field">
                    <label class="field__label" for="team_id">Publier au nom d'une team</label>
                    <select class="field__input field__input--select" id="team_id" name="team_id">
                        <option value="">À titre individuel</option>
                        <?php // Seules les teams du membre : signer au nom d'une
                              // team dont on ne fait pas partie n'aurait pas de
                              // sens, et le serveur le refuserait de toute façon. ?>
                        <?php foreach ($options['teams'] as $team) : ?>
                            <option value="<?= e($team['id']) ?>"
                                    <?= (int) ($old['team_id'] ?? 0) === (int) $team['id'] ? 'selected' : '' ?>>
                                <?= e($team['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="field__hint">Vous restez responsable de la release, la team la signe.</p>
                </div>

                <div class="upload__team-options" data-team-options hidden>
                    <label class="toggle">
                        <input type="checkbox" name="show_uploader" value="1"
                               id="show_uploader"
                               <?= ($old['show_uploader'] ?? null) === '1' ? 'checked' : '' ?>>
                        <span class="toggle__track" aria-hidden="true"></span>
                        <span class="toggle__label">Afficher mon pseudo</span>
                    </label>
                    <p class="field__hint">
                        Par défaut, la team publie de façon anonyme. Cochez pour afficher votre nom.
                    </p>
                </div>
            </section>
        <?php endif; ?>

        <section class="upload__section">
            <h2 class="upload__section-title">Le fichier</h2>

            <?= $view->include('components.file-field', [
                'name' => 'torrent',
                'label' => 'Fichier .torrent',
                'accept' => '.torrent',
                'icon' => 'torrent',
                'required' => true,
                'hint' => 'Le titre, la taille et la liste des fichiers sont lus dans le fichier.
                    Un torrent public (annonceurs sans drapeau privé) conserve ses trackers d’origine,
                    en plus de celui d’Veldra ajouté au téléchargement avec votre clé.',
            ]) ?>

            <p class="upload__summary" data-torrent-summary hidden></p>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">Les captures d’écran</h2>

            <?= $view->include('components.file-field', [
                'name' => 'screenshots[]',
                'label' => 'Images',
                'accept' => 'image/jpeg,image/png,image/gif,image/webp',
                'icon' => 'image',
                'multiple' => true,
                'attributes' => 'data-screenshots',
                'hint' => 'Facultatif, ' . e($options['maxScreenshots']) . ' au maximum.
                    Toute image est réencodée en WebP et redimensionnée : le fichier envoyé
                    n’est jamais servi tel quel. La première sert de miniature dans le catalogue.',
            ]) ?>

            <div class="shots" data-screenshot-previews hidden></div>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">La fiche technique</h2>

            <?= $view->include('components.file-field', [
                'name' => 'nfo',
                'label' => 'Fichier .nfo',
                'accept' => '.nfo,.txt',
                'icon' => 'file-text',
                'hint' => 'Facultatif. Si vous n’en avez pas, Veldra en compose une à partir
                    du .torrent, de la catégorie, des détails renseignés ci-dessous et de votre
                    description — l’encodage CP437 des NFO d’origine est préservé.',
            ]) ?>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">Le classement</h2>

            <div class="field">
                <label class="field__label" for="title">Titre affiché</label>
                <input class="field__input" id="title" type="text" name="title" maxlength="255"
                       value="<?= e((string) ($old['title'] ?? '')) ?>"
                       placeholder="Laissez vide pour reprendre le nom du fichier">
                <p class="field__hint">
                    Ordre : titre, saison/épisode ou année, langue, résolution, plateforme (facultative, source WEB),
                    source, codecs, <code>-GROUPE</code>. Exemple :
                    <code>Titre.S01E12.VOSTFR.1080p.CR.WEB-DL.AAC.H264-GROUPE</code>.
                    <a href="/wiki/publier" target="_blank" rel="noopener">Voir la convention</a>
                </p>
                <?php // Conseil de nommage : jamais appliqué sans clic du membre. ?>
                <div class="title-advice" data-title-advice hidden>
                    <p class="title-advice__text" data-title-advice-text></p>
                    <button class="button button--small button--ghost" type="button" data-title-advice-apply hidden>
                        Utiliser ce titre
                    </button>
                </div>
            </div>

            <?php
            // Choix de la fiche sans rien copier : le terme tapé part vers le
            // même service de correspondances que le titre du .torrent, et le
            // résultat se choisit d'un clic. Sans JavaScript, ce bloc reste
            // inerte et le lien TMDB ci-dessous fait le travail.
            ?>
            <div class="field">
                <label class="field__label" for="tmdb_search">Fiche TMDB</label>
                <div class="tmdb-picker">
                    <input class="field__input" id="tmdb_search" type="search" maxlength="120"
                           autocomplete="off" placeholder="Titre du film ou de la série"
                           data-tmdb-search-input>
                    <button class="button button--ghost" type="button" data-tmdb-search>
                        Chercher la fiche
                    </button>
                </div>
                <p class="field__hint" data-tmdb-search-state aria-live="polite">
                    Cherchez la fiche, puis cliquez sur la bonne : catégorie, genres et description se remplissent.
                </p>
            </div>

            <?php
            // Correspondances proposées pour le titre lu dans le .torrent.
            // Le service externe reçoit le titre : la note le dit, le membre
            // garde la main, et rien n'est journalisé (Zero Log).
            ?>
            <div class="suggest" data-suggestions hidden>
                <p class="suggest__note" data-suggest-note></p>
                <ul class="suggest__list" data-suggest-list></ul>
            </div>


            <?php
            // Dernier mot sur l'œuvre associée. Vide, la correspondance
            // trouvée automatiquement s'applique comme avant : ce champ n'est
            // là que pour les cas où elle se trompe.
            ?>
            <details class="field tmdb-link" <?= trim((string) ($old['tmdb_url'] ?? '')) !== '' ? 'open' : '' ?>>
                <summary class="tmdb-link__summary">J’ai déjà le lien de la fiche</summary>
                <label class="field__label" for="tmdb_url">Lien TMDB</label>
                <input class="field__input" id="tmdb_url" type="text" name="tmdb_url" maxlength="255"
                       value="<?= e((string) ($old['tmdb_url'] ?? '')) ?>"
                       placeholder="https://www.themoviedb.org/movie/603">
                <p class="field__hint">
                    Facultatif. Si la correspondance trouvée automatiquement n’est pas la bonne,
                    collez ici le lien de la fiche TMDB : c’est lui qui fera foi.
                </p>
            </details>

            <div class="field">
                <label class="field__label" for="category_id">Catégorie <span class="field__required">*</span></label>
                <select class="field__input field__input--select" id="category_id" name="category_id"
                        required data-category-select>
                    <option value="">Choisissez une catégorie…</option>
                    <?php foreach ($categories as $categorie) : ?>
                        <option value="<?= e($categorie['id']) ?>"
                                data-slug="<?= e($categorie['slug']) ?>"
                                <?= (int) ($old['category_id'] ?? 0) === (int) $categorie['id'] ? 'selected' : '' ?>>
                            <?= e($categorie['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="field__hint">
                    Le reste — qualité, source, langue, genre — se précise juste
                    en dessous, une fois la catégorie choisie.
                </p>
            </div>
        </section>

        <?php
        // Un panneau par catégorie, tous rendus, un seul visible : le
        // formulaire reste utilisable sans JavaScript (tous les panneaux
        // s'affichent), et le script ne fait que masquer ce qui ne concerne
        // pas la catégorie choisie.
        ?>
        <section class="upload__section" data-attribute-panels>
            <h2 class="upload__section-title">Les détails</h2>

            <p class="field__hint" data-attribute-placeholder>
                Choisissez d’abord une catégorie.
            </p>

            <?php foreach ($categories as $categorie) : ?>
                <?php $groupes = $attributsParCategorie[(int) $categorie['id']] ?? []; ?>
                <?php if ($groupes === []) : ?>
                    <?php continue; ?>
                <?php endif; ?>

                <div class="attrs" data-attribute-panel="<?= e($categorie['id']) ?>" hidden>
                    <?php foreach ($groupes as $groupe) : ?>
                        <?php
                        $coches = array_map('intval', (array) ($anciensAttributs[$groupe['slug']] ?? []));
                        ?>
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
                                            <?= in_array((int) $valeur['id'], $coches, true) ? 'checked' : '' ?>>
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
                // Pas de brouillon ici : sur le forum il rattrape un message
                // perdu, mais sur une page d'upload il rappelle la description
                // du torrent précédent au moment d'en publier un autre — et
                // une description qui n'est pas la sienne passe inaperçue.
                // Les images d'une fiche passent par les captures d'écran, qui
                // ont leur propre dépôt et leurs propres règles : la barre
                // d'outils n'ouvre donc pas celui du forum.
                'allowUpload' => false,
                'attributes' => [
                    'minlength' => '20',
                    'maxlength' => '20000',
                    'placeholder' => 'Source, qualité, langues et sous-titres, encodage, contenu…',
                ],
                'errors' => $errors ?? [],
                'old' => $old ?? [],
            ]) ?>
        </section>

        <section class="upload__section">
            <h2 class="upload__section-title">Les options</h2>

            <label class="toggle">
                <input type="checkbox" name="is_exclusive" value="1"
                       <?= ($old['is_exclusive'] ?? null) === '1' ? 'checked' : '' ?>>
                <span class="toggle__track" aria-hidden="true"></span>
                <span class="toggle__label">Exclusivité Veldra</span>
            </label>
            <p class="field__hint">
                À cocher seulement si la release a été encodée, montée ou produite
                ici et ne se trouve nulle part ailleurs.
            </p>

            <?php if ($options['canFreeleech']) : ?>
                <label class="toggle">
                    <input type="checkbox" name="is_freeleech" value="1"
                           <?= ($old['is_freeleech'] ?? null) === '1' ? 'checked' : '' ?>>
                    <span class="toggle__track" aria-hidden="true"></span>
                    <span class="toggle__label">Freeleech</span>
                </label>
                <p class="field__hint">Le téléchargement ne comptera pas dans le ratio.</p>
            <?php endif; ?>
        </section>

        <div class="form-actions">
            <button class="button button--primary" type="submit" data-publish-button>
                <?= $view->include('components.icon', ['name' => 'upload', 'class' => 'button__icon']) ?>
                <?= $options['canPublishDirectly'] ? 'Publier' : 'Envoyer pour validation' ?>
            </button>
        </div>
    </form>

    <dialog class="confirm-publish" data-confirm-publish>
        <form method="dialog" class="confirm-publish__form">
            <header class="confirm-publish__header">
                <h2 class="confirm-publish__title">Confirmer la publication</h2>
                <button class="confirm-publish__close" type="button" data-confirm-cancel aria-label="Fermer">
                    <?= $view->include('components.icon', ['name' => 'close', 'class' => 'button__icon']) ?>
                </button>
            </header>

            <div class="confirm-publish__body" data-confirm-summary></div>

            <div class="confirm-publish__actions">
                <button class="button button--ghost" type="button" data-confirm-cancel>
                    Annuler
                </button>
                <button class="button button--primary" type="button" data-confirm-accept>
                    <?= $view->include('components.icon', ['name' => 'check', 'class' => 'button__icon']) ?>
                    Confirmer
                </button>
            </div>
        </form>
    </dialog>

    <aside class="upload__aside">
        <section class="card">
            <header class="card__header">
                <h2 class="card__title">Avant d’envoyer</h2>
            </header>

            <ul class="settings__list">
                <li>Créez le .torrent avec l’annonce d’Veldra et l’option <strong>privé</strong>.</li>
                <li>Vérifiez qu’aucune release identique n’existe déjà : les doublons sont refusés.</li>
                <li>Décrivez la source et la qualité — c’est ce qui distingue une release soignée.</li>
                <li>Restez en seed : une release sans seedeur ne sert personne.</li>
            </ul>
        </section>

        <section class="card torrent-files-card" data-torrent-files hidden>
            <header class="card__header">
                <h2 class="card__title">Contenu du torrent</h2>
            </header>
            <div class="torrent-files"></div>
        </section>

        <?php if ($unpublished !== []) : ?>
            <?php $enAttente = array_filter($unpublished, static fn (array $envoi): bool => ($envoi['status'] ?? '') === 'pending'); ?>
            <section class="card" id="mes-envois">
                <header class="card__header">
                    <h2 class="card__title">Vos derniers envois</h2>
                    <a class="button button--ghost button--small" href="/mes-envois">Voir tous mes envois</a>
                    <?php if (count($enAttente) > 1) : ?>
                        <a class="button button--ghost button--small" href="/upload/en-attente/archive">
                            Tout télécharger (<?= count($enAttente) ?> .torrent)
                        </a>
                    <?php endif; ?>
                </header>

                <ul class="upload__queue">
                    <?php foreach ($unpublished as $envoi) : ?>
                        <li class="upload__queue-item">
                            <a class="upload__queue-title" href="/torrents/<?= e($envoi['id']) ?>/modifier"><?= e($envoi['title']) ?></a>
                            <span class="upload__queue-meta">
                                <?= e($envoi['category_name']) ?> ·
                                <?= e(short_date($envoi['created_at'] ?? null)) ?>
                            </span>
                            <?php
                            $status = $envoi['status'] === 'pending'
                                ? ($publicationSeeds[(int) $envoi['id']] ?? 'unknown')
                                : 'removed';
                            [$label, $tone] = match ($status) {
                                'seed' => ['Seed confirmé — En attente de validation', 'success'],
                                'no_seed' => ['Non seedé — Validation bloquée', 'warning'],
                                'removed' => ['Refusé ou retiré', 'danger'],
                                default => ['Vérification du seed indisponible', 'neutral'],
                            };
                            ?>
                            <?= $view->include('components.badge', ['label' => $label, 'tone' => $tone]) ?>
                            <?php if ($status === 'no_seed') : ?>
                                <span class="upload__queue-meta">Dans votre client BitTorrent, vérifiez que les fichiers sont à 100 %, démarrez le partage et vérifiez que le tracker Veldra est fonctionnel.</span>
                            <?php endif; ?>
                            <?php if ($envoi['status'] === 'pending') : ?>
                                <a class="button button--ghost button--small" href="/upload/en-attente/<?= e($envoi['id']) ?>/telecharger">
                                    Télécharger le .torrent
                                </a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </aside>
</div>
<?php $view->stop(); ?>
