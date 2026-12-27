/**
 * Rendu d'un message du chat global.
 *
 * Tout est construit en DOM et posé en `textContent` : un message n'est jamais
 * interprété comme du HTML. Les mentions (@pseudo) sont découpées en nœuds
 * distincts, et un message qui mentionne le lecteur est mis en avant.
 */

const MENTION = /(^|[\s(>])@([\p{L}\p{N}_-]{2,32})/gu;

const bouton = (classe, libelle, contenu, action) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = `global-chat__action ${classe}`;
    b.setAttribute('aria-label', libelle);
    b.title = libelle;
    b.textContent = contenu;
    b.addEventListener('click', action);

    return b;
};

/** Texte du message, mentions isolées. Renvoie true si le lecteur est mentionné. */
function remplirTexte(cible, contenu, moi) {
    let dernier = 0;
    let mentionne = false;
    const moiNorm = moi.toLowerCase();

    for (const trouve of contenu.matchAll(MENTION)) {
        const debut = trouve.index + trouve[1].length;
        cible.append(contenu.slice(dernier, debut));

        const mention = document.createElement('span');
        mention.className = 'global-chat__mention';
        mention.textContent = `@${trouve[2]}`;

        if (trouve[2].toLowerCase() === moiNorm) {
            mention.classList.add('global-chat__mention--me');
            mentionne = true;
        }

        cible.append(mention);
        dernier = debut + trouve[2].length + 1;
    }

    cible.append(contenu.slice(dernier));

    return mentionne;
}

/** Barre de réactions d'un message : chaque réaction posée, cliquable. */
export function renderReactions(item, liste, ctx) {
    const barre = item.querySelector('.global-chat__reactions');
    barre.textContent = '';
    barre.hidden = liste.length === 0;

    liste.forEach((r) => {
        const pastille = document.createElement('button');
        pastille.type = 'button';
        pastille.className = 'global-chat__reaction' + (r.mine ? ' global-chat__reaction--mine' : '');
        pastille.setAttribute('aria-pressed', String(r.mine));
        pastille.textContent = `${r.emoji} ${r.count}`;
        pastille.addEventListener('click', () => ctx.onReact(Number(item.dataset.id), r.emoji));
        barre.append(pastille);
    });
}

/** Image jointe : un lien vers l'original, la vignette garde sa place avant chargement. */
function imageElement(m) {
    const lien = document.createElement('a');
    lien.className = 'global-chat__image-link';
    lien.href = m.image.url;
    lien.target = '_blank';
    lien.rel = 'noopener noreferrer';

    const image = document.createElement('img');
    image.className = 'global-chat__image';
    image.src = m.image.url;
    image.alt = `Image envoyée par ${m.author}`;
    image.loading = 'lazy';
    image.width = m.image.width;
    image.height = m.image.height;
    lien.append(image);

    return lien;
}

/** Petit menu déroulant sous le message (réactions, durées de silence). */
function menu(item, classe, choix) {
    const existant = item.querySelector(`.${classe}`);

    if (existant !== null) {
        existant.remove();
        return;
    }

    const boite = document.createElement('div');
    boite.className = `global-chat__menu ${classe}`;
    choix.forEach(([texte, action]) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'global-chat__menu-item';
        b.textContent = texte;
        b.addEventListener('click', () => {
            boite.remove();
            action();
        });
        boite.append(b);
    });
    item.append(boite);
}

/**
 * Élément d'un message.
 *
 * @param ctx { me, today, reactions, muteHours, canPost, onReply, onReact,
 *              onDelete, onReport, onMute }
 */
export function messageElement(m, ctx) {
    const item = document.createElement('li');
    item.className = 'global-chat__message';
    item.dataset.id = String(m.id);

    if (m.mine) {
        item.classList.add('global-chat__message--mine');
    }

    if (m.staff) {
        item.classList.add('global-chat__message--staff');
    }

    const tete = document.createElement('div');
    tete.className = 'global-chat__meta';

    const auteur = document.createElement('a');
    auteur.className = 'global-chat__author';
    auteur.href = `/profil/pseudo/${encodeURIComponent(m.author)}`;
    auteur.textContent = m.author;
    tete.append(auteur);

    if (m.staff && m.role !== '') {
        const role = document.createElement('span');
        role.className = 'global-chat__role';
        role.textContent = m.role;
        tete.append(role);
    }

    const heure = document.createElement('time');
    heure.className = 'global-chat__time';
    heure.textContent = m.date === ctx.today ? m.time : `${m.date} ${m.time}`;
    tete.append(heure);

    const texte = document.createElement('p');
    texte.className = 'global-chat__text';

    if (remplirTexte(texte, m.content, ctx.me)) {
        item.classList.add('global-chat__message--mention');
    }

    // Message sans texte (image seule) : pas de paragraphe vide.
    texte.hidden = m.content === '';

    const reactions = document.createElement('div');
    reactions.className = 'global-chat__reactions';
    reactions.hidden = true;

    const actions = document.createElement('div');
    actions.className = 'global-chat__actions';

    if (ctx.canPost) {
        if (!m.mine) {
            actions.append(bouton('', `Répondre à ${m.author}`, '↩', () => ctx.onReply(m.author)));
        }

        actions.append(bouton('', 'Réagir', '☺', () => menu(item, 'global-chat__menu--react',
            ctx.reactions.map((emoji) => [emoji, () => ctx.onReact(m.id, emoji)]))));
    }

    if (!m.mine) {
        actions.append(bouton('', 'Signaler ce message', '⚑', () => ctx.onReport(m.id)));
    }

    if (m.can_mute) {
        const libelles = { 1: '1 h', 24: '24 h', 168: '7 jours' };
        actions.append(bouton('', `Réduire ${m.author} au silence`, '🔇', () => menu(item, 'global-chat__menu--mute',
            ctx.muteHours.map((h) => [`Silence ${libelles[h] ?? `${h} h`}`, () => ctx.onMute(m.user_id, m.author, h)]))));
    }

    if (m.can_delete) {
        actions.append(bouton('global-chat__action--danger', 'Supprimer ce message', '×', () => ctx.onDelete(m.id, item)));
    }

    item.append(tete, texte);

    if (m.image) {
        item.append(imageElement(m));
    }

    item.append(reactions, actions);

    return item;
}
