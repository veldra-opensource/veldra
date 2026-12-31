<?php

declare(strict_types=1);

/**
 * Éditeur Markdown réutilisable.
 *
 * Le rendu est réalisé côté serveur uniquement (aperçu en direct via
 * /forum/apercu) : aucun rendu Markdown côté navigateur n'est autorisé
 * (SECURITY.md). La barre d'outils insère du Markdown dans le textarea, rien
 * de plus.
 *
 * Les images sont déposées sur le serveur (AJAX, voir ForumAttachmentController)
 * puis insérées comme pièce jointe `/uploads/forum/…`. Les vidéos sont insérées
 * comme `![video](url)` : seules les plateformes de la liste fermée de
 * VideoEmbed sont rendues en iframe.
 *
 * Un brouillon est conservé en localStorage sous data-draft-key et restauré
 * tant que le formulaire n'a pas été soumis avec succès.
 *
 * @var string $name
 * @var string $label
 * @var string|null $value
 * @var string|null $hint
 * @var string|null $draftKey
 * @var string $previewUrl
 * @var string $uploadUrl
 * @var bool $allowUpload
 * @var int $rows
 * @var array<string, array<int, string>> $errors
 * @var array<string, mixed> $old
 */

$draftKey ??= '';
$previewUrl ??= '/forum/preview';
$uploadUrl ??= '/forum/attachments/depot';
$allowUpload ??= true;
$rows ??= 10;
$fileId = 'champ-' . preg_replace('/[^a-z0-9_-]/i', '-', $name) . '-fichier';
?>
<div
    class="editor"
    data-editor
    data-draft-key="<?= e($draftKey) ?>"
    data-preview-url="<?= e($previewUrl) ?>"
    data-upload-url="<?= e($uploadUrl) ?>"
>
    <div class="editor__toolbar" role="toolbar" aria-label="Mise en forme Markdown">
        <button type="button" class="editor__btn" data-editor-action="bold" title="Gras">B</button>
        <button type="button" class="editor__btn" data-editor-action="italic" title="Italique">I</button>
        <button type="button" class="editor__btn" data-editor-action="strike" title="Barré">S</button>
        <span class="editor__spacer" aria-hidden="true"></span>
        <button type="button" class="editor__btn" data-editor-action="heading" title="Titre">H</button>
        <button type="button" class="editor__btn" data-editor-action="list-ul" title="Liste à puces">• liste</button>
        <button type="button" class="editor__btn" data-editor-action="list-ol" title="Liste numérotée">1. liste</button>
        <button type="button" class="editor__btn" data-editor-action="quote" title="Citation">❞</button>
        <button type="button" class="editor__btn" data-editor-action="left" title="Aligner à gauche">gauche</button>
        <button type="button" class="editor__btn" data-editor-action="center" title="Centrer le texte">centré</button>
        <button type="button" class="editor__btn" data-editor-action="right" title="Aligner à droite">droite</button>
        <select class="editor__btn editor__select" data-editor-style aria-label="Couleur du texte" title="Couleur du texte">
            <option value="">Couleur</option>
            <?php foreach (\AtlasTorrent\Core\Text\MarkdownStyle::COLORS as $style) : ?>
                <option value="<?= e($style) ?>"><?= e(\AtlasTorrent\Core\Text\MarkdownStyle::LABELS[$style]) ?></option>
            <?php endforeach; ?>
        </select>
        <select class="editor__btn editor__select" data-editor-style aria-label="Taille ou soulignement" title="Taille ou soulignement">
            <option value="">Style</option>
            <?php foreach (\AtlasTorrent\Core\Text\MarkdownStyle::FORMATS as $style) : ?>
                <option value="<?= e($style) ?>"><?= e(\AtlasTorrent\Core\Text\MarkdownStyle::LABELS[$style]) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="editor__btn" data-editor-action="gallery" title="Images côte à côte : une image par ligne">galerie</button>
        <button type="button" class="editor__btn" data-editor-action="spoiler" title="Texte caché à déplier">spoiler</button>
        <span class="editor__spacer" aria-hidden="true"></span>
        <button type="button" class="editor__btn" data-editor-action="code" title="Code">code</button>
        <button type="button" class="editor__btn" data-editor-action="link" title="Lien">lien</button>
        <button type="button" class="editor__btn" data-editor-action="mention" title="Mentionner @pseudo">@</button>
        <span class="editor__spacer" aria-hidden="true"></span>
        <?php if ($allowUpload) : ?>
            <label class="editor__btn" for="<?= e($fileId) ?>" title="Insérer une image">Image</label>
            <input type="file" class="editor__file" id="<?= e($fileId) ?>" accept="image/jpeg,image/png,image/gif,image/webp" data-editor-file hidden>
        <?php endif; ?>
        <button type="button" class="editor__btn" data-editor-action="video" title="Intégrer une vidéo">Vidéo</button>
        <span class="editor__spacer" aria-hidden="true"></span>
        <button type="button" class="editor__btn editor__btn--preview" data-editor-preview aria-pressed="false" title="Afficher ou cacher l'aperçu en direct">Aperçu</button>
    </div>

    <?php
    $type = 'textarea';
    include __DIR__ . '/field.php';
    ?>

    <div class="editor__preview" hidden aria-live="polite"></div>
    <p class="editor__status" hidden aria-live="polite"></p>
    <p class="editor__draft" hidden>Brouillon restauré depuis votre session.</p>
</div>
