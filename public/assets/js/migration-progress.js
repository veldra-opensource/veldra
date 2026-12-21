/**
 * Page « À compléter » : enchaîne les lots de reprise en affichant la
 * progression. Une reprise interrompue se relance depuis la même page.
 */

function jeton() {
    return document.querySelector('meta[name="csrf-token"]')?.content
        ?? document.querySelector('input[name="_token"]')?.value
        ?? '';
}

export function initProgress() {
    const page = document.querySelector('[data-migration-progress]');

    if (page === null) {
        return;
    }

    const bar = page.querySelector('.progress__bar');
    const track = page.querySelector('.progress__track');
    const value = page.querySelector('.progress__value');
    const log = page.querySelector('[data-migration-log]');
    const error = page.querySelector('[data-migration-error]');
    const finish = page.querySelector('[data-migration-finish]');
    const retryFailed = page.querySelector('[data-migration-retry-failed]');
    const labels = { migrated: 'Publié', linked: 'Déjà sur Veldra', skipped: 'Non repris', incomplete: 'Incomplet' };

    const step = async () => {
        error.hidden = true;

        try {
            const response = await fetch(page.dataset.stepUrl || '/migration/completer/etape', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-Token': jeton() },
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const data = await response.json();
            const percent = data.total > 0 ? Math.round((data.processed / data.total) * 100) : 100;

            bar.style.setProperty('--progress', String(percent));
            track.setAttribute('aria-valuenow', String(percent));
            value.textContent = `${data.processed} / ${data.total}`;

            for (const item of data.items) {
                const li = document.createElement('li');
                const label = item.status === 'migrated' && item.pending
                    ? 'En attente de validation'
                    : (labels[item.status] ?? item.status);
                li.className = `migration__log-item migration__log-item--${item.status}`;
                li.textContent = `${label} — ${item.name}`;
                if (item.detail) {
                    li.title = item.detail;
                }
                log.prepend(li);
            }

            if (data.done) {
                if (retryFailed !== null) {
                    retryFailed.hidden = !(data.failed > 0);
                }
                finish.hidden = false;

                return;
            }

            step();
        } catch {
            error.hidden = false;
        }
    };

    page.querySelector('[data-migration-retry]')?.addEventListener('click', step);
    step();
}
