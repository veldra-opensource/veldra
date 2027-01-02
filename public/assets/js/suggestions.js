/**
 * Correspondances d'œuvres (TMDB, TVMaze, Open Library, iTunes).
 *
 * Partagé par la publication et la correction d'un torrent. Les cartes sont
 * construites en DOM, jamais en HTML injecté : les titres viennent d'un tiers.
 * Les images passent par le serveur : le CDN TMDB n'envoie pas d'en-têtes CORS
 * et la CSP n'autorise aucune image distante.
 */

/** Interroge le serveur ; renvoie une liste, vide en cas d'échec. */
export async function fetchSuggestions(jeton, requete, categoryId = '', kindHint = null) {
    const donnees = new FormData();
    donnees.append('_token', jeton);
    donnees.append('q', requete);

    if (categoryId !== '') {
        donnees.append('category_id', categoryId);
    }

    if (kindHint !== null) {
        donnees.append('kind_hint', kindHint);
    }

    try {
        const reponse = await fetch('/upload/suggestions', {
            method: 'POST',
            body: donnees,
            credentials: 'same-origin',
        });
        const charge = await reponse.json();

        return reponse.ok && Array.isArray(charge.suggestions) ? charge.suggestions : [];
    } catch {
        return [];
    }
}

async function fetchImage(jeton, url, usage = '') {
    const donnees = new FormData();
    donnees.append('_token', jeton);
    donnees.append('url', url);

    if (usage !== '') {
        donnees.append('use', usage);
    }

    const reponse = await fetch('/upload/suggestion-image', {
        method: 'POST',
        body: donnees,
        credentials: 'same-origin',
    });

    if (!reponse.ok) {
        return null;
    }

    const octets = await reponse.blob();

    return octets.type.startsWith('image/') ? octets : null;
}

/**
 * Carte d'une correspondance, avec son bouton « Choisir ».
 *
 * Les URL d'objet des miniatures sont ajoutées à `miniatures` : à l'appelant
 * de les révoquer quand la liste se vide.
 */
export function suggestionCard(s, jeton, miniatures, onChoose) {
    const item = document.createElement('li');
    item.className = 'suggest__item';

    const infos = document.createElement('div');
    infos.className = 'suggest__infos';

    const intitule = document.createElement('strong');
    intitule.className = 'suggest__title';
    intitule.textContent = s.title;

    const meta = document.createElement('span');
    meta.className = 'suggest__meta';
    meta.textContent = [s.kind_label, s.subtitle].filter(Boolean).join(' · ');

    infos.append(intitule, meta);

    if (s.summary !== '') {
        const resume = document.createElement('p');
        resume.className = 'suggest__summary';
        resume.textContent = s.summary;
        infos.append(resume);
    }

    const bouton = document.createElement('button');
    bouton.type = 'button';
    bouton.className = 'button button--small button--ghost';
    bouton.textContent = 'Choisir';
    bouton.addEventListener('click', () => onChoose(s));

    // Sans affiche (TVMaze et autres), la carte ne laisse pas de trou vide.
    if (typeof s.poster === 'string' && s.poster !== '') {
        const figure = document.createElement('figure');
        figure.className = 'suggest__figure';

        const miniature = document.createElement('img');
        miniature.className = 'suggest__thumb';
        miniature.alt = '';
        miniature.hidden = true;

        figure.append(miniature);
        item.append(figure);

        fetchImage(jeton, s.poster, 'thumb')
            .then((octets) => {
                if (octets === null) {
                    return;
                }

                const objet = URL.createObjectURL(octets);
                miniatures.push(objet);
                miniature.src = objet;
                miniature.hidden = false;
            })
            .catch(() => {});
    }

    item.append(infos, bouton);

    return item;
}

