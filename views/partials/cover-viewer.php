<?php

declare(strict_types=1);

/**
 * Pochette agrandie d'un torrent, au toucher.
 *
 * Fenêtre unique partagée par toutes les cartes de la page (comme la fiche
 * technique) : <dialog> apporte la touche Échap, le clic sur le fond et le
 * retour du focus. Le script ne fait que lui donner l'image.
 *
 * @var AtlasTorrent\Core\View\View $view
 */
?>
<dialog class="cover-viewer" data-cover-viewer aria-label="Pochette agrandie">
    <img class="cover-viewer__image" src="" alt="" data-cover-image>
    <p class="cover-viewer__title" data-cover-title></p>
    <button class="button cover-viewer__close" type="button" data-cover-close>Fermer</button>
</dialog>
