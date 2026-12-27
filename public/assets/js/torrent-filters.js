/**
 * Filtres du catalogue : les interrupteurs et les listes s'appliquent d'un clic.
 *
 * Sans cela, cocher « Masquer mes envois » ne change rien tant qu'on n'a pas
 * pensé à cliquer sur « Filtrer » : la liste reste la même, cochée ou non, et
 * le bouton paraît cassé. Le champ de recherche garde son bouton : on ne lance
 * pas une requête à chaque lettre. Les tags (liste à choix multiples) aussi.
 */
export function initTorrentFilters() {
    const formulaire = document.querySelector('form.torrent-filters');

    if (formulaire === null) {
        return;
    }

    formulaire.addEventListener('change', (evenement) => {
        const champ = evenement.target;

        if (!(champ instanceof HTMLInputElement || champ instanceof HTMLSelectElement)) {
            return;
        }

        const instantane = champ.type === 'checkbox' || (champ instanceof HTMLSelectElement && !champ.multiple);

        if (instantane) {
            formulaire.requestSubmit();
        }
    });
}
