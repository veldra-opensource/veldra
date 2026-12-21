/**
 * Fiches « À compléter » : ce qui manque à une fiche, attributs de la
 * catégorie choisie, aperçu « comme publié » et compléments par lot.
 * Le serveur revérifie tout : ces contrôles ne servent qu'à guider.
 */

export function missingOf(torrent) {
    if (torrent.dataset.fileIssue) {
        return [torrent.dataset.fileIssue];
    }
    if (torrent.dataset.alreadyExists === '1') {
        return [];
    }

    const missing = [];

    if (torrent.querySelector('[data-migration-title]').value.trim() === '') {
        missing.push('Titre');
    }

    if (torrent.querySelector('[data-migration-description]').value.trim().length < 20) {
        missing.push('Description (20 caractères au moins)');
    }

    if (torrent.querySelector('[data-migration-category]').value === '0') {
        missing.push('Catégorie');

        return missing;
    }

    torrent.querySelectorAll('[data-migration-attributes] fieldset').forEach((group) => {
        const ok = group.dataset.required !== '1' || group.querySelector('input:checked') !== null;
        group.classList.toggle('is-missing', !ok);
        if (!ok) {
            missing.push(group.dataset.name);
        }
    });

    return missing;
}

export function renderGroups(container, groups) {
    const field = container.dataset.field;

    container.replaceChildren(...groups.map((group) => {
        const fieldset = document.createElement('fieldset');
        fieldset.className = 'migration-attr';
        fieldset.dataset.group = String(group.id);
        fieldset.dataset.required = group.required ? '1' : '0';
        fieldset.dataset.name = group.name;

        const legend = document.createElement('legend');
        legend.textContent = group.name + (group.required ? ' *' : '');
        fieldset.append(legend);

        for (const value of group.values) {
            const label = document.createElement('label');
            const input = document.createElement('input');
            label.className = 'migration-attr__value';
            input.type = group.multiple ? 'checkbox' : 'radio';
            input.name = `${field}[${group.id}][]`;
            input.value = String(value.id);
            label.append(input, ` ${value.name}`);
            fieldset.append(label);
        }

        return fieldset;
    }));
}

/** Recopie dans la fiche les caractéristiques cochées dans le formulaire. */
export function renderSheetAttributes(torrent) {
    const sheet = torrent.querySelector('[data-sheet-attributes]');
    const groups = [...torrent.querySelectorAll('[data-migration-attributes] fieldset')];

    sheet.replaceChildren(...groups.flatMap((group) => {
        const values = [...group.querySelectorAll('input:checked')].map((input) => input.parentElement.textContent.trim());

        if (values.length === 0 && group.dataset.required !== '1') {
            return [];
        }

        const wrapper = document.createElement('div');
        const label = document.createElement('p');
        const line = document.createElement('p');
        wrapper.className = 'torrent-attrs__group';
        label.className = 'torrent-attrs__label';
        label.textContent = group.dataset.name;
        line.className = 'torrent-attrs__values';

        if (values.length === 0) {
            const hole = document.createElement('span');
            hole.className = 'migration-sheet__hole';
            hole.textContent = 'il manque cette information';
            line.append(hole);
        }

        for (const value of values) {
            const chip = document.createElement('span');
            chip.className = 'torrent-attrs__value';
            chip.textContent = value;
            line.append(chip);
        }

        wrapper.append(label, line);

        return [wrapper];
    }));
}

export function focusMissingFields(torrent) {
    const button = torrent.querySelector('[data-migration-edit-all]');
    if (button === null) {
        return () => {};
    }

    const title = torrent.querySelector('[data-migration-title]');
    const category = torrent.querySelector('[data-migration-category]');
    const description = torrent.querySelector('[data-migration-description]');
    let showAll = false;

    const update = () => {
        const needed = {
            title: title.value.trim() === '',
            category: category.value === '0',
            description: description.value.trim().length < 20,
        };
        torrent.querySelectorAll('[data-migration-edit-field]').forEach((field) => {
            field.hidden = !showAll && !needed[field.dataset.migrationEditField];
        });
        torrent.querySelectorAll('[data-migration-attributes] fieldset').forEach((group) => {
            const missing = group.dataset.required === '1' && group.querySelector('input:checked') === null;
            group.hidden = !showAll && !missing;
        });
        button.textContent = showAll ? 'Afficher uniquement les champs manquants' : 'Modifier tous les champs';
    };

    button.hidden = false;
    button.addEventListener('click', () => {
        showAll = !showAll;
        update();
    });
    update();

    return update;
}

export function missingBulkGroups(torrents) {
    const pending = new Map();
    for (const torrent of torrents) {
        if (!torrent.querySelector('[data-migration-include]').checked || torrent.dataset.alreadyExists === '1') {
            continue;
        }

        for (const group of torrent.querySelectorAll('fieldset[data-required="1"]')) {
            if (group.querySelector('input:checked') === null) {
                const key = group.dataset.group;
                const entry = pending.get(key) ?? { groups: [], name: group.dataset.name };
                entry.groups.push(group);
                pending.set(key, entry);
            }
        }
    }

    return pending;
}

export function applyBulkValue(fields, value, refresh) {
    for (const field of fields) {
        const torrent = field.closest('[data-migration-torrent]');
        if (!torrent.querySelector('[data-migration-include]').checked || field.querySelector('input:checked') !== null) {
            continue;
        }
        const input = [...field.querySelectorAll('input')].find((item) => item.value === value);
        if (input) {
            input.checked = true;
            refresh(torrent);
        }
    }
}
