<?php

declare(strict_types=1);

/**
 * Layout des pages d'authentification.
 *
 * Volontairement dépouillé : pas de navigation, pour que rien ne détourne du
 * formulaire.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $title
 */
?>
<!DOCTYPE html>
<html lang="fr" data-theme="dark">
<?= $view->include('partials.head', ['title' => $title ?? null]) ?>
<body class="app app--auth">
    <!-- Décor purement présentationnel : masqué aux technologies d'assistance. -->
    <div class="auth-backdrop" aria-hidden="true">
        <span class="auth-backdrop__glow auth-backdrop__glow--primary"></span>
        <span class="auth-backdrop__glow auth-backdrop__glow--accent"></span>
        <?= $view->include('partials.dragon') ?>
    </div>

    <main class="auth" id="contenu">
        <a class="auth__brand" href="/">
            <span class="auth__mark" aria-hidden="true"><svg class="brand-mark__glyph" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path class="brand-mark__v" d="M5.5 7 12 18l6.5-11"/><path class="brand-mark__spark" d="M12 3.2 13 5.6 15.4 6.6 13 7.6 12 10 11 7.6 8.6 6.6 11 5.6z"/></svg></span>
            <?= e($siteName ?? 'Veldra') ?>
        </a>

        <?= $view->include('partials.alerts') ?>
        <?= $view->section('content') ?>
    </main>

    <?= $view->include('partials.app-invite') ?>

    <script src="<?= e(versioned_asset('/assets/js/main.js')) ?>" type="module"></script>
    <script src="<?= e(versioned_asset('/assets/js/registration-credentials.js')) ?>" type="module"></script>
    <script src="<?= e(versioned_asset('/assets/js/phone-login.js')) ?>" type="module"></script>
    <?php $dragonVer = filemtime(__DIR__ . '/../../public/assets/js/dragon.js'); ?>
    <script src="<?= e(asset('/assets/js/dragon.js')) ?>?v=<?= (int) $dragonVer ?>" type="module"></script>
</body>
</html>
