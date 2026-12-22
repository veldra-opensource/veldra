/**
 * « Fiches à vérifier » : case « tout sélectionner » de la page, compteur et
 * activation du bouton de correction. Pas de sélection entre les pages : la
 * correction se fait page par page, avec le filtre auteur.
 */
'use strict';

(function () {
    const cases = Array.from(document.querySelectorAll('.sheets__checkbox:not(:disabled)'));
    const toutes = document.getElementById('sheets-select-all');
    const compteur = document.getElementById('sheets-count');
    const bouton = document.getElementById('sheets-align-btn');

    if (cases.length === 0 || !bouton) return;

    function maj() {
        const n = cases.filter((c) => c.checked).length;
        compteur.textContent = n + ' sélectionné(s)';
        bouton.disabled = n === 0;
        if (toutes) {
            toutes.checked = n === cases.length;
            toutes.indeterminate = n > 0 && n < cases.length;
        }
    }

    toutes?.addEventListener('change', () => {
        cases.forEach((c) => { c.checked = toutes.checked; });
        maj();
    });
    cases.forEach((c) => c.addEventListener('change', maj));
    maj();
})();
