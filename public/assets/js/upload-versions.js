/**
 * Versions déjà présentes pour la fiche choisie, dans le formulaire d'upload.
 *
 * Écoute `tmdb:choisi`, émis quand une correspondance TMDB est retenue, et
 * liste ce qui existe déjà. Information seule : un doublon possible n'est
 * jamais refusé, la modération en est prévenue au dépôt. Les titres viennent
 * des membres : tout est construit en DOM, jamais en HTML injecté.
 */

const STATUTS = { active: 'En ligne', pending: 'En attente' };

// Ce qui fait une version vidéo, dans l'ordre où on la lit.
const GROUPES = ['resolution', 'source', 'codec-video', 'codec-audio', 'dynamique', 'langue-audio'];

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

function ligne(version) {
    const item = document.createElement('li');
    item.className = 'upload__version';

    const titre = version.status === 'active' ? document.createElement('a') : document.createElement('span');
    titre.className = 'upload__version-title';
    titre.textContent = version.title;

    if (version.status === 'active') {
        titre.href = `/torrents/${version.id}`;
        titre.target = '_blank';
        titre.rel = 'noopener';
    }

    const statut = document.createElement('span');
    statut.className = `badge upload__version-status upload__version-status--${version.status}`;
    statut.textContent = STATUTS[version.status] ?? version.status;

    const detail = document.createElement('span');
    detail.className = 'upload__version-detail';
    detail.textContent = `${formatBytes(version.size_bytes)} · ${version.seeders} seed`;

    item.append(titre, statut, detail);

    const pastilles = GROUPES.flatMap((g) => version.labels?.[g] ?? []);

    if (pastilles.length > 0) {
        const liste = document.createElement('span');
        liste.className = 'upload__version-tags';
        pastilles.forEach((nom) => {
            const pastille = document.createElement('span');
            pastille.className = 'badge upload__version-tag';
            pastille.textContent = nom;
            liste.append(pastille);
        });
        item.append(liste);
    }

    return item;
}

function afficher(zone, versions, provisoire, label) {
    const titre = document.createElement('h3');
    titre.className = 'upload__versions-title';
    const pour = provisoire && label ? ` pour « ${label} »` : '';
    titre.textContent = versions.length === 0
        ? `Aucune version de cette œuvre sur Veldra${pour}`
        : `Déjà sur Veldra${pour} (${versions.length})`;

    const contenu = [titre];

    if (versions.length > 0) {
        const note = document.createElement('p');
        note.className = 'upload__versions-note';
        note.textContent = provisoire
            ? 'Correspondance proposée : choisissez-la ci-dessous pour la confirmer. '
                + 'Vérifiez que votre version apporte quelque chose de différent.'
            : 'Vérifiez que votre version apporte quelque chose de différent '
                + '(résolution, source, langue). Un doublon possible est signalé à la modération.';

        const liste = document.createElement('ul');
        liste.className = 'upload__versions-list';
        versions.forEach((v) => liste.append(ligne(v)));
        contenu.push(note, liste);
    }

    zone.replaceChildren(...contenu);
    zone.hidden = false;
}

export function initUploadVersions() {
    const zone = document.querySelector('[data-existing-versions]');
    const formulaire = zone?.closest('form');

    if (!zone || !formulaire) {
        return;
    }

    let demande = 0;

    formulaire.addEventListener('tmdb:choisi', async (evenement) => {
        const { tmdbId, type, provisoire = false, label = '' } = evenement.detail;
        demande += 1;
        const courante = demande;

        if (!tmdbId) {
            zone.hidden = true;

            return;
        }

        const requete = new URLSearchParams({ tmdb_id: String(tmdbId), tmdb_type: type ?? '' });

        try {
            const reponse = await fetch(`/upload/versions?${requete}`, { credentials: 'same-origin' });
            const charge = await reponse.json();

            // Un choix plus récent a pris la place : sa réponse l'emporte.
            if (courante === demande && reponse.ok && Array.isArray(charge.versions)) {
                afficher(zone, charge.versions, provisoire, label);
            }
        } catch {
            zone.hidden = true;
        }
    });
}
