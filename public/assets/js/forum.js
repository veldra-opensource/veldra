/**
 * Comportements du forum.
 *
 * Éditeur Markdown (barre d'outils, aperçu en direct rendu par le serveur,
 * brouillon local), citation, réactions sans rechargement et confirmation de
 * suppression. Tout est branché par attributs de données, comme le reste de
 * l'interface.
 *
 * L'aperçu Markdown est rendu par le serveur (POST /forum/apercu) : aucun
 * rendu n'est jamais effectué dans le navigateur (SECURITY.md).
 */

const DRAFT_PREFIX = 'atlas:draft:';
const PREVIEW_DELAY = 400;

/** Texte du bouton d'aperçu selon son état. */
function previewLabel(active) {
    return active ? 'Cacher l\'aperçu' : 'Aperçu';
}

/**
 * setRangeText ne déclenche pas d'événement « input » : on le signale pour que
 * l'aperçu en direct et le brouillon suivent les boutons de l'éditeur.
 */
function notifyChange(textarea) {
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
}

/** Insère autour de la sélection, ou un modèle si la sélection est vide. */
function wrapSelection(textarea, before, after = before, placeholder = 'texte') {
    const { selectionStart, selectionEnd, value } = textarea;
    const selected = value.slice(selectionStart, selectionEnd);
    const text = selected || placeholder;
    const insertion = before + text + after;

    textarea.setRangeText(insertion, selectionStart, selectionEnd, 'end');
    notifyChange(textarea);
    textarea.focus();

    if (!selected) {
        textarea.setSelectionRange(
            selectionStart + before.length,
            selectionStart + before.length + text.length,
        );
    }
}

/** Applique un style de texte (couleur, taille…) ; il ne traverse pas les lignes, donc une balise par ligne. */
function colorSelection(textarea, style) {
    const { selectionStart, selectionEnd, value } = textarea;
    const selected = value.slice(selectionStart, selectionEnd);

    if (!selected.includes('\n')) {
        wrapSelection(textarea, '{' + style + '|', '}');

        return;
    }

    const colored = selected
        .split('\n')
        .map((line) => (line.trim() === '' ? line : '{' + style + '|' + line + '}'))
        .join('\n');

    textarea.setRangeText(colored, selectionStart, selectionEnd, 'end');
    notifyChange(textarea);
}

/** Ajoute un marqueur au début de chaque ligne de la sélection. */
function prefixLines(textarea, prefix) {
    const { selectionStart, selectionEnd, value } = textarea;
    const selected = value.slice(selectionStart, selectionEnd) || 'citation';
    const text = selected
        .split('\n')
        .map((line) => prefix + (line === '' ? '' : ' ' + line))
        .join('\n');

    textarea.setRangeText(text, selectionStart, selectionEnd, 'end');
    notifyChange(textarea);
    textarea.focus();
}

/** Insère du texte à la position du curseur. */
function insertAtCursor(textarea, text) {
    const { selectionStart, selectionEnd } = textarea;
    textarea.setRangeText(text, selectionStart, selectionEnd, 'end');
    notifyChange(textarea);
    textarea.focus();
}

/** Applique une action de la barre d'outils au textarea de l'éditeur. */
function applyToolbarAction(editor, action) {
    const textarea = editor.querySelector('textarea');

    if (!textarea) {
        return;
    }

    textarea.focus();

    switch (action) {
        case 'bold':
            wrapSelection(textarea, '**');
            break;
        case 'italic':
            wrapSelection(textarea, '*');
            break;
        case 'strike':
            wrapSelection(textarea, '~~');
            break;
        case 'code':
            wrapSelection(textarea, '`');
            break;
        case 'link':
            wrapSelection(textarea, '[', '](https://)', 'texte');
            break;
        case 'heading':
            prefixLines(textarea, '#');
            break;
        case 'list-ul':
            prefixLines(textarea, '-');
            break;
        case 'list-ol':
            prefixLines(textarea, '1.');
            break;
        case 'quote':
            prefixLines(textarea, '>');
            break;
        case 'left':
            wrapSelection(textarea, '\n:::gauche\n', '\n:::\n', 'texte à gauche');
            break;
        case 'center':
            wrapSelection(textarea, '\n:::centre\n', '\n:::\n', 'texte centré');
            break;
        case 'right':
            wrapSelection(textarea, '\n:::droite\n', '\n:::\n', 'texte à droite');
            break;
        case 'gallery':
            wrapSelection(textarea, '\n:::galerie\n', '\n:::\n', '![photo](adresse de l’image)\n![photo](adresse de l’image)');
            break;
        case 'spoiler':
            wrapSelection(textarea, '\n:::spoiler Titre\n', '\n:::\n', 'texte caché');
            break;
        case 'mention':
            insertAtCursor(textarea, '@');
            break;
        case 'video': {
            const url = window.prompt('Adresse de la vidéo (YouTube, Vimeo ou Dailymotion) :');

            if (url) {
                insertAtCursor(textarea, '![video](' + url.trim() + ')');
            }
            break;
        }
    }
}

