<?php

declare(strict_types=1);

/**
 * Aiguillage de la récupération de compte.
 *
 * @var AtlasTorrent\Core\View\View $view
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card auth-card--wide">
    <h1 class="auth-card__title">Compte inaccessible</h1>
    <p class="auth-card__subtitle">
        <?= e($siteName ?? 'Veldra') ?> ne demande aucune adresse email :
        il n’existe donc pas de lien de réinitialisation à vous envoyer. La
        récupération se fait avec ce dont vous vous souvenez encore.
    </p>

    <ul class="recovery-choices">
        <li class="recovery-choice">
            <h2 class="recovery-choice__title">J’ai perdu mon mot de passe</h2>
            <p class="recovery-choice__text">
                L’un de vos codes de récupération, reçus à l’inscription, suffit à
                en choisir un nouveau.
            </p>
            <a class="button button--primary button--small" href="/mot-de-passe-oublie">Réinitialiser</a>
        </li>

        <li class="recovery-choice recovery-choice--last">
            <h2 class="recovery-choice__title">J’ai tout perdu</h2>
            <p class="recovery-choice__text">
                Ni mot de passe, ni code de récupération : seul
                le staff peut encore vous aider. Il vérifiera que le compte est
                bien le vôtre avant d’agir.
            </p>
            <a class="button button--ghost button--small" href="/contacter-le-staff">Contacter le staff</a>
        </li>
    </ul>

    <div class="auth-card__footer">
        <a href="/connexion">Retour à la connexion</a>
    </div>
</section>
<?php $view->stop(); ?>
