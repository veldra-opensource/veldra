/**
 * Page « À compléter » : tient à jour l'aperçu des fiches (ce qui manque,
 * attributs de la catégorie, team) et envoie les saisies en un seul champ
 * JSON. Le serveur revérifie tout.
 */

import { applyBulkValue, focusMissingFields, missingBulkGroups, missingOf, renderGroups, renderSheetAttributes } from './migration-sheet.js';

export function initPreview() {
    const form = document.querySelector('[data-migration-preview]');

    if (form === null) {
        return;
    }

    let groups = {};
    try {
        groups = JSON.parse(form.dataset.groups || '{}');
    } catch {
        groups = {};
    }

    const torrents = [...form.querySelectorAll('[data-migration-torrent]')];
    const tally = document.querySelector('[data-migration-tally]');
    const bulkFields = form.querySelector('[data-migration-bulk-fields]');
    const bulkOptions = form.querySelector('[data-migration-bulk-options]');
    const team = form.querySelector('#migration-team');

    const updateTeam = () => {
        for (const torrent of torrents) {
            const label = torrent.querySelector('[data-migration-team-label]');
            if (label && torrent.querySelector('.migration-torrent__kind').textContent.trim() !== 'Favori') {
                label.textContent = Number(team?.value) > 0 ? team.selectedOptions[0].textContent : 'publication individuelle';
            }
        }
    };
    team?.addEventListener('change', updateTeam);
    updateTeam();

    const updateBulkFields = () => {
        if (bulkFields === null || bulkOptions === null) {
            return;
        }

        const pending = missingBulkGroups(torrents);
        bulkFields.hidden = pending.size === 0;
        bulkOptions.replaceChildren();
        for (const { groups: fields, name } of pending.values()) {
            const label = document.createElement('label');
            const select = document.createElement('select');
            const apply = document.createElement('button');
            select.className = 'field__input';
            select.append(new Option('Choisir…', ''));
            for (const input of fields[0].querySelectorAll('input')) {
                select.append(new Option(input.parentElement.textContent.trim(), input.value));
            }
            apply.type = 'button';
            apply.className = 'button button--ghost button--small';
            apply.textContent = 'Appliquer';
            apply.disabled = true;
            select.addEventListener('change', () => { apply.disabled = select.value === ''; });
            apply.addEventListener('click', () => {
                applyBulkValue(fields, select.value, refresh);
                refreshTally();
            });
            label.className = 'field';
            label.append(name + ' (' + fields.length + ')', select);
            bulkOptions.append(label, apply);
        }
    };

    const refresh = (torrent) => {
        const missing = missingOf(torrent);
        const included = torrent.querySelector('[data-migration-include]').checked;
        const state = torrent.querySelector('[data-migration-state]');

        torrent.classList.toggle('is-incomplete', missing.length > 0);
        torrent.classList.toggle('is-excluded', !included);
        state.textContent = !included ? 'Non repris' : (missing.length === 0 ? 'Complet' : `Il manque : ${missing.join(', ')}`);
        if (torrent.dataset.fileIssue) {
            state.textContent = torrent.dataset.fileIssue;
        } else if (torrent.dataset.alreadyExists === '1' && included) {
            state.textContent = 'Déjà sur Veldra';
        }

        const title = torrent.querySelector('[data-migration-title]').value || '(sans titre)';
        torrent.querySelector('.migration-torrent__name').textContent = title;
        torrent.querySelector('[data-sheet-title]').textContent = title;

        const select = torrent.querySelector('[data-migration-category]');
        torrent.querySelector('[data-sheet-category]').textContent = select.value === '0'
            ? 'Catégorie à choisir'
            : select.options[select.selectedIndex].text;

        const sheetMissing = torrent.querySelector('[data-sheet-missing]');
        sheetMissing.hidden = missing.length === 0;
        sheetMissing.textContent = `Il manque : ${missing.join(', ')}. Complétez-le juste en dessous.`;

        renderSheetAttributes(torrent);

        return missing.length === 0;
    };

    const refreshTally = () => {
        const complete = torrents.filter((torrent) => !torrent.classList.contains('is-incomplete')).length;
        const kept = torrents.filter((torrent) => torrent.querySelector('[data-migration-include]').checked).length;

        if (tally !== null) {
            tally.textContent = `${complete} sur ${torrents.length} torrent(s) complet(s) · ${kept} retenu(s).`;
        }
        updateBulkFields();
    };

    for (const torrent of torrents) {
        const include = torrent.querySelector('[data-migration-include]');
        include.addEventListener('click', (event) => event.stopPropagation());
        include.addEventListener('change', () => { refresh(torrent); refreshTally(); });

        const updateVisibleFields = focusMissingFields(torrent);
        torrent.querySelector('[data-migration-category]').addEventListener('change', (event) => {
            renderGroups(torrent.querySelector('[data-migration-attributes]'), groups[event.target.value] ?? []);
            updateVisibleFields();
            refresh(torrent);
            refreshTally();
        });

        // Description modifiée : le rendu Markdown se fait à la publication,
        // l'aperçu montre le texte tel quel en attendant.
        torrent.querySelector('[data-migration-description]').addEventListener('input', (event) => {
            const preview = torrent.querySelector('[data-sheet-description]');
            preview.classList.add('migration-sheet__raw');
            preview.textContent = event.target.value;
        });

        torrent.addEventListener('input', () => { refresh(torrent); refreshTally(); });
        torrent.addEventListener('change', () => { refresh(torrent); refreshTally(); });
        refresh(torrent);
    }

    refreshTally();

    document.querySelectorAll('[data-migration-all]').forEach((button) => button.addEventListener('click', () => {
        for (const torrent of torrents) {
            const include = torrent.querySelector('[data-migration-include]');
            include.checked = !include.disabled && button.dataset.migrationAll === '1';
            refresh(torrent);
        }
        refreshTally();
    }));

    document.querySelector('[data-migration-incomplete]')?.addEventListener('click', () => {
        for (const torrent of torrents) {
            if (torrent.classList.contains('is-incomplete')) {
                torrent.querySelector('[data-migration-include]').checked = false;
                refresh(torrent);
            }
        }
        refreshTally();
    });

    form.addEventListener('submit', (event) => {
        const blocking = torrents.find((torrent) => torrent.querySelector('[data-migration-include]').checked
            && torrent.classList.contains('is-incomplete'));

        if (blocking !== undefined) {
            event.preventDefault();
            blocking.open = true;
            blocking.scrollIntoView({ behavior: 'smooth', block: 'start' });
            window.alert('Ce torrent n’est pas complet : complétez-le ou décochez-le avant de valider.');

            return;
        }

        // Tout l'aperçu part en un seul champ JSON : des centaines de champs
        // dépasseraient la limite de PHP (max_input_vars).
        const answers = {};

        for (const [name, value] of new FormData(form)) {
            const path = name.match(/^t((?:\[[^\]]*\])+)$/);

            if (path === null) {
                continue;
            }

            const keys = [...path[1].matchAll(/\[([^\]]*)\]/g)].map((match) => match[1]);
            let node = answers;

            keys.forEach((key, index) => {
                const last = index === keys.length - 1;
                const nextIsList = keys[index + 1] === '';

                if (key === '') {
                    node.push(value);

                    return;
                }

                if (last) {
                    node[key] = value;
                } else if (nextIsList && index + 1 === keys.length - 1) {
                    node[key] ??= [];
                    node = node[key];
                } else {
                    node[key] ??= {};
                    node = node[key];
                }
            });
        }

        form.querySelectorAll('[name^="t["]').forEach((field) => {
            field.disabled = true;
        });

        const payload = document.createElement('input');
        payload.type = 'hidden';
        payload.name = 'payload';
        payload.value = JSON.stringify(answers);
        form.append(payload);

        form.querySelector('[data-migration-validate]')?.setAttribute('disabled', 'disabled');
    });
}
