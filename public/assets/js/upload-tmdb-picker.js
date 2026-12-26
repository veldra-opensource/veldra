/**
 * Sélecteur de fiche TMDB du formulaire d'upload.
 *
 * Le membre tape un titre et clique sur « Chercher la fiche » : les résultats
 * s'affichent dans la boîte de correspondances habituelle, et un clic choisit
 * la fiche (catégorie, genres, identifiants, description, version grille).
 * Rien n'est collé : le lien TMDB reste un recours, plié sous le sélecteur.
 */

/**
 * @param {(requete: string) => Promise<number|null>} chercher Recherche de correspondances.
 */
export function initTmdbPicker(chercher) {
    const champ = document.querySelector('[data-tmdb-search-input]');
    const bouton = document.querySelector('[data-tmdb-search]');
    const etat = document.querySelector('[data-tmdb-search-state]');

    if (champ === null || bouton === null || etat === null || typeof chercher !== 'function') {
        return;
    }

    const lancer = async () => {
        const terme = champ.value.trim();

        if (terme === '') {
            etat.textContent = 'Tapez le titre du film ou de la série.';

            return;
        }

        bouton.disabled = true;
        etat.textContent = 'Recherche…';

        const nombre = await chercher(terme);

        bouton.disabled = false;

        if (nombre === null) {
            etat.textContent = 'Une recherche est déjà en cours.';
        } else if (nombre === 0) {
            etat.textContent = `Aucune fiche trouvée pour « ${terme} ». Essayez le titre original, ou collez le lien.`;
        } else {
            etat.textContent = `${nombre} fiche${nombre > 1 ? 's' : ''} trouvée${nombre > 1 ? 's' : ''} : cliquez sur la bonne.`;
        }
    };

    bouton.addEventListener('click', lancer);

    // Entrée lance la recherche au lieu d'envoyer tout le formulaire.
    champ.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Enter') {
            evenement.preventDefault();
            lancer();
        }
    });
}
