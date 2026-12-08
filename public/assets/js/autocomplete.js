/**
 * Suggestions à la frappe, génériques.
 *
 * Deux familles de champs :
 *  - `[data-username-suggest]` — recherche de membres (pseudo + avatar).
 *    Comportement historique, conservé tel quel.
 *  - `[data-autocomplete]` — recherche libre, configurée par attributs :
 *      `data-endpoint`  URL JSON renvoyant `{items: [...]}` (obligatoire)
 *      `data-label`     clé de l'item à afficher (défaut « label »)
 *      `data-meta`      clé secondaire, affichée en petite note (défaut : aucune)
 *      `data-value`     clé portant la valeur à remettre au formulaire
 *      `data-target`    sélecteur de l'entrée cachée à remplir
 *      `data-submit`    présent : envoyer le formulaire dès le choix
 *      `data-href`      clé portant l'adresse d'une proposition : la choisir
 *                       y conduit (barre de recherche globale)
 *
 * Sans JavaScript, le champ reste un champ texte ordinaire et le formulaire
 * fonctionne — le serveur résout l'entité de toute façon.
 */

/** En deçà, la liste énumérerait les entrées au lieu de les filtrer. */
const MIN_LENGTH = 2;

/** Frappe rapide : on attend la fin du mot plutôt qu'une requête par touche. */
const DEBOUNCE_MS = 200;

export function initAutocomplete() {
    document.querySelectorAll('[data-username-suggest], [data-autocomplete]').forEach(attacher);
}

/**
 * Une proposition ne conduit qu'à une page du site.
 *
 * L'adresse vient du serveur, mais elle traverse une réponse JSON : la
 * vérifier ici coûte une ligne et ferme définitivement la porte à un
 * `javascript:` ou à une redirection vers un autre domaine, quelle que soit
 * la source qui alimentera cette liste demain.
 */
function interne(adresse) {
    return adresse.startsWith('/') && !adresse.startsWith('//');
}

