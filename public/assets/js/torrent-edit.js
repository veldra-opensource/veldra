/**
 * Correction d'une publication : panneau « Retrouver l'œuvre ».
 *
 * À la différence de la publication, rien n'est appliqué d'office : le membre
 * choisit une correspondance, puis importe ce qui lui manque, un élément à la
 * fois. Le titre affiché n'est jamais touché — c'est celui du .torrent.
 */

import {
    applyCategory,
    applyExternalIds,
    applyGenres,
    descriptionFrom,
    fetchSuggestions,
    importImages,
    suggestionCard,
} from './suggestions.js';

const simplifier = (texte) => texte
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();

/**
 * Le titre cherché, sans l'année ni ce qui la suit (nom de release collé tel
 * quel dans le champ : « Assaut.2026.MULTi.1080p… » donne « assaut »).
 */
export function titreCherche(texte) {
    const mots = simplifier(texte).split(/[^a-z0-9]+/).filter(Boolean);
    const annee = mots.findIndex((mot) => /^(19|20)\d{2}$/.test(mot));

    return (annee > 0 ? mots.slice(0, annee) : mots).join(' ');
}

/**
 * Vrai quand aucune correspondance ne porte le titre cherché : un film récent
 * ou étranger n'a souvent, côté TMDB, que son titre original.
 */
export function aucunTitreProche(texte, resultats) {
    const cherche = titreCherche(texte);

    return cherche !== '' && !resultats.some(
        (r) => simplifier(String(r.title ?? '')).replace(/[^a-z0-9]+/g, ' ').trim().startsWith(cherche),
    );
}

export function initTmdbPanel() {
    const panneau = document.querySelector('[data-tmdb-panel]');
    const formulaire = document.querySelector('.upload__form');

    if (panneau === null || formulaire === null) {
        return;
    }

    const jeton = formulaire.querySelector('input[name="_token"]')?.value ?? '';
    const requete = panneau.querySelector('[data-tmdb-query]');
    const type = panneau.querySelector('[data-tmdb-kind]');
    const bouton = panneau.querySelector('[data-tmdb-search]');
    const statut = panneau.querySelector('[data-tmdb-status]');
    const liste = panneau.querySelector('[data-tmdb-results]');
    const choix = panneau.querySelector('[data-tmdb-chosen]');
    const choixTitre = panneau.querySelector('[data-tmdb-chosen-title]');
    const retour = panneau.querySelector('[data-tmdb-feedback]');
    const select = formulaire.querySelector('[data-category-select]');
    // Par le nom : l'identifiant dépend du composant de champ, le nom non.
    const description = formulaire.querySelector('[name="description"]');
    const captures = formulaire.querySelector('[data-screenshots]');
    const miniatures = [];
    let choisie = null;

    const vider = () => {
        miniatures.forEach((url) => URL.revokeObjectURL(url));
        miniatures.length = 0;
        liste.textContent = '';
    };

    const choisir = (s) => {
        choisie = s;
        // Les identifiants externes suivent toujours le choix : ils ne
        // s'affichent nulle part et servent à Radarr et Sonarr.
        applyExternalIds(formulaire, s);
        choixTitre.textContent = [s.title, s.year].filter(Boolean).join(' — ');
        retour.textContent = 'Les changements ne seront enregistrés qu’avec le bouton « Enregistrer ».';
        choix.hidden = false;
        vider();
        statut.textContent = 'Correspondance choisie. Importez ce dont vous avez besoin.';
    };

    const chercher = async () => {
        const texte = requete.value.trim();

        if (texte === '') {
            return;
        }

        bouton.disabled = true;
        statut.textContent = 'Recherche en cours…';
        vider();

        // Le type choisi dans le panneau, pas la catégorie du formulaire : celle-ci
        // peut justement être la chose à corriger.
        const resultats = await fetchSuggestions(jeton, texte, '', type?.value ?? null);
        bouton.disabled = false;

        if (resultats.length === 0) {
            statut.textContent = 'Aucune correspondance. Essayez avec le titre seul, sans l’année ni la qualité.';
            return;
        }

        statut.textContent = `${resultats.length} correspondance(s). Choisissez la bonne.`;

        if (aucunTitreProche(texte, resultats)) {
            statut.textContent += ' Aucun titre ne commence par votre recherche : essayez le titre original (souvent en anglais).';
        }

        resultats.forEach((s) => liste.append(suggestionCard(s, jeton, miniatures, choisir)));
    };

    const importer = async (quoi) => {
        if (choisie === null) {
            return;
        }

        if (quoi === 'description' && description !== null) {
            description.value = descriptionFrom(choisie);
            description.dispatchEvent(new Event('input', { bubbles: true }));
            retour.textContent = 'Description importée. Relisez-la avant d’enregistrer.';
        }

        if (quoi === 'classement' && select !== null) {
            applyCategory(select, choisie);
            applyGenres(select, choisie);
            retour.textContent = 'Catégorie et genres appliqués.';
        }

        if (quoi === 'images' && captures !== null) {
            retour.textContent = 'Import des images…';
            const ajoutees = await importImages(choisie, jeton, captures);
            retour.textContent = ajoutees > 0
                ? `${ajoutees} image(s) ajoutée(s) aux captures.`
                : 'Aucune image disponible pour cette correspondance.';
        }
    };

    bouton.addEventListener('click', chercher);
    requete.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Enter') {
            evenement.preventDefault();
            chercher();
        }
    });
    panneau.querySelectorAll('[data-tmdb-import]').forEach((b) => {
        b.addEventListener('click', () => importer(b.dataset.tmdbImport));
    });
}