/** Sélectionne la catégorie de la correspondance, si le site la connaît. */
export function applyCategory(select, s) {
    const option = Array.from(select.options).find((o) => o.dataset.slug === s.category_slug);

    if (option !== undefined) {
        select.value = option.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

/**
 * Coche, dans le panneau de la catégorie choisie, les genres de la
 * correspondance. Ce que le classement du site ne connaît pas est ignoré.
 */
export function applyGenres(select, s) {
    if (!Array.isArray(s.genres) || s.genres.length === 0) {
        return;
    }

    const panneau = document.querySelector(`[data-attribute-panel="${select.value}"]`);
    const groupe = panneau === null
        ? undefined
        : Array.from(panneau.querySelectorAll('fieldset.attrs__group'))
            .find((g) => g.querySelector('.attrs__legend')?.textContent.includes('Genre'));

    if (groupe === undefined) {
        return;
    }

    const norm = (texte) => texte.trim().toLowerCase();
    const genres = s.genres.map(norm);

    groupe.querySelectorAll('input[type="checkbox"]').forEach((caseA) => {
        const pill = caseA.closest('label')?.querySelector('.attrs__pill');
        caseA.checked = pill !== null && genres.includes(norm(pill.textContent));
    });
}

/** Identifiants externes : Radarr et Sonarr retrouvent ainsi le torrent. */
export function applyExternalIds(formulaire, s) {
    // La nature accompagne l'identifiant TMDB : seul, il ne désigne rien,
    // `/movie/<id>` et `/tv/<id>` étant deux œuvres différentes.
    const nature = s.kind === 'movie' || s.kind === 'tv' ? s.kind : null;
    const champs = {
        '[data-tmdb-id]': s.tmdb_id,
        '[data-tmdb-type]': s.tmdb_id ? nature : null,
        '[data-imdb-id]': s.imdb_id,
        '[data-tvdb-id]': s.tvdb_id,
        '[data-musicbrainz-id]': s.musicbrainz_id,
    };

    Object.entries(champs).forEach(([selecteur, valeur]) => {
        const input = formulaire?.querySelector(selecteur);

        if (input) {
            input.value = valeur ?? '';
        }
    });

    // Prévient le formulaire : la liste des versions déjà présentes en dépend.
    formulaire?.dispatchEvent(new CustomEvent('tmdb:choisi', {
        detail: { tmdbId: s.tmdb_id ?? null, type: s.tmdb_id ? nature : null },
    }));
}

/** Description de départ, en Markdown, à partir de la correspondance. */
export function descriptionFrom(s) {
    let texte = `**${s.title}**`;

    if (s.year !== null && s.year !== undefined) {
        texte += ` (${s.year})`;
    }

    texte += '\n\n';

    if (s.subtitle !== '') {
        texte += `*${s.subtitle}*\n\n`;
    }

    if (s.summary !== '') {
        texte += `${s.summary}\n\n`;
    }

    return `${texte}— Correspondance ${s.kind_label} proposée via ${s.source}. À compléter.`;
}

/**
 * Ajoute l'affiche et le fond de la correspondance au champ de captures,
 * comme des images choisies par le membre : visibles, retirables.
 *
 * @returns {Promise<number>} Nombre d'images ajoutées.
 */
export async function importImages(s, jeton, input) {
    const urls = [s.poster, s.backdrop].filter((u) => typeof u === 'string' && u !== '');
    const transfert = new DataTransfer();

    Array.from(input.files ?? []).forEach((fichier) => transfert.items.add(fichier));

    let ajoutees = 0;

    for (const url of urls) {
        try {
            const octets = await fetchImage(jeton, url);

            if (octets === null) {
                continue;
            }

            const extension = { 'image/png': 'png', 'image/webp': 'webp' }[octets.type] ?? 'jpg';
            transfert.items.add(new File([octets], `affiche-${ajoutees + 1}.${extension}`, { type: octets.type }));
            ajoutees += 1;
        } catch {
            // Une image indisponible ne doit pas gêner le reste.
        }
    }

    if (ajoutees > 0) {
        input.files = transfert.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    return ajoutees;
}
