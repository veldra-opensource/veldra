<?php

declare(strict_types=1);

/**
 * Réglages — double authentification par application (TOTP).
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var bool $enrolled
 * @var bool $required
 * @var bool $needsRecoveryCode
 * @var string|null $pendingSecret
 * @var string|null $qr
 * @var string $retour
 * @var string $section
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<section class="card settings__card">
    <h3 class="settings__section">Double authentification</h3>

    <?php if ($required) : ?>
        <div class="alert alert--warning" role="alert">
            Vos droits (administration, modération ou staff) exigent la double
            authentification : elle est <strong>obligatoire</strong> pour les exercer.
        </div>
    <?php endif; ?>

    <?php if ($enrolled) : ?>
        <p class="settings__note">
            La double authentification est <strong>activée</strong>. Un code à six
            chiffres, renouvelé toutes les 30 secondes par votre application
            d'authentification, est demandé avant les actions sensibles.
        </p>

        <?php if (!$required) : ?>
            <form class="form" method="post" action="/parametres/double-authentification/desactiver"
                  data-confirm="Désactiver la double authentification ?" autocomplete="off">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <?= $view->include('components.field', [
                    'name' => 'current_password',
                    'label' => 'Mot de passe actuel',
                    'type' => 'password',
                    'required' => true,
                    'attributes' => ['autocomplete' => 'current-password'],
                ]) ?>
                <div class="form-actions">
                    <button class="button button--ghost" type="submit">Désactiver</button>
                </div>
            </form>
        <?php endif; ?>
    <?php elseif ($pendingSecret !== null) : ?>
        <p class="settings__note">
            1. Scannez ce QR code avec votre application d'authentification
            (Aegis, Google Authenticator, 2FAS, Bitwarden…).<br>
            2. Saisissez le code à six chiffres qu'elle affiche pour confirmer.
        </p>

        <?php if ($qr !== null) : ?>
            <div class="settings__qr">
                <?php /* SVG produit par AtlasTorrent\Support\QrCode : chiffres et balises fixes uniquement. */ ?>
                <?= $qr ?>
            </div>
        <?php endif; ?>

        <p class="settings__note">
            Sans caméra, saisissez cette clé à la main :
            <code><?= e(trim(chunk_split($pendingSecret, 4, ' '))) ?></code>
        </p>

        <form class="form" method="post" action="/parametres/double-authentification/confirmer" autocomplete="off">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="retour" value="<?= e($retour) ?>">
            <?= $view->include('components.field', [
                'name' => 'code',
                'label' => 'Code à six chiffres',
                'required' => true,
                'autofocus' => true,
                'attributes' => ['inputmode' => 'numeric', 'maxlength' => 7, 'autocomplete' => 'one-time-code'],
            ]) ?>
            <div class="form-actions">
                <button class="button button--primary" type="submit">Activer</button>
            </div>
        </form>
    <?php else : ?>
        <p class="settings__note">
            Elle ajoute un code temporaire, généré par une application sur votre
            téléphone, à vos droits sensibles. Si vous perdez le téléphone, un
            propriétaire du site peut la réinitialiser.
        </p>

        <form class="form" method="post" action="/parametres/double-authentification/demarrer" autocomplete="off">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="retour" value="<?= e($retour) ?>">
            <?= $view->include('components.field', [
                'name' => 'current_password',
                'label' => 'Mot de passe actuel',
                'type' => 'password',
                'required' => true,
                'attributes' => ['autocomplete' => 'current-password'],
            ]) ?>
            <?php if ($needsRecoveryCode) : ?>
                <?= $view->include('components.field', [
                    'name' => 'recovery_code',
                    'label' => 'Un de vos codes de récupération',
                    'required' => true,
                    'hint' => 'Avec vos droits, le mot de passe seul ne suffit pas à lier un téléphone. '
                        . 'Le code saisi est consommé. Plus de code ? Demandez-en un à un administrateur.',
                    'attributes' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
                ]) ?>
            <?php endif; ?>
            <div class="form-actions">
                <button class="button button--primary" type="submit">Activer la double authentification</button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php
echo $view->include('settings.partials.layout', [
    'heading' => 'Double authentification',
    'intro' => 'Un second facteur sur votre téléphone, obligatoire pour le staff.',
    'section' => $section,
    'body' => ob_get_clean(),
]);

$view->stop();
