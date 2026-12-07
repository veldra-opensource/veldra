<?php

declare(strict_types=1);

/**
 * Réinitialisation du mot de passe.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $csrfToken
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card auth-card--wide">
    <h1 class="auth-card__title">Nouveau mot de passe</h1>
    <p class="auth-card__subtitle">
        Prouvez que le compte est le vôtre avec l’un des codes de récupération
        reçus à l’inscription.
    </p>

    <form class="form" method="post" action="/mot-de-passe-oublie" autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.field', [
            'name' => 'username',
            'label' => 'Pseudo',
            'required' => true,
            'autofocus' => true,
            'attributes' => ['maxlength' => 32, 'autocomplete' => 'username'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'proof',
            'label' => 'Code de récupération',
            'type' => 'password',
            'required' => true,
            'hint' => 'Un code de récupération ne sert qu’une fois : il sera consommé.',
            'attributes' => ['maxlength' => 120, 'autocomplete' => 'off'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'password',
            'label' => 'Nouveau mot de passe',
            'type' => 'password',
            'required' => true,
            'hint' => 'Au moins 12 caractères. Une phrase est plus sûre et plus facile à retenir.',
            'attributes' => ['autocomplete' => 'new-password'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'password_confirmation',
            'label' => 'Confirmer le mot de passe',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'new-password'],
        ]) ?>

        <div class="form-actions">
            <button class="button button--primary" type="submit">Changer le mot de passe</button>
        </div>
    </form>

    <div class="auth-card__footer">
        <a href="/compte-inaccessible">Retour</a>
    </div>
</section>
<?php $view->stop(); ?>
