<?php

declare(strict_types=1);

/**
 * Re-vérification en deux étapes (code TOTP) avant les routes sensibles.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $retour Chemin local vers lequel renvoyer après vérification.
 * @var string $csrfToken
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card">
    <h1 class="auth-card__title">Vérification en deux étapes</h1>
    <p class="auth-card__subtitle">
        Votre session donne accès à l'administration : saisissez le code à six chiffres
        affiché par votre application d'authentification.
    </p>

    <form class="form" method="post" action="/administration/verifier" autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="retour" value="<?= e($retour) ?>">

        <?= $view->include('components.field', [
            'name' => 'code',
            'label' => 'Code à six chiffres',
            'required' => true,
            'autofocus' => true,
            'attributes' => ['inputmode' => 'numeric', 'maxlength' => 7, 'autocomplete' => 'one-time-code'],
        ]) ?>

        <button class="button button--primary button--block" type="submit">Vérifier</button>
    </form>

    <p class="auth-card__footer">
        Téléphone perdu ? Un propriétaire du site peut réinitialiser votre double authentification.
    </p>
    <p class="auth-card__footer">
        <a href="/tableau-de-bord">Retour au tableau de bord</a>
    </p>
</section>
<?php $view->stop(); ?>
