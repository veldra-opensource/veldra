<?php

declare(strict_types=1);

/**
 * Formulaire de connexion.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $csrfToken
 * @var string $migrationUrl Adresse HTTPS de la page de migration (vide : pas de lien).
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card">
    <h1 class="auth-card__title">Connexion</h1>
    <p class="auth-card__subtitle">Renseignez votre pseudo et votre mot de passe.</p>

    <?php if ($previewUser ?? false) : ?>
        <div class="auth-card__preview">
            <p class="auth-card__preview-title">Compte de démonstration</p>
            <dl class="auth-card__preview-creds">
                <dt>Pseudo</dt><dd>Test</dd>
                <dt>Mot de passe</dt><dd>12345678</dd>
            </dl>
            <p class="auth-card__preview-note">Ce compte est en lecture seule.</p>
        </div>
    <?php endif; ?>

    <?php if (($cookiesBloques ?? false) === true) : ?>
        <?php
        // Le membre vient d'être renvoyé ici parce que son cookie de session
        // n'est jamais revenu. Lui dire de recharger ne servirait à rien : il
        // tournerait en rond, c'est ce qui est arrivé.
        ?>
        <div class="alert alert--danger" role="alert">
            <p>Votre navigateur n’a pas renvoyé son cookie de session, la connexion ne peut donc pas aboutir.</p>
            <ul>
                <li>Autorisez les cookies pour veldra.cc.</li>
                <li>Si vous êtes arrivé par un lien d’une application (Facebook, Messenger), ouvrez
                    plutôt <strong>veldra.cc</strong> dans votre navigateur habituel.</li>
                <li>En navigation privée, certains réglages bloquent les cookies : essayez une fenêtre ordinaire.</li>
            </ul>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="/connexion">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.field', [
            'name' => 'username',
            'label' => 'Pseudo',
            'required' => true,
            'autofocus' => true,
            'attributes' => ['maxlength' => 32, 'autocomplete' => 'username'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'password',
            'label' => 'Mot de passe',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'current-password'],
        ]) ?>

        <label class="field">
            <span><input type="checkbox" name="remember" value="1"> Rester connecté pendant 30 jours</span>
            <small>Uniquement sur un appareil personnel.</small>
        </label>
        <button class="button button--primary button--block" type="submit">Se connecter</button>
    </form>

    <div class="auth-card__footer">
        <p class="auth-card__recovery">
            <a href="/connexion/telephone">Se connecter avec mon téléphone</a>
        </p>
        <p class="auth-card__recovery">
            <a href="/compte-inaccessible">Mot de passe oublié ?</a>
        </p>

        <?php // Le lien disparaît quand les inscriptions sont fermées : mener à
              // une porte close est une impasse, pas une information. ?>
        <?php if ($registrationOpen ?? true) : ?>
            Pas encore de compte ? <a href="/inscription">Créer un compte</a>
            <?php if ($inviteOnly ?? false) : ?>
                <span class="auth-card__note">Une invitation est nécessaire.</span>
            <?php endif; ?>
        <?php else : ?>
            Les inscriptions sont fermées pour le moment.
        <?php endif; ?>

        <?php if (($migrationUrl ?? '') !== '') : ?>
            <p class="auth-card__migration">
                <a href="<?= e($migrationUrl) ?>" rel="noopener noreferrer">Migrer mon ancien compte</a>
            </p>
        <?php endif; ?>
    </div>
</section>
<?php $view->stop(); ?>
