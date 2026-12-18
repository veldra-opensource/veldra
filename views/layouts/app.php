<?php

declare(strict_types=1);

/**
 * Ossature de l'espace connecté.
 *
 * Barre latérale, barre supérieure, contenu. Aucune page ne compose son propre
 * en-tête : tout passe par ce layout (règles du projet).
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $title
 * @var string $active Identifiant de l'entrée de navigation en cours.
 */
?>
<!DOCTYPE html>
<?php
/**
 * Le thème et la densité sont posés par le serveur : appliqués par le
 * navigateur après coup, ils produiraient un clignotement à chaque page.
 * Le sombre est le défaut ; « auto » laisse la main au script, qui suivra la
 * préférence système uniquement si le membre l'a explicitement choisi.
 */
$prefs = $displayPreferences ?? [];
$theme = ($prefs['theme'] ?? 'dark') === 'auto' ? 'dark' : (string) ($prefs['theme'] ?? 'dark');
?>
<html lang="fr"
      data-theme="<?= e($theme) ?>"
      <?php if (($prefs['theme'] ?? 'dark') === 'auto') : ?>data-theme-auto<?php endif; ?>
      <?php if ($prefs['compact'] ?? false) : ?>data-compact<?php endif; ?>
      <?php if ($prefs['reduceMotion'] ?? false) : ?>data-reduce-motion<?php endif; ?>
      data-chat-default-size="<?= e($prefs['chatSize'] ?? 'max') ?>"
      <?php if (($prefs['chatAlerts'] ?? false) && ($prefs['showChat'] ?? true)) : ?>data-chat-alerts<?php endif; ?>
      <?php if (!($prefs['listCovers'] ?? false)) : ?>data-no-list-covers<?php endif; ?>
      <?php if (!($prefs['showChat'] ?? true)) : ?>data-hide-chat<?php endif; ?>>
<?= $view->include('partials.head', ['title' => $title ?? null]) ?>
<body class="app">
    <?php if (!($hideBackdropDragon ?? false)) : ?>
        <!-- Décor purement présentationnel : masqué aux technologies d'assistance. -->
        <div class="app-backdrop" aria-hidden="true">
            <?= $view->include('partials.dragon') ?>
        </div>
    <?php endif; ?>

    <a class="skip-link" href="#contenu">Aller au contenu</a>

    <?php
    // Sans barre latérale, la grille à deux colonnes laisserait le contenu
    // dans la colonne étroite qui lui était réservée.
    $sansBarre = ($currentUser ?? null) === null;
    ?>
    <div class="shell<?= $sansBarre ? ' shell--bare' : '' ?>">
        <?= $view->include('partials.sidebar', ['active' => $active ?? '']) ?>

        <div class="shell__main">
            <?= $view->include('partials.topbar', ['active' => $active ?? '']) ?>

            <main class="page" id="contenu">
                <?= $view->include('partials.alerts') ?>
                <?= $view->section('content') ?>
            </main>
        </div>
        <div class="scrim" data-sidebar-scrim hidden></div>

        <?php
        // Dans la grille du site et non à côté : c'est elle qui fixe le niveau
        // d'empilement. Posé dehors, le chat passait devant toute la grille,
        // menus de la barre du haut compris.
        ?>
        <?php if (($currentUser ?? null) !== null) : ?>
            <?= $view->include('partials.global-chat') ?>
        <?php endif; ?>
    </div>

    <?php
    // Fenêtre unique, partagée par toutes les cartes de la page : <dialog>
    // apporte la touche Échap, le clic sur le fond et le retour du focus sans
    // qu'on ait à les réécrire.
    ?>
    <dialog class="nfo-modal" data-nfo-modal aria-labelledby="nfo-modal-titre">
        <header class="nfo-modal__head">
            <h2 class="nfo-modal__title" id="nfo-modal-titre" data-nfo-title>Fiche technique</h2>
            <span class="nfo__badge" data-nfo-generated hidden>reconstituée</span>

            <button class="nfo-modal__close" type="button" data-nfo-close aria-label="Fermer">
                <?= $view->include('components.icon', ['name' => 'close', 'class' => 'button__icon']) ?>
            </button>
        </header>

        <pre class="nfo" data-nfo-body tabindex="0"></pre>
    </dialog>

    <?= $view->include('partials.cover-viewer') ?>

    <?= $view->include('partials.app-invite') ?>

    <script src="<?= e(versioned_asset('/assets/js/main.js')) ?>" type="module"></script>
    <script src="<?= e(versioned_asset('/assets/js/registration-credentials.js')) ?>" type="module"></script>
    <?php $pushVersion = filemtime(__DIR__ . '/../../public/assets/js/push.js'); ?>
    <script src="/assets/js/push.js?v=<?= (int) $pushVersion ?>" type="module"></script>
    <?php if (!($hideBackdropDragon ?? false)) : ?>
        <?php $dragonVersion = filemtime(__DIR__ . '/../../public/assets/js/dragon.js'); ?>
        <script src="/assets/js/dragon.js?v=<?= (int) $dragonVersion ?>" type="module"></script>
    <?php endif; ?>
    <?= $view->section('scripts') ?>
</body>
</html>
