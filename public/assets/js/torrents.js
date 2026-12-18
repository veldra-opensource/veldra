/**
 * Survol du catalogue : miniature au centre du torrent survolé.
 *
 * L'aperçu ne suit pas le curseur : il se pose au centre de la carte, où que
 * soit la souris sur celle-ci. Le
 * centrage lui-même est fait en CSS (translate -50 %), le script ne fournit
 * que le point d'ancrage.
 *
 * Il s'efface au-dessus du bouton de téléchargement, de la pastille NFO, du titre, des étiquettes, des métadonnées et
 * des compteurs (seeders, leechers, complétés),
 * pour ne pas masquer la cible du clic. En galerie, l'image est déjà dans la
 * carte : pas d'aperçu.
 */

const ACTIONS = '[data-nfo], [data-torrent-download], [data-torrent-title], .torrent__tag, .torrent__meta > span, .torrent__peers > span';

function anchorOnCard(box, card) {
    const rect = card.getBoundingClientRect();

    box.style.left = `${rect.left + rect.width / 2}px`;
    box.style.top = `${rect.top + rect.height / 2}px`;
}

export function initTorrents() {
    const container = document.querySelector('[data-hover-preview]');

    if (container === null) {
        return;
    }

    const preview = document.querySelector('[data-preview]');

    if (preview === null) {
        return;
    }

    const image = preview.querySelector('[data-preview-image]');
    const title = preview.querySelector('[data-preview-title]');

    let activeCard = null;

    const hide = () => {
        preview.hidden = true;
        preview.setAttribute('aria-hidden', 'true');
        activeCard = null;
    };

    const show = (url, label, card) => {
        image.src = url;
        title.textContent = label;
        preview.hidden = false;
        preview.removeAttribute('aria-hidden');
        activeCard = card;
        anchorOnCard(preview, card);
    };

    container.addEventListener('mouseover', (event) => {
        const card = event.target.closest('[data-torrent-card]');

        // Testé au survol et non à l'initialisation : le mode d'affichage peut
        // changer sans rechargement de la page.
        if (card === null || container.classList.contains('torrents--galerie')) {
            return;
        }

        // La pochette est déjà visible dans la carte : l'aperçu flottant, qui
        // couvre la carte et gêne pour cliquer, n'a plus de raison d'être.
        // Réglage testé ici, car il se bascule sans recharger la page.
        if (container.classList.contains('torrents--cartes')
            && !document.documentElement.hasAttribute('data-no-list-covers')) {
            return;
        }

        // Bouton de téléchargement, NFO, titre, étiquettes, métadonnées ou compteurs : l'aperçu s'efface.
        if (event.target.closest(ACTIONS) !== null) {
            hide();

            return;
        }

        const url = card.dataset.previewUrl;
        const label = card.dataset.previewTitle ?? '';

        if (url === undefined || url === '') {
            return;
        }

        if (card === activeCard) {
            return;
        }

        show(url, label, card);
    });

    container.addEventListener('mousemove', (event) => {
        if (preview.hidden) {
            return;
        }

        if (event.target.closest(ACTIONS) !== null) {
            hide();
        }
    });

    container.addEventListener('mouseout', (event) => {
        const card = event.target.closest('[data-torrent-card]');

        if (card === null || card.contains(event.relatedTarget)) {
            return;
        }

        hide();
    });

    window.addEventListener('blur', hide);
    window.addEventListener('scroll', hide, true);
    window.addEventListener('resize', hide);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            hide();
        }
    });
}

/**
 * Consultation d'une fiche technique.
 *
 * Ouverte au clic, dans une fenêtre modale : une fiche longue doit pouvoir se
 * parcourir, et un panneau qui suit le curseur se ferme dès qu'on tente d'y
 * entrer pour faire défiler. Le survol se prête à un aperçu, pas à une lecture.
 *
 * La fiche n'est demandée qu'à l'ouverture, puis gardée en mémoire : rouvrir la
 * même ne redemande rien, et charger toutes les fiches d'un catalogue d'avance
 * transporterait des dizaines de kilo-octets que personne ne lirait.
 */
export function initNfoModal() {
    const modale = document.querySelector('[data-nfo-modal]');

    if (modale === null || typeof modale.showModal !== 'function') {
        return;
    }

    const corps = modale.querySelector('[data-nfo-body]');
    const titre = modale.querySelector('[data-nfo-title]');
    const marque = modale.querySelector('[data-nfo-generated]');
    const cache = new Map();
    let jeton = 0;

    const remplir = (charge) => {
        corps.textContent = charge.nfo;
        marque.hidden = !charge.generated;
    };

    document.addEventListener('click', async (evenement) => {
        const declencheur = evenement.target.closest('[data-nfo]');

        if (declencheur === null) {
            return;
        }

        // Le lien reste un lien : sans JavaScript il mène à la fiche complète
        // sur la page du torrent. On ne l'intercepte qu'une fois sûr d'ouvrir.
        evenement.preventDefault();

        const id = declencheur.dataset.nfo;
        const attendu = ++jeton;

        titre.textContent = declencheur.dataset.nfoTitle ?? 'Fiche technique';
        modale.showModal();
        corps.scrollTop = 0;

        if (cache.has(id)) {
            remplir(cache.get(id));
            return;
        }

        corps.textContent = 'Chargement de la fiche…';
        marque.hidden = true;

        try {
            const reponse = await fetch(`/torrents/${id}/nfo`, { credentials: 'same-origin' });

            if (!reponse.ok) {
                throw new Error('indisponible');
            }

            const charge = await reponse.json();
            cache.set(id, charge);

            // Une autre fiche a pu être ouverte pendant la requête.
            if (jeton === attendu) {
                remplir(charge);
            }
        } catch {
            if (jeton === attendu) {
                corps.textContent = 'La fiche n’a pas pu être chargée.';
            }
        }
    });

    modale.addEventListener('click', (evenement) => {
        if (evenement.target === modale) {
            modale.close();
        }
    });

    modale.querySelector('[data-nfo-close]')?.addEventListener('click', () => modale.close());

    // Échap est en principe géré par <dialog> lui-même. Le doubler coûte trois
    // lignes et garantit la sortie même si le focus a quitté la fenêtre — une
    // modale qu'on ne sait pas fermer est pire que pas de modale du tout.
    modale.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Escape') {
            evenement.preventDefault();
            modale.close();
        }
    });
}

/** Bascule un vote « Utile » sur un commentaire sans recharger la page. */
export function initCommentVotes() {
    document.querySelectorAll('[data-vote-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            const token = form.querySelector('[name="_token"]')?.value ?? '';
            const button = form.querySelector('[data-vote]');
            const count = button?.querySelector('[data-vote-count]');

            const body = new FormData();
            body.set('_token', token);

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body,
                });

                if (!response.ok) {
                    window.location.reload();

                    return;
                }

                const data = await response.json();

                if (count) {
                    count.textContent = String(data.count ?? 0);
                }

                button?.classList.toggle('comment-vote__button--active', Boolean(data.active));
                button?.setAttribute('aria-pressed', data.active ? 'true' : 'false');
            } catch {
                window.location.reload();
            }
        });
    });
}
