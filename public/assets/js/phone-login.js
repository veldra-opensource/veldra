/**
 * Connexion avec le téléphone : sonde la demande jusqu'à la confirmation.
 */
document.addEventListener('DOMContentLoaded', () => {
    const zone = document.getElementById('phone-login');
    const message = document.getElementById('phone-login-message');

    if (!zone || !message) {
        return;
    }

    const url = zone.dataset.statusUrl;
    let timer = null;

    const stop = (texte) => {
        window.clearInterval(timer);
        message.textContent = texte;
    };

    const poll = async () => {
        try {
            const reponse = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const donnees = await reponse.json();

            if (donnees.status === 'ok' && typeof donnees.redirect === 'string' && donnees.redirect.startsWith('/')) {
                stop('Connecté, redirection…');
                window.location.assign(donnees.redirect);
            } else if (donnees.status === 'maintenance') {
                stop('Le site est en maintenance. Réessayez dans un moment.');
            } else if (donnees.status === 'gone') {
                stop('Ce code a expiré. Rechargez la page pour en obtenir un nouveau.');
            }
        } catch (erreur) {
            // Réseau coupé : on réessaie au prochain passage.
        }
    };

    timer = window.setInterval(poll, 2000);
});
