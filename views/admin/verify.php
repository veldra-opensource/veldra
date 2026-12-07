<?php

declare(strict_types=1);

/**
 * Re-vérification du mot de passe avant les routes sensibles.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $retour Chemin local vers lequel renvoyer après vérification.
 * @var string $csrfToken
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card">
    <h1 class="auth-card__title">Vérification du mot de passe</h1>
    <p class="auth-card__subtitle">
        Votre session donne accès à l'administration : confirmez votre mot
        de passe pour continuer.
    </p>

    <form class="form" method="post" action="/administration/verifier" autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="retour" value="<?= e($retour) ?>">

        <?= $view->include('components.field', [
            'name' => 'password',
            'label' => 'Mot de passe',
            'type' => 'password',
            'required' => true,
            'autofocus' => true,
            'attributes' => ['maxlength' => 255, 'autocomplete' => 'current-password'],
        ]) ?>

        <button class="button button--primary button--block" type="submit">Vérifier</button>
    </form>

    <p class="auth-card__footer">
        Mot de passe oublié ? <a href="/compte-inaccessible">Le réinitialiser</a>
    </p>
    <p class="auth-card__footer">
        <a href="/tableau-de-bord">Retour au tableau de bord</a>
    </p>
</section>
<?php $view->stop(); ?>
