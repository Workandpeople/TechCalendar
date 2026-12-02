import { readApiJson } from './api-response.js';

const selector = 'form[data-portal-dossier-processing]';
const checkboxSelector = 'input[type="checkbox"][name="processed"]';

export function initPortalDossierProcessing(root = document, browser = window) {
    const pending = new Set();
    root.addEventListener('change', event => {
        if (event.target.matches?.(checkboxSelector) && event.target.form?.matches(selector)) {
            event.target.form.requestSubmit();
        }
    });
    root.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches?.(selector)) return;
        event.preventDefault();
        const checkbox = form.querySelector(checkboxSelector);
        const feedback = form.querySelector('[data-processing-feedback]');
        const listing = form.closest('[data-ajax-list]');
        const url = form.action;
        if (pending.has(url)) {
            checkbox.checked = checkbox.defaultChecked;
            return;
        }

        const data = new browser.FormData(form);
        data.set('processed', checkbox.checked ? '1' : '0');
        pending.add(url);
        checkbox.disabled = true;
        feedback.textContent = 'Enregistrement…';
        try {
            const response = await browser.fetch(url, {
                method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data,
            });
            const result = await readApiJson(response);
            if (!response.ok || typeof result.processed !== 'boolean') {
                throw new Error('Impossible de modifier le traitement de ce dossier.');
            }
            checkbox.checked = checkbox.defaultChecked = result.processed;
            form.querySelector('[data-processing-label]').textContent = result.processed ? 'Traité' : 'À traiter';
            feedback.textContent = 'Enregistré.';
            if (!form.isConnected || listing?.querySelector('[name="processing"]')?.value) {
                listing?.dispatchEvent(new browser.Event('techcalendar:refresh-filter-list'));
            }
        } catch (error) {
            checkbox.checked = checkbox.defaultChecked;
            feedback.textContent = error.message || 'Impossible d’enregistrer. Réessaie.';
        } finally {
            pending.delete(url);
            checkbox.disabled = false;
        }
    });
}