function attacher(input) {
    const options = input.hasAttribute('data-username-suggest')
        ? {
            endpoint: '/recherche/utilisateurs',
            label: 'username',
            meta: null,
            value: '',
            target: null,
            avatar: 'avatar',
            submit: false,
        }
        : {
            endpoint: input.dataset.endpoint ?? '',
            label: input.dataset.label ?? 'label',
            meta: input.dataset.meta ?? null,
            value: input.dataset.value ?? '',
            target: input.dataset.target ?? null,
            avatar: input.dataset.avatar ?? null,
            submit: input.hasAttribute('data-submit'),
            // Clé portant l'adresse d'une proposition : la choisir y conduit
            // directement, au lieu de recopier son libellé dans le champ.
            href: input.dataset.href ?? null,
        };

    if (options.endpoint === '') {
        return;
    }

    const boite = document.createElement('ul');
    boite.className = 'suggest';
    boite.hidden = true;
    boite.setAttribute('role', 'listbox');

    // L'input est enveloppé plutôt que d'ancrer la liste sur le champ entier :
    // celui-ci contient aussi la légende, et la liste se serait affichée sous
    // elle, décollée de la saisie. L'enveloppe épouse exactement l'input.
    const hote = document.createElement('div');
    hote.className = 'suggest-host';
    input.parentNode.insertBefore(hote, input);
    hote.append(input, boite);

    let minuteur = null;
    let actif = -1;
    let propositions = [];

    const fermer = () => {
        boite.hidden = true;
        boite.textContent = '';
        actif = -1;
        propositions = [];
        input.setAttribute('aria-expanded', 'false');
    };

    const choisir = (item) => {
        const adresse = options.href === null ? null : item[options.href];

        if (typeof adresse === 'string' && interne(adresse)) {
            fermer();
            window.location.assign(adresse);

            return;
        }

        input.value = item[options.label] ?? '';

        if (options.target !== null) {
            const cible = input.form?.querySelector(options.target);
            if (cible !== null && cible !== undefined) {
                cible.value = String(item[options.value] ?? '');
            }
        }

        fermer();

        if (options.submit) {
            input.form?.submit();
        } else {
            input.focus();
        }
    };

    const surligner = (index) => {
        actif = index;

        Array.from(boite.children).forEach((li, i) => {
            li.classList.toggle('suggest__item--active', i === index);
            li.setAttribute('aria-selected', String(i === index));
        });
    };

    const dessiner = (items) => {
        boite.textContent = '';
        propositions = items;

        if (items.length === 0) {
            fermer();

            return;
        }

        items.forEach((item, index) => {
            const li = document.createElement('li');
            li.className = 'suggest__item';
            li.setAttribute('role', 'option');

            if (options.avatar !== null && item[options.avatar] !== null && item[options.avatar] !== undefined) {
                const img = document.createElement('img');
                img.className = 'suggest__avatar';
                img.src = item[options.avatar];
                img.alt = '';
                img.loading = 'lazy';
                li.append(img);
            }

            const intitule = document.createElement('span');
            // textContent et non innerHTML : la valeur vient de la base, elle
            // n'a aucune raison d'être interprétée comme du balisage.
            intitule.textContent = item[options.label] ?? '';
            li.append(intitule);

            if (options.meta !== null && item[options.meta] !== null && item[options.meta] !== undefined) {
                const meta = document.createElement('span');
                meta.className = 'suggest__meta';
                meta.textContent = String(item[options.meta]);
                li.append(meta);
            }

            li.addEventListener('mousedown', (evenement) => {
                // mousedown plutôt que click : au click, le champ a déjà perdu
                // le focus et la liste s'est refermée.
                evenement.preventDefault();
                choisir(item);
            });

            li.addEventListener('mouseenter', () => surligner(index));
            boite.append(li);
        });

        // La liste épouse l'input, pas l'enveloppe : un champ plus étroit que
        // son conteneur — c'est le cas du formulaire de bonus — verrait sinon
        // la liste déborder à sa droite. Les mesures passent par des variables
        // CSS, jamais par un attribut style que la CSP refuserait.
        boite.style.setProperty('--suggest-top', `${input.offsetTop + input.offsetHeight}px`);
        boite.style.setProperty('--suggest-left', `${input.offsetLeft}px`);
        boite.style.setProperty('--suggest-width', `${input.offsetWidth}px`);

        boite.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        surligner(-1);
    };

    const chercher = async () => {
        const terme = input.value.trim();

        if (terme.length < MIN_LENGTH) {
            fermer();

            return;
        }

        try {
            const reponse = await fetch(`${options.endpoint}?q=${encodeURIComponent(terme)}`, {
                credentials: 'same-origin',
            });

            if (!reponse.ok) {
                fermer();

                return;
            }

            const charge = await reponse.json();

            // La saisie a pu changer pendant la requête : n'afficher que ce qui
            // correspond encore à ce qui est écrit.
            if (input.value.trim() === terme) {
                dessiner(charge.items ?? []);
            }
        } catch {
            fermer();
        }
    };

    input.setAttribute('autocomplete', 'off');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');

    input.addEventListener('input', () => {
        window.clearTimeout(minuteur);
        minuteur = window.setTimeout(chercher, DEBOUNCE_MS);
    });

    input.addEventListener('keydown', (evenement) => {
        if (boite.hidden || propositions.length === 0) {
            return;
        }

        if (evenement.key === 'ArrowDown') {
            evenement.preventDefault();
            surligner((actif + 1) % propositions.length);
        } else if (evenement.key === 'ArrowUp') {
            evenement.preventDefault();
            surligner(actif <= 0 ? propositions.length - 1 : actif - 1);
        } else if (evenement.key === 'Enter' && actif >= 0) {
            // Entrée ne valide le formulaire que si aucune proposition n'est
            // surlignée : autrement, elle choisit celle qui l'est.
            evenement.preventDefault();
            choisir(propositions[actif]);
        } else if (evenement.key === 'Escape') {
            fermer();
        }
    });

    input.addEventListener('blur', () => window.setTimeout(fermer, 100));
}
