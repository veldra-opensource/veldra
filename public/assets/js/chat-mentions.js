/**
 * Chat : proposition de pseudos quand on tape « @ ».
 *
 * Réutilise la recherche de membres du site. La liste s'ouvre au-dessus du
 * champ (le chat est en bas de l'écran), se pilote au clavier — flèches,
 * Tab ou Entrée sur une proposition, Échap pour fermer — et insère « @pseudo »
 * à la place de ce qui était tapé. Sans JavaScript, le champ reste un champ
 * ordinaire : on tape le pseudo en entier.
 */

/** Même forme qu'une mention reconnue par le serveur. */
const MENTION = /(?:^|[\s(>])@([\p{L}\p{N}_-]{0,32})$/u;

/** La recherche de membres n'accepte pas moins de deux lettres. */
const MIN_LENGTH = 2;
const DEBOUNCE_MS = 150;

export function initChatMentions() {
    const champ = document.querySelector('[data-chat-input]');

    if (champ === null) {
        return;
    }

    const boite = document.createElement('ul');
    boite.className = 'suggest chat-mentions';
    boite.hidden = true;
    boite.setAttribute('role', 'listbox');
    champ.form?.append(boite);

    let minuteur = null;
    let requete = null;
    let propositions = [];
    let actif = -1;

    const fermer = () => {
        boite.hidden = true;
        boite.textContent = '';
        propositions = [];
        actif = -1;
    };

    /** Début du mot tapé après « @ », ou null si le curseur n'est pas dans une mention. */
    const mentionEnCours = () => {
        const curseur = champ.selectionStart ?? champ.value.length;
        const trouve = MENTION.exec(champ.value.slice(0, curseur));

        return trouve === null ? null : { terme: trouve[1], debut: curseur - trouve[1].length - 1, fin: curseur };
    };

    const surligner = (index) => {
        actif = index;
        Array.from(boite.children).forEach((li, i) => {
            li.classList.toggle('suggest__item--active', i === index);
            li.setAttribute('aria-selected', String(i === index));
        });
    };

    const choisir = (membre) => {
        const mention = mentionEnCours();

        if (mention === null) {
            fermer();

            return;
        }

        const apres = champ.value.slice(mention.fin);
        const insere = `@${membre.username} `;

        champ.value = champ.value.slice(0, mention.debut) + insere + apres;
        const position = mention.debut + insere.length;
        champ.setSelectionRange(position, position);
        fermer();
        champ.focus();
    };

    const dessiner = (membres, terme) => {
        boite.textContent = '';

        // Les pseudos qui commencent par ce qui est tapé passent avant ceux qui
        // le contiennent seulement : c'est ce que la personne a en tête.
        const bas = terme.toLowerCase();
        propositions = [...membres].sort((a, b) => {
            const pa = a.username.toLowerCase().startsWith(bas) ? 0 : 1;
            const pb = b.username.toLowerCase().startsWith(bas) ? 0 : 1;

            return pa - pb;
        });

        if (propositions.length === 0) {
            fermer();

            return;
        }

        propositions.forEach((membre, index) => {
            const li = document.createElement('li');
            li.className = 'suggest__item';
            li.setAttribute('role', 'option');

            if (typeof membre.avatar === 'string' && membre.avatar.startsWith('/')) {
                const img = document.createElement('img');
                img.className = 'suggest__avatar';
                img.src = membre.avatar;
                img.alt = '';
                img.loading = 'lazy';
                li.append(img);
            }

            const nom = document.createElement('span');
            // textContent : le pseudo vient de la base, jamais interprété comme du balisage.
            nom.textContent = membre.username;
            li.append(nom);

            // mousedown : au clic, le champ a déjà perdu le focus.
            li.addEventListener('mousedown', (evenement) => {
                evenement.preventDefault();
                choisir(membre);
            });
            li.addEventListener('mouseenter', () => surligner(index));
            boite.append(li);
        });

        boite.hidden = false;
        surligner(-1);
    };

    const chercher = async () => {
        const mention = mentionEnCours();

        if (mention === null || mention.terme.length < MIN_LENGTH) {
            fermer();

            return;
        }

        requete?.abort();
        requete = new AbortController();

        try {
            const reponse = await fetch(`/recherche/utilisateurs?${new URLSearchParams({ q: mention.terme })}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: requete.signal,
            });

            if (!reponse.ok) {
                fermer();

                return;
            }

            const donnees = await reponse.json();

            // La frappe a pu avancer pendant l'attente : on ne dessine que pour le mot courant.
            if (mentionEnCours()?.terme === mention.terme) {
                dessiner(donnees.items ?? [], mention.terme);
            }
        } catch {
            // Requête abandonnée ou réseau coupé : la saisie continue normalement.
        }
    };

    champ.addEventListener('input', () => {
        window.clearTimeout(minuteur);
        minuteur = window.setTimeout(chercher, DEBOUNCE_MS);
    });

    champ.addEventListener('keydown', (evenement) => {
        if (boite.hidden) {
            return;
        }

        const dernier = propositions.length - 1;

        switch (evenement.key) {
            case 'ArrowDown':
                evenement.preventDefault();
                surligner(actif >= dernier ? 0 : actif + 1);
                break;
            case 'ArrowUp':
                evenement.preventDefault();
                surligner(actif <= 0 ? dernier : actif - 1);
                break;
            case 'Tab':
                evenement.preventDefault();
                choisir(propositions[Math.max(actif, 0)]);
                break;
            case 'Enter':
                // Entrée n'envoie le message que si aucune proposition n'est visée.
                if (actif >= 0) {
                    evenement.preventDefault();
                    choisir(propositions[actif]);
                }
                break;
            case 'Escape':
                evenement.stopPropagation();
                fermer();
                break;
            default:
        }
    });

    champ.addEventListener('blur', () => window.setTimeout(fermer, 150));
}