/** Affiche une information ou une erreur sous l'éditeur. */
function showEditorStatus(editor, message, isError = false) {
    const status = editor.querySelector('.editor__status');

    if (!status) {
        return;
    }

    status.textContent = message;
    status.classList.toggle('editor__status--error', isError);
    status.hidden = false;
}

/** Envoie l'image au serveur et insère son Markdown dans le texte. */
async function uploadImage(editor, file) {
    const textarea = editor.querySelector('textarea');
    const form = editor.closest('form');
    const token = form?.querySelector('[name="_token"]')?.value ?? '';

    showEditorStatus(editor, 'Envoi de l’image…');

    const body = new FormData();
    body.set('_token', token);
    body.set('image', file);

    try {
        const response = await fetch(editor.dataset.uploadUrl, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });

        if (!response.ok) {
            let message = 'Envoi refusé.';
            try {
                const error = await response.json();
                message = error.message ?? message;
            } catch {
                // Réponse non JSON : message par défaut conservé.
            }
            showEditorStatus(editor, message, true);

            return;
        }

        const data = await response.json();
        insertAtCursor(textarea, data.markdown + '\n');
        showEditorStatus(editor, 'Image ajoutée au message.');
        saveDraft(editor);
        textarea.focus();
    } catch {
        showEditorStatus(editor, 'Envoi impossible, réessayez.', true);
    }
}

/** Récupère le rendu serveur du contenu saisi et l'affiche. */
async function refreshPreview(editor) {
    const textarea = editor.querySelector('textarea');
    const preview = editor.querySelector('.editor__preview');
    const form = editor.closest('form');
    const token = form?.querySelector('[name="_token"]')?.value ?? '';

    if (!textarea || !preview) {
        return;
    }

    if (textarea.value.trim() === '') {
        preview.innerHTML = '';
        preview.hidden = true;

        return;
    }

    const body = new FormData();
    body.set('_token', token);
    body.set('content', textarea.value);

    try {
        const response = await fetch(editor.dataset.previewUrl, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });

        if (!response.ok) {
            return;
        }

        const data = await response.json();
        preview.innerHTML = data.html ?? '';
        preview.hidden = false;
    } catch {
        // Réseau indisponible : l'aperçu reste dans son état, la rédaction continue.
    }
}

/** Active l'aperçu en direct et force un rafraîchissement immédiat. */
function showPreview(editor, button) {
    button.setAttribute('aria-pressed', 'true');
    button.textContent = previewLabel(true);
    refreshPreview(editor);
}

function hidePreview(editor, button) {
    const preview = editor.querySelector('.editor__preview');

    preview.hidden = true;
    button.setAttribute('aria-pressed', 'false');
    button.textContent = previewLabel(false);
}

function restoreDraft(editor) {
    const key = editor.dataset.draftKey;

    if (!key) {
        return;
    }

    const textarea = editor.querySelector('textarea');
    const notice = editor.querySelector('.editor__draft');

    if (!textarea || textarea.value !== '') {
        return;
    }

    const draft = localStorage.getItem(DRAFT_PREFIX + key);

    if (draft !== null) {
        textarea.value = draft;
        notice.hidden = false;
    }
}

function clearDraft(editor) {
    const key = editor.dataset.draftKey;

    if (key) {
        localStorage.removeItem(DRAFT_PREFIX + key);
    }
}

/**
 * Retour arrière après soumission : le navigateur peut restaurer le
 * formulaire depuis son cache bfcache, avec l'ancien contenu encore en place
 * — alors que le brouillon a déjà été effacé à la soumission. On resynchronise
 * l'éditeur sur l'état réel du brouillon (vide après publication, restauré
 * sinon), sans recharger la page pour ne pas perdre la position de lecture.
 */
function resetStaleEditor(editor) {
    const textarea = editor.querySelector('textarea');
    const preview = editor.querySelector('.editor__preview');
    const status = editor.querySelector('.editor__status');
    const notice = editor.querySelector('.editor__draft');
    const button = editor.querySelector('[data-editor-preview]');
    const key = editor.dataset.draftKey;
    const draft = key ? localStorage.getItem(DRAFT_PREFIX + key) : null;

    if (textarea) {
        textarea.value = draft ?? '';
    }
    if (preview) {
        preview.innerHTML = '';
        preview.hidden = true;
    }
    if (status) {
        status.hidden = true;
    }
    if (notice) {
        notice.hidden = draft === null;
    }
    if (button) {
        button.setAttribute('aria-pressed', 'false');
        button.textContent = previewLabel(false);
    }
}

