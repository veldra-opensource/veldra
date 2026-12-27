/**
 * Comportements d'interface partagés.
 *
 * Tout est branché par attribut de données : le HTML déclare ce qu'il est,
 * le script n'a aucune liste de sélecteurs propres à une page.
 */

/**
 * Menus déroulants (compte, notifications).
 *
 * Un seul menu ouvert à la fois, fermeture au clic extérieur et à Échap.
 */
/**
 * Confirmation avant une action qui ne s'annule pas d'un clic — suppression,
 * validation d'un don, levée d'une sanction. Global (pas propre au forum) :
 * un formulaire d'administration mérite la même garde qu'un post supprimé.
 */
export function initConfirmations() {
    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm ?? 'Confirmer ?')) {
                event.preventDefault();
            }
        });
    });

    // Bouton d'envoi qui porte lui-même la question : un formulaire peut avoir
    // plusieurs boutons dont un seul est dangereux (maintenance, bannissement).
    // La confirmation se pose sur le clic, avant l'envoi du formulaire.
    document.querySelectorAll('button[data-confirm]').forEach((button) => {
        button.addEventListener('click', (event) => {
            if (!window.confirm(button.dataset.confirm ?? 'Confirmer ?')) {
                event.preventDefault();
            }
        });
    });
}

/**
 * Liste déroulante qui applique son choix d'un clic.
 *
 * Remplace `onchange="this.form.submit()"` : la CSP interdit tout script en
 * ligne, le navigateur ignorait donc l'attribut sans rien dire.
 */
export function initAutoSubmit() {
    document.querySelectorAll('select[data-autosubmit]').forEach((select) => {
        select.addEventListener('change', () => select.form?.requestSubmit());
    });
}

export function initDropdowns() {
    const hosts = document.querySelectorAll('[data-component="dropdown"]');

    const closeAll = (except = null) => {
        hosts.forEach((host) => {
            if (host === except) {
                return;
            }

            host.querySelector('[data-dropdown-panel]')?.setAttribute('hidden', '');
            host.querySelector('[data-dropdown-trigger]')?.setAttribute('aria-expanded', 'false');
        });
    };

    hosts.forEach((host) => {
        const trigger = host.querySelector('[data-dropdown-trigger]');
        const panel = host.querySelector('[data-dropdown-panel]');

        if (!trigger || !panel) {
            return;
        }

        trigger.addEventListener('click', (event) => {
            event.stopPropagation();
            const willOpen = panel.hasAttribute('hidden');

            closeAll(host);
            panel.toggleAttribute('hidden', !willOpen);
            trigger.setAttribute('aria-expanded', String(willOpen));
        });

        // Un clic à l'intérieur du panneau ne doit pas le refermer.
        panel.addEventListener('click', (event) => event.stopPropagation());
    });

    document.addEventListener('click', () => closeAll());

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeAll();
        }
    });
}

/** Barre latérale escamotable sur écran étroit. */
export function initSidebar() {
    const sidebar = document.querySelector('[data-sidebar]');
    const toggle = document.querySelector('[data-sidebar-toggle]');
    const scrim = document.querySelector('[data-sidebar-scrim]');

    if (!sidebar || !toggle) {
        return;
    }

    const setOpen = (open) => {
        sidebar.dataset.open = String(open);
        toggle.setAttribute('aria-expanded', String(open));
        scrim?.toggleAttribute('hidden', !open);
    };

    toggle.addEventListener('click', () => setOpen(sidebar.dataset.open !== 'true'));
    scrim?.addEventListener('click', () => setOpen(false));

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            setOpen(false);
        }
    });
}

/**
 * Rétraction de la barre latérale sur écran large.
 *
 * Un clic sur le chevron réduit la barre aux seules icônes ; un second clic la
 * rouvre en entier. Le choix est mémorisé par navigateur, et ignoré sur écran
 * étroit où la barre devient un panneau superposé (le CSS s'en charge).
 *
 * L'état est porté par <html> (data-sidebar-collapsed) : le script du <head>
 * le pose avant le premier rendu pour éviter le clignotement, et ce module ne
 * fait que le synchroniser avec le bouton et la préférence mémorisée.
 */
export function initSidebarCollapse() {
    const sidebar = document.querySelector('[data-sidebar-collapsible]');
    const toggle = document.querySelector('[data-sidebar-collapse]');

    if (!sidebar || !toggle) {
        return;
    }

    const STORAGE_KEY = 'veldra.sidebar.collapsed';
    const desktop = window.matchMedia('(min-width: 64rem)');
    const root = document.documentElement;

    const apply = (collapsed) => {
        root.toggleAttribute('data-sidebar-collapsed', collapsed);
        toggle.setAttribute('aria-expanded', String(!collapsed));
        toggle.setAttribute('aria-label', collapsed ? 'Déplier la barre latérale' : 'Réduire la barre latérale');
        toggle.title = collapsed ? 'Déplier la barre latérale' : 'Réduire la barre latérale';
    };

    // Préférence mémorisée, appliquée seulement sur écran large. Le script du
    // <head> l'a déjà posée avant le premier rendu ; on synchronise le bouton.
    if (desktop.matches) {
        apply(localStorage.getItem(STORAGE_KEY) === 'true');
    }

    toggle.addEventListener('click', () => {
        const collapsed = !root.hasAttribute('data-sidebar-collapsed');
        apply(collapsed);
        localStorage.setItem(STORAGE_KEY, String(collapsed));
    });
}

