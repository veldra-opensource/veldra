/**
 * File de validation des torrents — actions en masse.
 *
 * Gère les cases de sélection, le compteur et l'envoi des formulaires
 * groupés (approbation, demande de correction, refus). La sélection suit le
 * staff d'une page à l'autre (sessionStorage, propre à l'onglet) : la file
 * est paginée, et cocher « tout » page par page ne doit rien perdre.
 */
'use strict';

(function () {
    const CLE = 'queue-selection';
    const checkboxes = Array.from(document.querySelectorAll('.queue__checkbox'));
    const selectAll = document.getElementById('select-all');
    const bulkCount = document.getElementById('bulk-count');
    const bulkApproveBtn = document.getElementById('bulk-approve-btn');
    const bulkRejectBtn = document.getElementById('bulk-reject-btn');
    const bulkClearBtn = document.getElementById('bulk-clear-btn');
    const bulkForm = document.getElementById('queue-bulk');
    const bulkRejectForm = document.getElementById('queue-bulk-reject');
    const bulkRejectIds = document.getElementById('bulk-reject-ids');
    const bulkRejectCancel = document.getElementById('bulk-reject-cancel');

    if (checkboxes.length === 0 || !bulkApproveBtn) return;

    function lire() {
        try {
            const brut = JSON.parse(window.sessionStorage.getItem(CLE) ?? '[]');
            return new Set(Array.isArray(brut) ? brut.map(String) : []);
        } catch (e) {
            return new Set();
        }
    }

    // Changer d'auteur repart d'une sélection vide : une case cochée pour un
    // auteur ne doit jamais suivre le staff chez un autre.
    const barre = document.querySelector('.queue__bulk-bar');
    const portee = barre?.dataset.queueScope ?? '';
    try {
        if ((window.sessionStorage.getItem(CLE + '-scope') ?? '') !== portee) {
            window.sessionStorage.removeItem(CLE);
        }
        window.sessionStorage.setItem(CLE + '-scope', portee);
    } catch (e) {
        // Stockage refusé : rien à retenir d'une page à l'autre.
    }

    const selection = lire();

    function ecrire() {
        try {
            window.sessionStorage.setItem(CLE, JSON.stringify(Array.from(selection)));
        } catch (e) {
            // Stockage refusé : la sélection ne suit plus entre les pages, rien de plus.
        }
    }

    function updateBulkBar() {
        // Le navigateur recoche seul les cases après un rechargement : elles comptent.
        checkboxes.forEach(function (cb) {
            if (cb.checked) selection.add(cb.value);
        });

        const total = selection.size;
        const surPage = checkboxes.filter(function (cb) { return cb.checked; }).length;
        const ailleurs = total - surPage;

        bulkCount.textContent = total + ' sélectionné' + (total > 1 ? 's' : '')
            + (ailleurs > 0 ? ' (dont ' + ailleurs + ' sur d\u2019autres pages)' : '');
        bulkApproveBtn.disabled = total === 0;
        bulkRejectBtn.disabled = total === 0;
        if (bulkClearBtn) bulkClearBtn.hidden = total === 0;
        if (selectAll) {
            selectAll.checked = surPage > 0 && surPage === checkboxes.length;
        }
        ecrire();
    }

    checkboxes.forEach(function (cb) {
        cb.checked = cb.checked || selection.has(cb.value);
        cb.addEventListener('change', function () {
            if (cb.checked) selection.add(cb.value); else selection.delete(cb.value);
            updateBulkBar();
        });
    });

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(function (cb) {
                cb.checked = selectAll.checked;
                if (cb.checked) selection.add(cb.value); else selection.delete(cb.value);
            });
            updateBulkBar();
        });
    }

    if (bulkClearBtn) {
        bulkClearBtn.addEventListener('click', function () {
            selection.clear();
            checkboxes.forEach(function (cb) { cb.checked = false; });
            updateBulkBar();
        });
    }

    // Les publications cochées sur d'autres pages ne sont pas dans le
    // formulaire : on les y joint au moment de l'envoi, puis on repart de zéro.
    if (bulkForm) {
        bulkForm.addEventListener('submit', function () {
            bulkForm.querySelectorAll('input[data-selection-autre]').forEach(function (champ) { champ.remove(); });
            const surPage = new Set(checkboxes.map(function (cb) { return cb.value; }));

            selection.forEach(function (id) {
                if (surPage.has(id)) return;
                const champ = document.createElement('input');
                champ.type = 'hidden';
                champ.name = 'torrent_ids[]';
                champ.value = id;
                champ.setAttribute('data-selection-autre', '');
                bulkForm.append(champ);
            });

            selection.clear();
            ecrire();
        });
    }

    if (bulkRejectBtn && bulkRejectForm) {
        bulkRejectBtn.addEventListener('click', function () {
            if (selection.size === 0) return;

            if (bulkRejectIds) bulkRejectIds.value = Array.from(selection).join(',');
            bulkRejectForm.hidden = false;
            bulkRejectForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });

        bulkRejectForm.addEventListener('submit', function () {
            selection.clear();
            ecrire();
        });
    }

    if (bulkRejectCancel) {
        bulkRejectCancel.addEventListener('click', function () {
            bulkRejectForm.hidden = true;
        });
    }

    updateBulkBar();

    // Retour en arrière ou fin de chargement : les cases peuvent être restaurées après coup.
    window.addEventListener('pageshow', updateBulkBar);
    window.addEventListener('load', updateBulkBar);
})();
