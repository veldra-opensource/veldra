/**
 * Grille des versions d'une œuvre : résolution en lignes, source en colonnes.
 *
 * Une case est une place. Elle liste ce qui l'occupe (langue, codec, taille) ou
 * reste libre. Quand les choix du formulaire tombent sur une place prise, la
 * case l'annonce : le serveur refusera le dépôt, autant le dire avant.
 * Tout est construit en DOM : les titres viennent des membres.
 */

const LIGNES = 'resolution';
const COLONNES = 'source';
const LANGUE = 'langue-audio';

function formatBytes(octets) {
    const unites = ['o', 'Ko', 'Mo', 'Go', 'To'];
    let valeur = octets;
    let rang = 0;

    while (valeur >= 1024 && rang < unites.length - 1) {
        valeur /= 1024;
        rang += 1;
    }

    return `${valeur.toFixed(rang === 0 ? 0 : 2)} ${unites[rang]}`;
}

/** Panneau d'attributs de la catégorie choisie, s'il y en a un d'affiché. */
function panneau(formulaire) {
    return formulaire.querySelector('[data-attribute-panel]:not([hidden])');
}

function libelle(entree) {
    return entree.closest('label')?.querySelector('.attrs__pill')?.textContent?.trim() ?? '';
}

function proposes(formulaire, groupe) {
    const zone = panneau(formulaire);

    if (!zone) {
        return [];
    }

    return [...zone.querySelectorAll(`input[name="attributes[${groupe}][]"]`)].map(libelle).filter(Boolean);
}

function coches(formulaire, groupe) {
    const zone = panneau(formulaire);

    if (!zone) {
        return [];
    }

    return [...zone.querySelectorAll(`input[name="attributes[${groupe}][]"]:checked`)].map(libelle).filter(Boolean);
}

export function placeComplete(version) {
    return (version.labels?.[LIGNES] ?? []).length > 0 && (version.labels?.[COLONNES] ?? []).length > 0;
}

function unique(liste) {
    return [...new Set(liste)];
}

function versionDansCase(version) {
    const ligne = document.createElement('div');
    ligne.className = 'version-grid__entry';

    const langues = (version.labels?.[LANGUE] ?? []).join(' ');
    const codec = (version.labels?.['codec-video'] ?? []).join(' ');
    const texte = [langues, codec].filter(Boolean).join(' · ');

    const lien = version.status === 'active' ? document.createElement('a') : document.createElement('span');
    lien.textContent = texte || 'Langue non précisée';

    if (version.status === 'active') {
        lien.href = `/torrents/${version.id}`;
        lien.target = '_blank';
        lien.rel = 'noopener';
    }

    const detail = document.createElement('span');
    detail.className = 'version-grid__detail';
    detail.textContent = `${formatBytes(version.size_bytes)} · ${version.seeders} seed`
        + (version.status === 'pending' ? ' · en attente' : '');

    ligne.append(lien, detail);

    return ligne;
}

/**
 * @param {Array<object>} versions Versions de l'œuvre, avec leurs libellés.
 * @param {HTMLFormElement} formulaire Pour lire les choix en cours.
 * @returns {HTMLElement|null} La grille, ou null s'il n'y a rien à placer.
 */
export function construireGrille(versions, formulaire) {
    const placees = versions.filter(placeComplete);

    if (placees.length === 0) {
        return null;
    }

    const maResolution = coches(formulaire, LIGNES);
    const maSource = coches(formulaire, COLONNES);
    // Seules les lignes et colonnes utiles : celles où une version existe et
    // celles que le membre a cochées. Toutes les afficher donnerait une grille
    // de quinze colonnes, illisible, faite presque uniquement de cases libres.
    const rangsUtiles = new Set([...placees.flatMap((v) => v.labels[LIGNES]), ...maResolution]);
    const sourcesUtiles = new Set([...placees.flatMap((v) => v.labels[COLONNES]), ...maSource]);
    const rangs = unique([...proposes(formulaire, LIGNES), ...placees.flatMap((v) => v.labels[LIGNES])])
        .filter((nom) => rangsUtiles.has(nom));
    const sources = unique([...proposes(formulaire, COLONNES), ...placees.flatMap((v) => v.labels[COLONNES])])
        .filter((nom) => sourcesUtiles.has(nom));
    const mesLangues = coches(formulaire, LANGUE);

    const grille = document.createElement('div');
    grille.className = 'version-grid';
    grille.dataset.cols = String(sources.length);
    grille.setAttribute('role', 'table');
    grille.setAttribute('aria-label', 'Versions déjà présentes, par résolution et source');

    const coin = document.createElement('div');
    coin.className = 'version-grid__corner';
    grille.append(coin);
    sources.forEach((nom) => {
        const tete = document.createElement('div');
        tete.className = 'version-grid__head';
        tete.textContent = nom;
        grille.append(tete);
    });

    rangs.forEach((rang) => {
        const entete = document.createElement('div');
        entete.className = 'version-grid__head version-grid__head--row';
        entete.textContent = rang;
        grille.append(entete);

        sources.forEach((source) => {
            const occupants = placees.filter(
                (v) => v.labels[LIGNES].includes(rang) && v.labels[COLONNES].includes(source),
            );
            const caseEl = document.createElement('div');
            caseEl.className = 'version-grid__cell';
            const choisie = maResolution.includes(rang) && maSource.includes(source);

            if (occupants.length === 0) {
                caseEl.classList.add('version-grid__cell--free');
                caseEl.textContent = choisie ? 'Ta version : place libre' : 'Libre';
            } else {
                occupants.forEach((v) => caseEl.append(versionDansCase(v)));
            }

            if (choisie) {
                caseEl.classList.add('version-grid__cell--mine');
                const prise = occupants.some((v) => {
                    const leurs = v.labels?.[LANGUE] ?? [];

                    return mesLangues.length > 0 && mesLangues.some((langue) => leurs.includes(langue));
                });

                if (prise) {
                    caseEl.classList.add('version-grid__cell--taken');
                    const alerte = document.createElement('strong');
                    alerte.className = 'version-grid__alert';
                    alerte.textContent = 'Place prise : l\u2019envoi sera refusé';
                    caseEl.prepend(alerte);
                }
            }

            grille.append(caseEl);
        });
    });

    return grille;
}
