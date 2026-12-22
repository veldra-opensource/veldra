/**
 * File de validation des torrents — actions en masse.
 *
 * Gère les checkboxes de sélection, le compteur, et l'envoi des
 * formulaires bulk (approbation et refus).
 */
'use strict';

(function () {
    const checkboxes = document.querySelectorAll('.queue__checkbox');
    const selectAll = document.getElementById('select-all');
    const bulkCount = document.getElementById('bulk-count');
    const bulkApproveBtn = document.getElementById('bulk-approve-btn');
    const bulkRejectBtn = document.getElementById('bulk-reject-btn');
    const bulkCorrectionBtn = document.getElementById('bulk-correction-btn');
    const bulkRejectForm = document.getElementById('queue-bulk-reject');
    const bulkRejectIds = document.getElementById('bulk-reject-ids');
    const bulkRejectCancel = document.getElementById('bulk-reject-cancel');

    if (checkboxes.length === 0 || !bulkApproveBtn) return;

    function updateBulkBar() {
        const checked = document.querySelectorAll('.queue__checkbox:checked');
        const count = checked.length;
        bulkCount.textContent = count + ' sélectionné' + (count > 1 ? 's' : '');
        bulkApproveBtn.disabled = count === 0;
        bulkRejectBtn.disabled = count === 0;
        if (bulkCorrectionBtn) bulkCorrectionBtn.disabled = count === 0;
        if (selectAll) {
            selectAll.checked = count > 0 && count === checkboxes.length;
        }
    }

    checkboxes.forEach(function (cb) {
        cb.addEventListener('change', updateBulkBar);
    });

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(function (cb) {
                cb.checked = selectAll.checked;
            });
            updateBulkBar();
        });
    }

    if (bulkRejectBtn && bulkRejectForm) {
        bulkRejectBtn.addEventListener('click', function () {
            const checked = document.querySelectorAll('.queue__checkbox:checked');
            if (checked.length === 0) return;

            const ids = Array.from(checked).map(function (cb) { return cb.value; });
            if (bulkRejectIds) bulkRejectIds.value = ids.join(',');
            bulkRejectForm.hidden = false;
            bulkRejectForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    if (bulkRejectCancel) {
        bulkRejectCancel.addEventListener('click', function () {
            bulkRejectForm.hidden = true;
        });
    }

    updateBulkBar();

    // Le navigateur recoche seul les cases après un rechargement ou un retour
    // en arrière, sans signal : sans ce rappel, les boutons restent grisés
    // alors que la sélection est bien là.
    window.addEventListener('pageshow', updateBulkBar);
    window.addEventListener('load', updateBulkBar);
})();
