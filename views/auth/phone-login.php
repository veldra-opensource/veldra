<?php

declare(strict_types=1);

/**
 * Connexion avec le téléphone : QR code à confirmer dans l'application.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $qr SVG produit par AtlasTorrent\Support\QrCode (balises fixes).
 * @var int $minutes
 * @var string|null $number Nombre à confirmer dans l'application, si exigé.
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card">
    <h1 class="auth-card__title">Connexion avec le téléphone</h1>
    <p class="auth-card__subtitle">
        Ouvrez l'application Veldra, choisissez « Connexion au site » et
        scannez ce code. Il est valable <?= e((string) $minutes) ?> minutes.
    </p>

    <?php if ($number !== null) : ?>
        <p class="auth-card__subtitle">
            L'application vous demandera ce nombre : <strong><?= e($number) ?></strong>.
            Ne scannez ce code que si vous l'avez vous-même affiché.
        </p>
    <?php endif; ?>

    <div class="auth-card__qr" id="phone-login" data-status-url="/connexion/telephone/etat">
        <?= $qr ?>
    </div>
    <p class="auth-card__note" id="phone-login-message" role="status" aria-live="polite"></p>

    <p class="auth-card__footer">
        La fonction doit avoir été activée dans Paramètres → Sécurité.
        <a href="/connexion">Utiliser mon mot de passe</a>
    </p>
</section>
<?php $view->stop(); ?>

