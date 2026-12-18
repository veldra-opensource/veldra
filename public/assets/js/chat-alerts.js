/**
 * Alertes du chat : nouveaux messages signalés quand le chat n'est pas sous les yeux.
 *
 * Actif seulement si le membre l'a demandé (attribut `data-chat-alerts`).
 * Tant que la fenêtre du chat est fermée ou l'onglet masqué, on demande le
 * nombre de nouveaux messages toutes les quelques secondes ; le navigateur
 * garde la dernière position lue, le serveur ne retient rien.
 *
 * Signal : pastille sur le bouton du chat, compteur dans le titre de l'onglet
 * et, si le membre l'a autorisée, notification du navigateur.
 */

const INTERVALLE = 20000;
const CLE_VU = 'veldra.chat.vu';

const lire = (cle) => {
    try {
        return Number(window.localStorage.getItem(cle)) || 0;
    } catch {
        return 0;
    }
};

const ecrire = (cle, valeur) => {
    try {
        window.localStorage.setItem(cle, String(valeur));
    } catch {
        // Stockage indisponible : l'alerte repartira du dernier message connu.
    }
};

export function initChatAlerts() {
    const racine = document.documentElement;
    const bouton = document.querySelector('[data-chat-toggle]');
    const panneau = document.querySelector('[data-chat-panel]');

    if (!racine.hasAttribute('data-chat-alerts') || bouton === null || panneau === null) {
        return;
    }

    const titre = document.title;
    let dejaNotifie = 0;

    const afficher = (nombre) => {
        if (nombre > 0) {
            bouton.dataset.unread = nombre > 99 ? '99+' : String(nombre);
            document.title = `(${nombre}) ${titre}`;
        } else {
            delete bouton.dataset.unread;
            document.title = titre;
        }
    };

    const regardeLeChat = () => !panneau.hidden && !document.hidden;

    const verifier = async () => {
        if (!racine.hasAttribute('data-chat-alerts')) {
            return;
        }

        try {
            const reponse = await fetch(`/chat/nouveaux?after=${lire(CLE_VU)}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!reponse.ok) {
                return;
            }

            const etat = await reponse.json();

            // Le chat est sous les yeux : tout est lu. Premier passage : on
            // prend le dernier message comme point de départ.
            if (regardeLeChat() || lire(CLE_VU) === 0) {
                ecrire(CLE_VU, etat.latest);
                afficher(0);

                return;
            }

            afficher(etat.count);

            if (etat.count > 0 && etat.latest > dejaNotifie && document.hidden
                && 'Notification' in window && Notification.permission === 'granted') {
                dejaNotifie = etat.latest;
                const corps = etat.author ? `${etat.author} : ${etat.text ?? ''}` : '';
                new Notification(`Chat — ${etat.count} nouveau(x) message(s)`, { body: corps, tag: 'veldra-chat' });
            }
        } catch {
            // Réseau coupé : on réessaiera au prochain tour.
        }
    };

    // Ouvrir le chat, ou revenir sur l'onglet avec le chat ouvert, vaut lecture.
    const lu = () => {
        if (regardeLeChat()) {
            verifier();
        }
    };

    bouton.addEventListener('click', () => window.setTimeout(lu, 400));
    document.addEventListener('visibilitychange', lu);
    window.setInterval(() => {
        if (!regardeLeChat()) {
            verifier();
        }
    }, INTERVALLE);
    verifier();
}