function initEditor(editor) {
    const textarea = editor.querySelector('textarea');

    editor.querySelectorAll('[data-editor-action]').forEach((button) => {
        button.addEventListener('click', () => {
            applyToolbarAction(editor, button.dataset.editorAction);
            saveDraft(editor);
        });
    });

    editor.querySelectorAll('[data-editor-style]').forEach((styleSelect) => {
        styleSelect.addEventListener('change', () => {
            if (styleSelect.value !== '' && textarea) {
                textarea.focus();
                colorSelection(textarea, styleSelect.value);
                saveDraft(editor);
            }

            styleSelect.value = '';
        });
    });

    const fileInput = editor.querySelector('[data-editor-file]');
    fileInput?.addEventListener('change', () => {
        const file = fileInput.files?.[0];

        if (file) {
            uploadImage(editor, file);
        }

        fileInput.value = '';
    });

    // Aperçu en direct : masqué par défaut. Il double la hauteur de l'éditeur
    // et déclenche une requête à chaque frappe ; la plupart des messages n'en
    // ont pas besoin. Le bouton l'active à la demande, et le rendu reste fait
    // côté serveur (SECURITY.md).
    const previewButton = editor.querySelector('[data-editor-preview]');
    let previewEnabled = false;
    let previewTimer = null;

    const schedulePreview = () => {
        if (!previewEnabled) {
            return;
        }

        clearTimeout(previewTimer);
        previewTimer = setTimeout(() => refreshPreview(editor), PREVIEW_DELAY);
    };

    previewButton?.addEventListener('click', () => {
        if (previewEnabled) {
            previewEnabled = false;
            hidePreview(editor, previewButton);
        } else {
            previewEnabled = true;
            showPreview(editor, previewButton);
        }
    });

    // Le brouillon est effacé à la soumission : s'il y a une erreur de
    // validation, le serveur restaure le contenu saisi.
    editor.closest('form')?.addEventListener('submit', () => clearDraft(editor));

    textarea?.addEventListener('input', () => {
        saveDraft(editor);
        schedulePreview();
    });
    restoreDraft(editor);
    schedulePreview();
}

function saveDraft(editor) {
    const key = editor.dataset.draftKey;

    if (!key) {
        return;
    }

    const textarea = editor.querySelector('textarea');

    if (textarea?.value) {
        localStorage.setItem(DRAFT_PREFIX + key, textarea.value);
    }
}

/** Insère la citation d'un message dans l'éditeur de réponse. */
function initQuotes() {
    document.querySelectorAll('[data-quote]').forEach((button) => {
        button.addEventListener('click', () => {
            const editor = document.querySelector('[data-editor]');

            if (!editor) {
                return;
            }

            const textarea = editor.querySelector('textarea');

            if (!textarea) {
                return;
            }

            const source = button.dataset.quoteSource ?? '';
            const lines = source
                .split('\n')
                .map((line) => '> ' + line)
                .join('\n');
            const author = button.dataset.quoteAuthor
                ?? button.closest('.post')?.querySelector('.post__name')?.textContent
                ?? '';

            const quote = '> ' + author.trim() + ' a écrit :\n>\n' + lines + '\n\n';
            insertAtCursor(textarea, quote);
            saveDraft(editor);
            textarea.focus();
        });
    });
}

/** Bascule une réaction sans recharger la page. */
function initReactions() {
    document.querySelectorAll('[data-reaction-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            const token = form.querySelector('[name="_token"]')?.value ?? '';
            const postId = form.querySelector('[name="post_id"]')?.value ?? '';
            const reaction = form.querySelector('[name="reaction"]')?.value ?? '';
            const button = form.querySelector('[data-reaction]');

            const body = new FormData();
            body.set('_token', token);
            body.set('post_id', postId);
            body.set('reaction', reaction);

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body,
                });

                if (!response.ok) {
                    window.location.reload();

                    return;
                }

                const data = await response.json();
                // Les réactions sont indépendantes : seul le bouton cliqué change.
                const count = button.querySelector('[data-reaction-count]');

                if (count) {
                    count.textContent = String(data.counts?.[reaction] ?? 0);
                }

                button.classList.toggle('reaction--active', Boolean(data.active));
                button.setAttribute('aria-pressed', data.active ? 'true' : 'false');
            } catch {
                window.location.reload();
            }
        });
    });
}

/** Vrai si cette page a été atteinte par un retour/suivi du navigateur. */
function isBackForwardNavigation() {
    const nav = performance.getEntriesByType?.('navigation')?.[0];

    if (nav) {
        return nav.type === 'back_forward';
    }

    // Fallback navigateurs anciens.
    return performance.navigation?.type === 2;
}

export function initForum() {
    document.querySelectorAll('[data-editor]').forEach(initEditor);

    // Retour arrière/avant sur la page : le navigateur vient de réappliquer
    // l'ancien état du formulaire (cache bfcache ou restauration d'état de
    // session), alors que le brouillon a déjà été consommé à la soumission.
    // On resynchronise l'éditeur sur l'état réel du brouillon.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted || isBackForwardNavigation()) {
            document.querySelectorAll('[data-editor]').forEach(resetStaleEditor);
        }
    });

    initQuotes();
    initReactions();
}
