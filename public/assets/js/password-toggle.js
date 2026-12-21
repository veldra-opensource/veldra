/**
 * Œil « afficher / masquer » sur les champs de mot de passe.
 *
 * Ajouté par le script à tout `input[type=password]` : un seul code pour la
 * connexion, l'inscription, la récupération et les réglages, sans retoucher
 * chaque formulaire. Sans JavaScript, le champ reste un champ de mot de passe
 * ordinaire. Avant l'envoi, le champ redevient masqué pour que le gestionnaire
 * de mots de passe du navigateur le reconnaisse.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

function icon() {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.classList.add('password-toggle__icon');

    const parts = [
        ['path', { d: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z' }],
        ['circle', { cx: '12', cy: '12', r: '3' }],
        ['path', { d: 'M3 3l18 18', class: 'password-toggle__slash' }],
    ];

    for (const [tag, attributes] of parts) {
        const element = document.createElementNS(SVG_NS, tag);
        for (const [name, value] of Object.entries(attributes)) {
            element.setAttribute(name, value);
        }
        svg.append(element);
    }

    return svg;
}

function enhance(input) {
    if (input.dataset.passwordToggle === 'done' || input.closest('[data-component="secret"]') !== null) {
        return;
    }
    input.dataset.passwordToggle = 'done';

    const wrapper = document.createElement('div');
    wrapper.className = 'password-toggle';
    input.before(wrapper);
    wrapper.append(input);

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'password-toggle__button';
    button.setAttribute('aria-pressed', 'false');
    button.setAttribute('aria-label', 'Afficher le mot de passe');
    button.append(icon());
    wrapper.append(button);

    const set = (visible) => {
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
    };

    button.addEventListener('click', () => {
        set(input.type === 'password');
        input.focus();
    });
    input.form?.addEventListener('submit', () => set(false));
}

export function initPasswordToggles(root = document) {
    root.querySelectorAll('input[type="password"]').forEach(enhance);
}
