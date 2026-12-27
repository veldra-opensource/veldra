/**
 * Images du chat global : bouton « image » et collage depuis le presse-papiers.
 *
 * L'image part tout de suite avec le texte déjà saisi (sa légende éventuelle).
 * Le navigateur ne fait qu'un contrôle de confort (type, poids) : le serveur
 * refait toute la validation et recompresse l'image.
 */

const TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
const POIDS_MAX = 5 * 1024 * 1024;

/**
 * @param o { formulaire, champ, salon, envoyer, afficherStatut, onSent }
 *          `salon()` donne le salon actif ; `envoyer(url, champs)` poste le formulaire
 *          avec le jeton et renvoie la réponse JSON (null en cas de refus).
 */
export function initChatImage({ formulaire, champ, salon, envoyer, afficherStatut, onSent }) {
    const entree = formulaire.querySelector('[data-chat-image]');

    if (entree === null) {
        return;
    }

    let enCours = false;

    const poster = async (fichier) => {
        const slug = salon();

        if (enCours || slug === null || fichier === undefined) {
            return;
        }

        if (!TYPES.includes(fichier.type)) {
            afficherStatut('Format non accepté : JPEG, PNG, GIF ou WebP.');
            return;
        }

        if (fichier.size > POIDS_MAX) {
            afficherStatut('Image trop lourde : 5 Mo au maximum.');
            return;
        }

        enCours = true;
        afficherStatut('Envoi de l’image…');

        const charge = await envoyer(`/chat/${encodeURIComponent(slug)}`, {
            content: champ.value.trim(),
            image: fichier,
        }).catch(() => null);

        enCours = false;

        if (charge === null) {
            return;
        }

        champ.value = '';
        afficherStatut('');
        onSent(charge.message);
    };

    entree.addEventListener('change', () => {
        poster(entree.files?.[0]);
        entree.value = '';
    });

    champ.addEventListener('paste', (evenement) => {
        const element = [...(evenement.clipboardData?.items ?? [])].find((i) => i.kind === 'file' && TYPES.includes(i.type));

        if (element !== undefined) {
            evenement.preventDefault();
            poster(element.getAsFile() ?? undefined);
        }
    });
}
