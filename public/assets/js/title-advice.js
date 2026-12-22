/**
 * Conseil de nommage sous le champ « Titre affiché ».
 *
 * Le serveur dit ce qui manque et propose le titre rangé dans le bon ordre ;
 * rien n'est changé tant que le membre ne clique pas sur « Utiliser ce titre ».
 * Le texte vient du serveur et entre dans la page comme texte, jamais en HTML.
 */
export function initTitleAdvice() {
    const titre = document.querySelector('#title');
    const boite = document.querySelector('[data-title-advice]');
    const texte = document.querySelector('[data-title-advice-text]');
    const bouton = document.querySelector('[data-title-advice-apply]');
    const jeton = document.querySelector('.upload__form input[name="_token"]');

    if (titre === null || boite === null || texte === null || bouton === null || jeton === null) {
        return;
    }

    let proposition = null;
    let minuteur = null;
    let demande = 0;

    const masquer = () => {
        proposition = null;
        boite.hidden = true;
        bouton.hidden = true;
        texte.textContent = '';
    };

    const verifier = async () => {
        const valeur = titre.value.trim();
        const numero = ++demande;

        if (valeur === '') {
            masquer();
            return;
        }

        const donnees = new FormData();
        donnees.append('_token', jeton.value);
        donnees.append('title', valeur);

        // Fiche cochée dans le panneau de la catégorie affichée : le serveur la
        // compare au titre.
        document.querySelectorAll('.upload__form input[name^="attributes["]:checked').forEach((champ) => {
            if (champ.closest('[data-attribute-panel]')?.hidden !== true) {
                donnees.append(champ.name, champ.value);
            }
        });

        try {
            const reponse = await fetch('/upload/titre-conseille', {
                method: 'POST',
                body: donnees,
                credentials: 'same-origin',
            });

            if (!reponse.ok) {
                masquer();
                return;
            }

            const charge = await reponse.json();

            // Une réponse plus ancienne que la dernière saisie est ignorée.
            if (numero !== demande) {
                return;
            }

            proposition = typeof charge.suggestion === 'string' ? charge.suggestion : null;
            const manque = typeof charge.missing === 'string' ? charge.missing : '';
            const lignes = [];

            if (Array.isArray(charge.divergences) && charge.divergences.length > 0) {
                lignes.push(`Titre et fiche divergent — ${charge.divergences.join(' ')} Corrige l'un ou l'autre avant d'envoyer.`);
            }

            if (proposition !== null) {
                lignes.push(`Ordre à corriger — titre conseillé : ${proposition}`);
            }

            if (manque !== '') {
                lignes.push(manque);
            }

            if (lignes.length === 0) {
                masquer();
                return;
            }

            texte.textContent = lignes.join(' ');
            bouton.hidden = proposition === null;
            boite.hidden = false;
        } catch {
            masquer();
        }
    };

    const planifier = () => {
        clearTimeout(minuteur);
        minuteur = setTimeout(verifier, 400);
    };

    titre.addEventListener('input', planifier);
    // Cocher une autre source ou résolution relance la comparaison.
    document.querySelector('.upload__form')?.addEventListener('change', (evenement) => {
        if (evenement.target instanceof HTMLInputElement && evenement.target.name.startsWith('attributes[')) {
            planifier();
        }
    });
    titre.addEventListener('titre:rempli', verifier);

    bouton.addEventListener('click', () => {
        if (proposition === null) {
            return;
        }

        titre.value = proposition;
        // Le titre est maintenant celui du membre : les correspondances se
        // recalculent comme pour une saisie à la main.
        titre.dispatchEvent(new Event('input', { bubbles: true }));
    });
}
