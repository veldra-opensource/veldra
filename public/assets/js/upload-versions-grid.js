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

/**
 * Résolutions possibles pour certaines sources. Un UHD BluRay est en 2160p, un
 * DVD n'est jamais en HD : afficher ces cases comme « libres » inviterait à
 * déposer quelque chose qui n'existe pas. Les autres sources ne sont pas
 * limitées (un BDRip ou un WEBRip peut être de toute résolution).
 */
const HD = ['4K / 2160p', '1440p', '1080p', '1080i', '720p'];
const SD = ['576p', '480p', 'SD'];
const RESOLUTIONS_POSSIBLES = {
    'UHD BluRay': ['4K / 2160p'],
    'BluRay Remux': ['4K / 2160p', '1080p', '1080i'],
    BluRay: HD,
    DVD: SD,
    DVDRip: SD,
};

/** Faux seulement pour une combinaison qui n'existe pas et que personne n'a déposée. */
function combinaisonPossible(rang, source) {
    const permises = RESOLUTIONS_POSSIBLES[source];

    return permises === undefined || permises.includes(rang);
}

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
    detail.textContent = `fiche n\u00b0${version.id} · ${formatBytes(version.size_bytes)} · ${version.seeders} seed`
        + (version.status === 'pending' ? ' · en attente' : '');

    ligne.append(lien, detail);

    return ligne;
}

function libelleEtat(etat, mesLangues) {
    const langues = mesLangues.join(' / ');

    if (etat === 'taken') {
        return `Place prise en ${langues}`;
    }

    if (etat === 'open') {
        return `Place libre en ${langues}`;
    }

    return 'Choisissez votre langue pour savoir';
}

/**
 * État d'une case : free (vide), taken (même langue : refusé), open (occupée
 * mais pas dans ta langue : libre pour toi) ou maybe (la langue n'est pas encore
 * choisie, on ne peut pas trancher). Le serveur reste juge ; ceci prévient.
 */
function etatDeLaCase(occupants, mesLangues) {
    if (occupants.length === 0) {
        return 'free';
    }

    if (mesLangues.length === 0) {
        return 'maybe';
    }

    const prise = occupants.some((v) => {
        const leurs = v.labels?.[LANGUE] ?? [];

        return mesLangues.some((langue) => leurs.includes(langue));
    });

    return prise ? 'taken' : 'open';
}

function legende() {
    const liste = document.createElement('ul');
    liste.className = 'version-grid__legend';
    [['free', 'Libre'], ['maybe', 'À préciser (langue)'], ['taken', 'Prise']].forEach(([etat, texte]) => {
        const item = document.createElement('li');
        item.className = `version-grid__legend-item version-grid__legend-item--${etat}`;
        item.textContent = texte;
        liste.append(item);
    });

    return liste;
}

/**
 * @param {Array<object>} versions Versions de l'œuvre, avec leurs libellés.
 * @param {HTMLFormElement} formulaire Pour lire les choix en cours.
 * @returns {HTMLElement|null} La grille (avec sa légende), ou null s'il n'y a rien à placer.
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
            const etat = etatDeLaCase(occupants, mesLangues);

            // Case inexistante : on ne la propose pas, sauf si une version s'y
            // trouve déjà ou si le membre l'a lui-même cochée.
            if (occupants.length === 0 && !choisie && !combinaisonPossible(rang, source)) {
                caseEl.classList.add('version-grid__cell--na');
                caseEl.textContent = '\u2014';
                caseEl.title = 'Cette combinaison n\u2019existe pas';
                grille.append(caseEl);

                return;
            }

            caseEl.classList.add(`version-grid__cell--${etat}`);

            if (choisie) {
                caseEl.classList.add('version-grid__cell--mine');
            }

            if (etat === 'free') {
                caseEl.textContent = choisie ? 'Vous pouvez publier ici' : 'Libre';
            } else {
                const statut = document.createElement('strong');
                statut.className = 'version-grid__status';
                statut.textContent = libelleEtat(etat, mesLangues);
                const legende = document.createElement('span');
                legende.className = 'version-grid__detail';
                legende.textContent = 'Déjà en ligne :';
                caseEl.append(statut, legende);
                occupants.forEach((v) => caseEl.append(versionDansCase(v)));
            }

            if (choisie && etat === 'taken') {
                const alerte = document.createElement('strong');
                alerte.className = 'version-grid__alert';
                alerte.textContent = 'Envoi refusé : changez de langue, de source ou de résolution';
                caseEl.append(alerte);
            } else if (choisie && etat === 'open') {
                const ok = document.createElement('strong');
                ok.className = 'version-grid__ok';
                ok.textContent = 'Vous pouvez publier ici';
                caseEl.append(ok);
            }

            grille.append(caseEl);
        });
    });

    const enveloppe = document.createElement('div');
    enveloppe.className = 'version-grid-wrap';
    enveloppe.append(legende(), grille);

    return enveloppe;
}
