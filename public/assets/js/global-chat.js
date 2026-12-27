/**
 * Chat global : raccourci de la barre latérale, fenêtre flottante en bas à droite.
 *
 * Rien n'est demandé au serveur tant que la fenêtre reste fermée. Ouverte, elle
 * interroge le salon actif chaque seconde (nouveaux messages,
 * réactions, nombre de présents) et s'arrête quand on la ferme ou que l'onglet
 * passe en arrière-plan. Remonter en haut de la liste charge les messages plus
 * anciens. Le rendu d'un message vit dans chat-render.js.
 */

import { messageElement, renderReactions } from './chat-render.js';
import { initChatImage } from './chat-image.js';
import { enregistrer } from './display-prefs.js';

const INTERVALLE = 1000;
const CLE_OUVERT = 'veldra.chat.ouvert';
const CLE_SALON = 'veldra.chat.salon';
const CLE_TAILLE = 'veldra.chat.taille';

const lire = (cle) => {
    try {
        return window.localStorage.getItem(cle);
    } catch {
        return null;
    }
};

const ecrire = (cle, valeur) => {
    try {
        window.localStorage.setItem(cle, valeur);
    } catch {
        // Stockage indisponible (navigation privée) : on s'en passe.
    }
};

const aujourdhui = () => {
    const d = new Date();

    return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}`;
};

export function initGlobalChat() {
    const racine = document.querySelector('[data-global-chat]');
    const bouton = document.querySelector('[data-chat-toggle]');

    if (racine === null || bouton === null) {
        return;
    }

    const panneau = racine.querySelector('[data-chat-panel]');
    const onglets = racine.querySelector('[data-chat-tabs]');
    const liste = racine.querySelector('[data-chat-messages]');
    const statut = racine.querySelector('[data-chat-status]');
    const formulaire = racine.querySelector('[data-chat-form]');
    const champ = racine.querySelector('[data-chat-input]');
    const boutonTaille = racine.querySelector('[data-chat-resize]');
    const jeton = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const masque = () => document.documentElement.hasAttribute('data-hide-chat');
    const appliquerTaille = (maximisee) => {
        racine.toggleAttribute('data-chat-maximized', maximisee);
        boutonTaille.setAttribute('aria-pressed', String(maximisee));
        const taille = maximisee ? 'max' : 'normal';
        document.documentElement.dataset.chatDefaultSize = taille;
        ecrire(CLE_TAILLE, taille);

        document.querySelectorAll('[data-pref="display.chat_size"][data-pref-value]').forEach((option) => {
            option.setAttribute('aria-checked', String(option.dataset.prefValue === taille));
        });

        const libelle = maximisee ? 'Restaurer la taille du chat' : 'Agrandir le chat au maximum';
        boutonTaille.setAttribute('aria-label', libelle);
        boutonTaille.title = libelle;
    };
    const focusRetour = () => {
        const navigation = bouton.closest('[data-sidebar]');
        const toggleNavigation = document.querySelector('[data-sidebar-toggle]');

        if (
            window.matchMedia('(max-width: 64rem)').matches
            && navigation?.dataset.open !== 'true'
            && toggleNavigation !== null
        ) {
            toggleNavigation.focus();
            return;
        }

        bouton.focus();
    };

    let config = null;
    let salon = lire(CLE_SALON);
    let dernier = 0;
    let premier = 0;
    let finHistorique = false;
    let chargeAncien = false;
    let minuterie = null;
    let enCours = false;
    let statutFixe = '';

    const afficherStatut = (texte) => {
        const affiche = texte === '' ? statutFixe : texte;
        statut.textContent = affiche;
        statut.hidden = affiche === '';
    };

    const envoyer = async (url, champs = {}) => {
        const donnees = new FormData();
        donnees.append('_token', jeton);
        Object.entries(champs).forEach(([cle, valeur]) => donnees.append(cle, valeur));

        const reponse = await fetch(url, {
            method: 'POST',
            body: donnees,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const charge = await reponse.json().catch(() => ({}));

        if (!reponse.ok) {
            afficherStatut(charge.error ?? 'Action impossible pour le moment.');
            return null;
        }

        return charge;
    };

    const ctx = {
        me: '',
        today: aujourdhui(),
        reactions: [],
        muteHours: [],
        canPost: false,
        onReply: (pseudo) => {
            champ.value = `@${pseudo} ${champ.value}`.replace(/\s+$/, ' ');
            champ.focus();
        },
        onReact: async (id, emoji) => {
            const charge = await envoyer(`/chat/messages/${id}/reaction`, { emoji });
            const item = liste.querySelector(`[data-id="${id}"]`);

            if (charge !== null && item !== null) {
                renderReactions(item, charge.reactions ?? [], ctx);
            }
        },
        onDelete: async (id, item) => {
            if (await envoyer(`/chat/messages/${id}/supprimer`) !== null) {
                item.remove();
            }
        },
        onReport: async (id) => {
            if (!window.confirm('Signaler ce message au staff ?')) {
                return;
            }

            const charge = await envoyer(`/chat/messages/${id}/signaler`, { reason: 'abuse' });

            if (charge !== null) {
                afficherStatut(charge.message);
            }
        },
        onMute: async (userId, pseudo, heures) => {
            const charge = await envoyer(`/chat/membres/${userId}/silence`, { hours: String(heures) });

            if (charge !== null) {
                afficherStatut(`${pseudo} est réduit au silence jusqu’au ${charge.until}.`);
            }
        },
    };

    const enBas = () => liste.scrollHeight - liste.scrollTop - liste.clientHeight < 40;

    const placer = (messages, enTete) => {
        const elements = messages
            .filter((m) => liste.querySelector(`[data-id="${m.id}"]`) === null)
            .map((m) => messageElement(m, ctx));

        if (enTete) {
            const repere = liste.querySelector('.global-chat__message');
            elements.forEach((el) => liste.insertBefore(el, repere));
        } else {
            liste.append(...elements);
        }

        messages.forEach((m) => {
            dernier = Math.max(dernier, m.id);
            premier = premier === 0 ? m.id : Math.min(premier, m.id);
        });
    };

    const appliquerReactions = (carte) => {
        liste.querySelectorAll('.global-chat__message').forEach((item) => {
            renderReactions(item, carte?.[item.dataset.id] ?? [], ctx);
        });
    };

    const idsAffiches = () => Array.from(liste.querySelectorAll('.global-chat__message'))
        .map((li) => li.dataset.id);

    const lireSalon = async (params) => {
        const reponse = await fetch(
            `/chat/${encodeURIComponent(salon)}/messages?${new URLSearchParams(params)}`,
            { credentials: 'same-origin', headers: { Accept: 'application/json' } },
        );
        const charge = await reponse.json();

        if (!reponse.ok) {
            throw new Error(charge.error ?? 'Le chat est indisponible pour le moment.');
        }

        return charge;
    };

    const actualiser = async () => {
        if (enCours || salon === null) {
            return;
        }

        enCours = true;

        try {
            const suivre = enBas();
            const charge = await lireSalon({ after: dernier, ids: idsAffiches().join(',') });

            // Les messages supprimés entre-temps disparaissent de l'écran.
            const restants = new Set((charge.existing ?? []).map(String));
            liste.querySelectorAll('.global-chat__message').forEach((li) => {
                if (!restants.has(li.dataset.id)) {
                    li.remove();
                }
            });

            placer(charge.messages ?? [], false);
            appliquerReactions(charge.reactions);
            // Présents par salon : chaque onglet porte son propre compteur.
            onglets.querySelectorAll('[data-slug]').forEach((onglet) => {
                const nombre = charge.online?.[onglet.dataset.slug] ?? 0;
                const compteur = onglet.querySelector('.global-chat__count');
                compteur.textContent = nombre > 0 ? String(nombre) : '';
                onglet.title = `${nombre} membre(s) dans ${onglet.dataset.name}`;
            });

            if (suivre || (charge.messages ?? []).some((m) => m.mine)) {
                liste.scrollTop = liste.scrollHeight;
            }

            afficherStatut(liste.children.length === 0 ? 'Aucun message pour l’instant. Lancez la conversation !' : '');
        } catch (erreur) {
            afficherStatut(erreur.message || 'Connexion au chat perdue, nouvel essai dans quelques secondes…');
        } finally {
            enCours = false;
        }
    };

    const remonter = async () => {
        if (chargeAncien || finHistorique || premier === 0) {
            return;
        }

        chargeAncien = true;

        try {
            const charge = await lireSalon({ before: premier, ids: '' });
            const messages = charge.messages ?? [];
            const hauteur = liste.scrollHeight;

            placer(messages, true);
            appliquerReactions(charge.reactions);
            liste.scrollTop += liste.scrollHeight - hauteur;

            if (messages.length < (config?.history ?? 50)) {
                finHistorique = true;
                const debut = document.createElement('li');
                debut.className = 'global-chat__start';
                debut.textContent = 'Début de la conversation';
                liste.prepend(debut);
            }
        } catch {
            // Un échec ne bloque rien : on réessaiera au prochain défilement.
        } finally {
            chargeAncien = false;
        }
    };

    const arreter = () => {
        if (minuterie !== null) {
            window.clearInterval(minuterie);
            minuterie = null;
        }
    };

    const choisirSalon = (slug) => {
        salon = slug;
        ecrire(CLE_SALON, slug);
        dernier = 0;
        premier = 0;
        finHistorique = false;
        liste.textContent = '';

        onglets.querySelectorAll('button').forEach((b) => {
            b.setAttribute('aria-pressed', String(b.dataset.slug === slug));
        });

        arreter();
        actualiser().then(() => {
            liste.scrollTop = liste.scrollHeight;
        });
        minuterie = window.setInterval(() => {
            // Masqué par la préférence d'affichage : plus aucune requête.
            if (!document.hidden && !masque()) {
                actualiser();
            }
        }, INTERVALLE);
    };

    const chargerConfig = async () => {
        const reponse = await fetch('/chat/salons', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        config = await reponse.json();

        Object.assign(ctx, {
            me: config.me ?? '',
            reactions: config.reactions ?? [],
            muteHours: config.mute_hours ?? [],
            canPost: Boolean(config.can_post) && config.muted_until === null,
        });

        onglets.textContent = '';
        (config.channels ?? []).forEach((s) => {
            const onglet = document.createElement('button');
            onglet.type = 'button';
            onglet.className = 'global-chat__tab';
            onglet.dataset.slug = s.slug;
            onglet.dataset.name = s.name;

            const compteur = document.createElement('span');
            compteur.className = 'global-chat__count';
            compteur.setAttribute('aria-hidden', 'true');

            onglet.append(compteur, document.createTextNode(s.name));
            onglet.addEventListener('click', () => choisirSalon(s.slug));
            onglets.append(onglet);
        });

        if (!config.can_post || config.muted_until !== null) {
            champ.disabled = true;
            formulaire.querySelector('button').disabled = true;
            formulaire.querySelector('[data-chat-image]').disabled = true;
            statutFixe = config.muted_until !== null
                ? `Vous êtes réduit au silence dans le chat jusqu’au ${config.muted_until}.`
                : 'Lecture seule : votre compte ne peut pas écrire dans le chat.';
        }

        if (!(config.channels ?? []).some((s) => s.slug === salon)) {
            salon = config.channels?.[0]?.slug ?? null;
        }
    };

    const ouvrir = async (slugDemande = null, restaurerTaille = false) => {
        const tailleSauvee = restaurerTaille ? lire(CLE_TAILLE) : null;
        const maximisee = tailleSauvee === 'max'
            || (tailleSauvee !== 'normal' && document.documentElement.dataset.chatDefaultSize !== 'normal');

        appliquerTaille(maximisee);
        panneau.hidden = false;
        bouton.setAttribute('aria-expanded', 'true');
        bouton.setAttribute('aria-label', 'Fermer le chat de la communauté');
        ecrire(CLE_OUVERT, '1');
        champ.focus();

        if (config === null) {
            try {
                await chargerConfig();
            } catch {
                afficherStatut('Le chat est indisponible pour le moment.');
                return;
            }
        }

        if (slugDemande !== null && (config.channels ?? []).some((s) => s.slug === slugDemande)) {
            salon = slugDemande;
        }

        if (salon !== null) {
            choisirSalon(salon);
            champ.focus();
        }
    };

    const fermer = () => {
        panneau.hidden = true;
        bouton.setAttribute('aria-expanded', 'false');
        bouton.setAttribute('aria-label', 'Ouvrir le chat de la communauté');
        ecrire(CLE_OUVERT, '0');
        arreter();
    };

    const fermerNavigationMobile = () => {
        const navigation = bouton.closest('[data-sidebar]');
        const toggleNavigation = document.querySelector('[data-sidebar-toggle]');

        if (window.matchMedia('(max-width: 64rem)').matches && navigation?.dataset.open === 'true') {
            toggleNavigation?.click();
        }
    };

    formulaire.addEventListener('submit', async (evenement) => {
        evenement.preventDefault();

        const texte = champ.value.trim();

        if (texte === '' || salon === null) {
            return;
        }

        const charge = await envoyer(`/chat/${encodeURIComponent(salon)}`, { content: texte }).catch(() => null);

        if (charge === null) {
            return;
        }

        champ.value = '';
        afficherStatut('');
        placer([charge.message], false);
        liste.scrollTop = liste.scrollHeight;
    });

    initChatImage({
        formulaire,
        champ,
        salon: () => salon,
        envoyer,
        afficherStatut,
        onSent: (message) => {
            placer([message], false);
            liste.scrollTop = liste.scrollHeight;
        },
    });

    liste.addEventListener('scroll', () => {
        if (liste.scrollTop < 40) {
            remonter();
        }
    });

    bouton.addEventListener('click', () => {
        if (panneau.hidden) {
            fermerNavigationMobile();
            ouvrir();
            return;
        }

        fermer();
        focusRetour();
    });
    racine.querySelector('[data-chat-close]').addEventListener('click', () => {
        fermer();
        focusRetour();
    });
    boutonTaille.addEventListener('click', async () => {
        const precedente = racine.hasAttribute('data-chat-maximized');
        const taille = precedente ? 'normal' : 'max';

        appliquerTaille(taille === 'max');

        try {
            if (!(await enregistrer('display.chat_size', taille))) {
                appliquerTaille(precedente);
            }
        } catch {
            appliquerTaille(precedente);
        }
    });
    panneau.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Escape') {
            fermer();
            focusRetour();
        }
    });

    // Une notification de mention mène à « /#chat-<salon> » : le chat s'ouvre
    // directement sur le bon salon.
    const depuisAncre = () => {
        const ancre = /^#chat-([a-z0-9-]+)$/.exec(window.location.hash);

        if (ancre !== null && !masque()) {
            ouvrir(ancre[1], lire(CLE_OUVERT) === '1');
            return true;
        }

        return false;
    };

    window.addEventListener('hashchange', depuisAncre);

    document.addEventListener('veldra:chat-default-size-changed', (evenement) => {
        const taille = evenement.detail?.size;

        if (taille === 'max' || taille === 'normal') {
            appliquerTaille(taille === 'max');
        }
    });

    // La fenêtre se rouvre d'une page à l'autre si on l'avait laissée ouverte.
    if (!depuisAncre() && lire(CLE_OUVERT) === '1' && !masque()) {
        ouvrir(null, true);
    }

    // Un profil ouvert dans cet onglet doit rester visible après la navigation.
    liste.addEventListener('click', (evenement) => {
        if (
            evenement.defaultPrevented || evenement.button !== 0
            || evenement.ctrlKey || evenement.metaKey || evenement.shiftKey || evenement.altKey
        ) {
            return;
        }

        if (evenement.target.closest('a.global-chat__author')) {
            fermer();
        }
    });
}
