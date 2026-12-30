<?php

declare(strict_types=1);

/**
 * Nouveau message : un ou plusieurs destinataires, objet optionnel, contenu.
 *
 * Plusieurs pseudos créent d'emblée un groupe : c'est le même formulaire, sans
 * écran séparé « créer un groupe » à maintenir en double.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var callable(string): bool $can
 */

$view->extend('layouts.app');
$view->start('content');
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/messages">Messages</a>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current">Nouveau message</span>
</nav>

<header class="page__header">
    <h1 class="page__title">Nouveau message</h1>
</header>

<form method="post" action="/messages/stocker">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

    <?= $view->include('components.field', [
        'name' => 'recipients',
        'label' => 'Destinataires',
        'value' => ($prefilledRecipient ?? '') !== '' ? $prefilledRecipient : null,
        'hint' => 'Un ou plusieurs pseudos, séparés par une virgule. Plusieurs destinataires créent un groupe.',
        'required' => true,
        'autofocus' => true,
        'attributes' => ['maxlength' => 700, 'autocomplete' => 'off'],
    ]) ?>

    <?= $view->include('components.field', [
        'name' => 'subject',
        'label' => 'Objet',
        'hint' => 'Optionnel : sans objet, la conversation porte le nom des participants.',
    ]) ?>

    <?= $view->include('components.editor', [
        'name' => 'content',
        'label' => 'Votre message',
        'hint' => 'Markdown accepté : **gras**, *italique*, ~~barré~~, `code`, liens, images, alignement, couleurs, tailles et spoiler.',
        'required' => true,
        'draftKey' => 'messages-new',
        'previewUrl' => '/messages/preview',
        'uploadUrl' => '/messages/attachments/depot',
        'allowUpload' => $can('message.attach'),
    ]) ?>

    <div class="form-actions">
        <a class="button button--ghost" href="/messages">Annuler</a>
        <button class="button button--primary" type="submit">Envoyer</button>
    </div>
</form>
<?php $view->stop(); ?>
