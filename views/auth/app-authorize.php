<?php

declare(strict_types=1);

/**
 * Consentement « Se connecter avec Veldra » pour une application de bureau.
 *
 * L'application n'a vu pas le mot de passe : le membre s'est
 * connecté ici même. Accepter crée un jeton limité à ce qui est listé,
 * révocable à tout moment depuis Paramètres › Accès.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $csrfToken
 * @var string $clientId
 * @var string $clientName
 * @var string $challenge
 * @var array<int, string> $scopeLabels
 * @var string $username
 * @var int $tokenCount
 * @var int $maxTokens
 * @var int $minutes
 */

$view->extend('layouts.auth');
$view->start('content');
$action = '/application/' . rawurlencode($clientId) . '/autoriser/' . rawurlencode($challenge);
?>
<section class="auth-card">
    <h1 class="auth-card__title">Autoriser <?= e($clientName) ?> ?</h1>
    <p class="auth-card__subtitle">
        <?= e($clientName) ?> demande à agir au nom de
        <strong><?= e($username) ?></strong>.
    </p>

    <div class="app-consent">
        <p class="app-consent__label">Si vous acceptez, un jeton d’API sera créé avec ces seuls droits :</p>
        <ul class="app-consent__scopes">
            <?php foreach ($scopeLabels as $label) : ?>
                <li><?= e($label) ?></li>
            <?php endforeach; ?>
        </ul>
        <p class="app-consent__note">
            L’application ne connaît ni votre mot de passe.
            Vous pourrez retirer cet accès à tout moment dans
            <a href="/parametres/acces">Paramètres › Accès</a>.
        </p>
        <?php if ($tokenCount >= $maxTokens) : ?>
            <p class="app-consent__warning">
                Vous avez déjà <?= (int) $tokenCount ?> jetons actifs, le maximum.
                Révoquez-en un dans <a href="/parametres/acces">Paramètres › Accès</a> avant d’accepter.
            </p>
        <?php endif; ?>
    </div>

    <form class="form app-consent__actions" method="post" action="<?= e($action) ?>">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <button class="button button--primary button--block" type="submit" name="decision" value="accepter">
            Autoriser <?= e($clientName) ?>
        </button>
        <button class="button button--ghost button--block" type="submit" name="decision" value="refuser">
            Refuser
        </button>
    </form>

    <div class="auth-card__footer">
        Si vous n’êtes pas à l’origine de cette demande, refusez-la.
        Le code délivré n’est valable que <?= (int) $minutes ?> minutes.
    </div>
</section>
<?php $view->stop(); ?>