/**
 * Raccourci Ctrl/Cmd + K vers la recherche globale.
 */
export function initSearchShortcut() {
    const input = document.querySelector('[data-search-input]');

    if (!input) {
        return;
    }

    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            input.focus();
            input.select();
        }
    });
}

/**
 * Applique les valeurs calculées côté serveur aux propriétés CSS.
 *
 * La CSP interdit les attributs `style` : le serveur passe donc les valeurs par
 * `data-*`, et ce script les recopie dans des variables CSS.
 */
export function applyDataDrivenStyles() {
    document.querySelectorAll('[data-progress]').forEach((element) => {
        element.style.setProperty('--progress', element.dataset.progress);
    });

    document.querySelectorAll('[data-badge-color]').forEach((element) => {
        element.style.setProperty('--badge-color', element.dataset.badgeColor);
    });

    // Hauteur des barres d'un histogramme : calculée côté serveur, appliquée
    // ici en variable CSS plutôt qu'en attribut style, que la CSP bloquerait.
    document.querySelectorAll('[data-bar-height]').forEach((element) => {
        element.style.setProperty('--bar-height', `${element.dataset.barHeight}%`);
    });

    // La couleur d'une team teinte son badge et le liseré de la carte : elle
    // est posée sur la carte entière, pas seulement sur le badge.
    document.querySelectorAll('[data-team-color]').forEach((element) => {
        const color = element.dataset.teamColor;
        element.style.setProperty('--team-color', color);
        element.closest('[data-torrent-card]')?.style.setProperty('--team-color', color);
    });
}

/**
 * Valeurs sensibles : révélation et copie.
 *
 * La copie passe par l'API presse-papiers quand elle est disponible, et
 * retombe sur une sélection du champ sinon — le membre garde alors la main
 * avec le raccourci de son système.
 */
export function initSecrets() {
    document.querySelectorAll('[data-component="secret"]').forEach((host) => {
        const input = host.querySelector('[data-secret-value]');
        const toggle = host.querySelector('[data-secret-toggle]');
        const copy = host.querySelector('[data-secret-copy]');

        // Deux formes de masquage : le champ entier (type password) ou un
        // fragment caviardé au milieu d'une valeur par ailleurs lisible — la
        // clé dans une URL d'announce. Le second remplace le texte affiché.
        const masque = input.dataset.secretMasked;
        const complet = input.dataset.secretFull;

        toggle?.addEventListener('click', () => {
            const revealed = masque !== undefined
                ? input.value === complet
                : input.type === 'text';

            if (masque !== undefined) {
                input.value = revealed ? masque : complet;
            } else {
                input.type = revealed ? 'password' : 'text';
            }

            toggle.textContent = revealed ? 'Afficher' : 'Masquer';
            toggle.setAttribute('aria-pressed', String(!revealed));
        });

        copy?.addEventListener('click', async () => {
            // Toujours la valeur réelle : copier des points ne servirait à rien.
            const aCopier = complet ?? input.value;
            input.select();

            try {
                await navigator.clipboard.writeText(aCopier);
                copy.textContent = 'Copié';
            } catch {
                // Presse-papiers refusé : le champ reste sélectionné, la copie
                // manuelle fonctionne.
                copy.textContent = 'Sélectionné';
            }

            window.setTimeout(() => {
                copy.textContent = 'Copier';
            }, 2000);
        });
    });
}

/**
 * Sélecteur de couleur : un picker natif et son champ hex restent en phase.
 *
 * Les deux entrées écrivent la même valeur (serveur) ; l'aperçu reçoit la
 * variable --badge-color pour montrer le rendu réel, sans style en ligne.
 */
export function initColorSync() {
    document.querySelectorAll('[data-color-sync]').forEach((host) => {
        const picker = host.querySelector('[data-color-picker]');
        const hex = host.querySelector('[data-color-hex]');
        const preview = host.querySelector('[data-color-preview]');

        if (!picker || !hex) {
            return;
        }

        // Le formulaire tout entier réagit : la roue et les aperçus
        // d'animation montrent la couleur choisie en temps réel.
        const scope = host.closest('form') ?? host;

        const apply = (value) => {
            hex.value = value;
            picker.value = value;
            preview?.style.setProperty('--badge-color', value);
            scope.querySelectorAll('[data-badge-color]').forEach((element) => {
                element.style.setProperty('--badge-color', value);
            });
        };

        picker.addEventListener('input', () => apply(picker.value));

        hex.addEventListener('input', () => {
            if (/^#[0-9a-fA-F]{6}$/.test(hex.value)) {
                apply(hex.value);
            }
        });
    });
}
