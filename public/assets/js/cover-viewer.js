/**
 * Images agrandies au clic ou au toucher, dans une fenêtre <dialog> partagée.
 *
 * Trois déclencheurs, une seule fenêtre :
 *   - la pochette d'une carte de torrent (`data-cover-open`), en petit format ;
 *   - une capture d'écran de la fiche d'un torrent (`a[data-lightbox]`), en
 *     grand ; Ctrl, Maj ou Cmd gardent le lien ordinaire, ouvert à part ;
 *   - une image d'un message, d'un sujet ou d'une annonce (`img.markdown__img`),
 *     en grand, sauf si l'image est déjà un lien.
 *
 * Le grand aperçu au survol n'existe pas sur écran tactile. Le délégué unique
 * sur le document couvre aussi les éléments ajoutés après coup.
 */
export function initCoverViewer() {
    const fenetre = document.querySelector('[data-cover-viewer]');

    if (fenetre === null) {
        return;
    }

    const image = fenetre.querySelector('[data-cover-image]');
    const titre = fenetre.querySelector('[data-cover-title]');

    const ouvrir = (url, legende, grand) => {
        fenetre.classList.toggle('cover-viewer--wide', grand);
        image.src = url;
        image.alt = legende;
        titre.textContent = legende;
        fenetre.showModal();
    };

    document.addEventListener('click', (evenement) => {
        const pochette = evenement.target.closest('[data-cover-open]');

        if (pochette !== null) {
            ouvrir(pochette.dataset.coverUrl ?? '', pochette.dataset.coverTitle ?? '', false);

            return;
        }

        const capture = evenement.target.closest('a[data-lightbox]');

        if (capture !== null) {
            if (evenement.ctrlKey || evenement.metaKey || evenement.shiftKey) {
                return;
            }

            evenement.preventDefault();
            ouvrir(capture.href, capture.dataset.caption ?? '', true);

            return;
        }

        const photo = evenement.target.closest('img.markdown__img');

        if (photo !== null && photo.closest('a') === null) {
            ouvrir(photo.currentSrc || photo.src, photo.alt, true);
        }
    });

    // Un appui à côté de l'image, sur le fond, ferme comme sur la fiche technique.
    fenetre.addEventListener('click', (evenement) => {
        if (evenement.target === fenetre || evenement.target.closest('[data-cover-close]') !== null) {
            fenetre.close();
        }
    });
}
