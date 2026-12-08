<?php

declare(strict_types=1);

/**
 * Réglages — sécurité : mot de passe, codes de récupération, clé d'announce.
 *
 * Chaque opération exige le mot de passe actuel : une session ouverte ne suffit
 * pas à reprendre un compte.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $regenerationProof 'none', 'totp' ou 'recovery'.
 * @var AtlasTorrent\Models\User $user
 * @var int $remainingCodes
 * @var bool $phoneLogin
 * @var array<int, string>|null $newCodes
 * @var string $section
 * @var string $csrfToken
 */

use AtlasTorrent\Validators\CredentialStrength;

$view->extend('layouts.app');
$view->start('content');


ob_start();
?>
<?php if (is_array($newCodes) && $newCodes !== []) : ?>
    <section class="card settings__card settings__card--highlight">
        <h3 class="settings__section">Vos nouveaux codes de récupération</h3>

        <div class="alert alert--warning" role="alert">
            Cette liste ne sera plus jamais affichée. Les anciens codes ne valent plus rien.
        </div>

        <ul class="recovery-codes">
            <?php foreach ($newCodes as $code) : ?>
                <li class="recovery-codes__item"><?= e($code) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">Mot de passe</h3>

    <form class="form" method="post" action="/parametres/mot-de-passe" autocomplete="off" data-live-errors>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.help', [
            'title' => 'Bien choisir son mot de passe',
            'items' => [
                'Une phrase entière est plus longue à deviner et plus facile à retenir qu\'un « mot de passe » court.',
                'Aucun email n\'est lié au compte : le mot de passe ne se récupère pas. Ce sont les codes de récupération qui reprennent la main en cas d\'oubli.',
                'Les identifiants actuels restent valables : la modification ne déconnecte pas les appareils.',
            ],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'current_password',
            'label' => 'Mot de passe actuel',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'current-password'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'password',
            'label' => 'Nouveau mot de passe',
            'type' => 'password',
            'required' => true,
            'hint' => 'Au moins ' . CredentialStrength::PASSWORD_MIN . ' caractères. Une phrase est plus sûre et plus facile à retenir.',
            'attributes' => [
                'autocomplete' => 'new-password',
                'minlength' => CredentialStrength::PASSWORD_MIN,
                'data-force' => 'password',
            ],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'password_confirmation',
            'label' => 'Confirmer le nouveau mot de passe',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'new-password'],
        ]) ?>

        <div class="form-actions">
            <button class="button button--primary" type="submit">Changer le mot de passe</button>
        </div>
    </form>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Codes de récupération</h3>

    <p class="settings__note">
        Sans adresse email, ces codes sont le <strong>seul</strong> moyen de
        récupérer votre compte si vous perdez votre mot de passe. Il vous en reste <strong><?= e($remainingCodes) ?></strong>.
    </p>

    <?php if ($remainingCodes <= 2) : ?>
        <div class="alert alert--warning" role="alert">
            Il vous reste très peu de codes. Régénérez-en un nouveau lot.
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="/parametres/codes-recuperation"
          data-confirm="Générer un nouveau lot ? Vos anciens codes cesseront de fonctionner." autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.field', [
            'name' => 'current_password',
            'label' => 'Mot de passe actuel',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'current-password'],
        ]) ?>

        <?php if ($regenerationProof === 'totp') : ?>
            <?= $view->include('components.field', [
                'name' => 'proof',
                'label' => 'Code de double authentification',
                'required' => true,
                'hint' => 'Le code à six chiffres de votre application d’authentification.',
                'attributes' => ['inputmode' => 'numeric', 'maxlength' => 7, 'autocomplete' => 'one-time-code'],
            ]) ?>
        <?php elseif ($regenerationProof === 'recovery') : ?>
            <?= $view->include('components.field', [
                'name' => 'proof',
                'label' => 'Un de vos codes de récupération actuels',
                'required' => true,
                'hint' => 'Avec vos droits, le mot de passe seul ne suffit pas. Plus de code ? Demandez-en un à un administrateur.',
                'attributes' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ]) ?>
        <?php endif; ?>

        <div class="form-actions">
            <button class="button button--ghost" type="submit">Générer un nouveau lot</button>
        </div>
    </form>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Double authentification</h3>

    <p class="settings__note">
        Un code temporaire généré par une application sur votre téléphone.
        Obligatoire pour exercer des droits d'administration, de modération ou de staff.
    </p>

    <p><a class="button button--ghost" href="/parametres/double-authentification">Gérer la double authentification</a></p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Connexion avec le téléphone</h3>

    <p class="settings__note">
        Depuis la page de connexion, affichez un QR code et confirmez-le dans
        l'application Veldra, sans retaper votre mot de passe. Facultatif :
        elle est <strong><?= $phoneLogin ? 'activée' : 'désactivée' ?></strong>.
    </p>

    <form class="form" method="post" action="/parametres/connexion-telephone" autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="enabled" value="<?= $phoneLogin ? '0' : '1' ?>">
        <?= $view->include('components.field', [
            'name' => 'current_password',
            'label' => 'Mot de passe actuel',
            'type' => 'password',
            'required' => true,
            'attributes' => ['autocomplete' => 'current-password'],
        ]) ?>
        <div class="form-actions">
            <button class="button button--ghost" type="submit"><?= $phoneLogin ? 'Désactiver' : 'Activer' ?></button>
        </div>
    </form>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Clé d’announce et jetons d’API</h3>

    <p class="settings__note">
        Vos clés d’accès — celle qui identifie vos clients torrent et celles des
        applications externes — sont regroupées dans leur propre section.
    </p>

    <p><a class="button button--ghost" href="/parametres/acces">Voir mes clés d’accès</a></p>
</section>

<?php
echo $view->include('settings.partials.layout', [
    'heading' => 'Sécurité',
    'intro' => 'Chaque opération demande votre mot de passe actuel : une session ouverte ne suffit pas à reprendre un compte.',
    'section' => $section,
    'body' => ob_get_clean(),
]);

$view->stop();
