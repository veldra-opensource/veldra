/**
 * Pochette agrandie au clic ou au toucher.
 *
 * Le grand aperçu au survol n'existe pas sur écran tactile : la petite
 * pochette de la carte ouvre donc une fenêtre <dialog> partagée. Le délégué
 * unique sur le document couvre aussi les cartes ajoutées après coup.
 */
export function initCoverViewer() {
    const fenetre = document.querySelector('[data-cover-viewer]');

    if (fenetre === null) {
        return;
    }

    const image = fenetre.querySelector('[data-cover-image]');
    const titre = fenetre.querySelector('[data-cover-title]');

    document.addEventListener('click', (evenement) => {
        const declencheur = evenement.target.closest('[data-cover-open]');

        if (declencheur === null) {
            return;
        }

        image.src = declencheur.dataset.coverUrl ?? '';
        titre.textContent = declencheur.dataset.coverTitle ?? '';
        fenetre.showModal();
    });

    // Un appui à côté de l'image, sur le fond, ferme comme sur la fiche technique.
    fenetre.addEventListener('click', (evenement) => {
        if (evenement.target === fenetre || evenement.target.closest('[data-cover-close]') !== null) {
            fenetre.close();
        }
    });
}
