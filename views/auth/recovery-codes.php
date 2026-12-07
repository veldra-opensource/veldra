<?php

declare(strict_types=1);

/**
 * Codes de récupération, affichés une seule fois.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, string> $codes
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card auth-card--wide">
    <h1 class="auth-card__title">Conservez ces codes</h1>

    <div class="alert alert--warning" role="alert">
        Cette page ne sera plus jamais affichée. Sans adresse email, ces codes sont
        le seul moyen de récupérer votre compte si vous perdez votre mot de passe.
    </div>

    <ul class="recovery-codes">
        <?php foreach ($codes as $code) : ?>
            <li class="recovery-codes__item"><?= e($code) ?></li>
        <?php endforeach; ?>
    </ul>

    <p class="auth-card__subtitle">
        Chaque code ne fonctionne qu'une fois. Notez-les sur papier ou rangez-les
        dans un gestionnaire de mots de passe.
    </p>

    <div class="credential-export" data-credential-export-confirmed="<?= e($credentialExportId ?? '') ?>">
        <p class="credential-export__note">Si le téléchargement des identifiants est indisponible, conservez le pseudo et le mot de passe que vous avez saisis.</p>
    </div>

    <form class="form" method="post" action="/inscription/codes-de-recuperation">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <div class="field field--checkbox">
            <input class="field__checkbox" type="checkbox" id="champ-saved" name="saved" value="1" required>
            <label class="field__label" for="champ-saved">
                J'ai conservé mes codes de récupération en lieu sûr.
            </label>
        </div>
        <button class="button button--primary button--block" type="submit">Aller à la connexion</button>
    </form>
</section>
<?php $view->stop(); ?>
