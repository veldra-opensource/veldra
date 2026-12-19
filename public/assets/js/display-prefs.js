/**
 * Réglages d'affichage pilotés depuis le menu de thème.
 *
 * Ils vivaient dans une page à part que personne n'ouvrait : on change
 * l'apparence là où on la regarde. Chaque bascule est enregistrée côté serveur
 * sans recharger — recharger la page ferait perdre le fil de ce qu'on lisait.
 *
 * L'échec est silencieux à l'écran mais visible au retour : si le serveur
 * refuse, la case reprend sa valeur d'avant plutôt que de mentir.
 */
const ENDPOINT = '/parametres/preferences-rapide';

function jeton() {
    return document.querySelector('meta[name="csrf-token"]')?.content
        ?? document.querySelector('input[name="_token"]')?.value
        ?? '';
}

export async function enregistrer(cle, valeur) {
    const corps = new URLSearchParams({ _token: jeton(), key: cle, value: valeur });

    const reponse = await fetch(ENDPOINT, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: corps,
        credentials: 'same-origin',
    });

    return reponse.ok;
}

export function initDisplayPreferences() {
    // Cases à cocher : compact, animations, contenu adulte.
    document.querySelectorAll('input[type="checkbox"][data-pref]').forEach((champ) => {
        champ.addEventListener('change', async () => {
            const avant = !champ.checked;

            if (await enregistrer(champ.dataset.pref, champ.checked ? '1' : '0')) {
                // Application immédiate : le décor (dragon) et les animations
                // CSS suivent la bascule sans attendre le prochain rendu.
                if (champ.dataset.pref === 'display.reduce_motion') {
                    document.documentElement.toggleAttribute('data-reduce-motion', champ.checked);
                }

                if (champ.dataset.pref === 'display.chat_alerts') {
                    document.documentElement.toggleAttribute('data-chat-alerts', champ.checked);

                    // La permission se demande au clic, seul moment où le navigateur l'accepte.
                    if (champ.checked && 'Notification' in window && Notification.permission === 'default') {
                        Notification.requestPermission();
                    }
                }

                if (champ.dataset.pref === 'display.list_covers') {
                    document.documentElement.toggleAttribute('data-no-list-covers', !champ.checked);
                }

                if (champ.dataset.pref === 'display.show_chat') {
                    document.documentElement.toggleAttribute('data-hide-chat', !champ.checked);
                }
            } else {
                champ.checked = avant;
            }
        });
    });

    // Groupes de boutons : présentation du catalogue, exclusivités, etc.
    document.querySelectorAll('[data-pref][data-pref-value]').forEach((bouton) => {
        bouton.addEventListener('click', async () => {
            const groupe = bouton.closest('[role="group"]');
            const precedent = groupe?.querySelector('[aria-checked="true"]');

            groupe?.querySelectorAll('[data-pref-value]').forEach((autre) => {
                autre.setAttribute('aria-checked', autre === bouton ? 'true' : 'false');
            });

            if (await enregistrer(bouton.dataset.pref, bouton.dataset.prefValue)) {
                if (bouton.dataset.pref === 'display.chat_size') {
                    document.documentElement.dataset.chatDefaultSize = bouton.dataset.prefValue;
                    document.dispatchEvent(new CustomEvent('veldra:chat-default-size-changed', {
                        detail: { size: bouton.dataset.prefValue },
                    }));
                }

                // Rechargement demandé (vitrines de l'accueil) : la vue change
                // mais le serveur doit la rendre, d'où un rechargement.
                if (bouton.dataset.prefReload !== undefined) {
                    window.location.reload();
                    return;
                }
            } else {
                groupe?.querySelectorAll('[data-pref-value]').forEach((autre) => {
                    autre.setAttribute('aria-checked', autre === precedent ? 'true' : 'false');
                });
            }
        });
    });

    // Catégories visibles sur l'accueil : on enregistre celles qu'on décoche,
    // en une fois, puis on recharge pour que le serveur refasse les vitrines.
    document.querySelectorAll('[data-home-categories]').forEach((bloc) => {
        bloc.querySelector('[data-home-categories-apply]')?.addEventListener('click', async (evenement) => {
            const bouton = evenement.currentTarget;
            const masquees = [...bloc.querySelectorAll('input[type="checkbox"]:not(:checked)')]
                .map((champ) => champ.value);

            bouton.disabled = true;

            // « 0 » veut dire « rien de masqué » : le serveur refuse une valeur vide.
            if (await enregistrer('display.home_hidden_categories', masquees.length > 0 ? masquees.join(',') : '0')) {
                window.location.reload();
                return;
            }

            bouton.disabled = false;
        });
    });

    // Le fond suit le même chemin : le thème est une préférence comme une
    // autre, et il doit survivre au changement de navigateur.
    document.querySelectorAll('[data-theme-mode]').forEach((bouton) => {
        bouton.addEventListener('click', () => {
            enregistrer('display.theme', bouton.dataset.themeMode);
        });
    });

    // La réinitialisation aussi : sans cela, elle ne valait que pour le
    // navigateur courant, et le thème d'avant revenait au prochain appareil.
    document.querySelectorAll('[data-theme-reset]').forEach((bouton) => {
        bouton.addEventListener('click', () => {
            enregistrer('display.theme', 'dark');
        });
    });
}
