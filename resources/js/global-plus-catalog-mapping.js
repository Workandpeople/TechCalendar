import { readApiJson } from './api-response.js';

export function initGlobalPlusCatalogMappings(root = document) {
    const csrf = root.querySelector('meta[name="csrf-token"]')?.content;

    root.querySelectorAll('[data-global-plus-mapping]').forEach(panel => {
        const form = panel.querySelector('form');
        const select = form.elements.namedItem('remote_id');
        const submit = form.querySelector('button');
        const status = panel.querySelector('[data-global-plus-mapping-status]');
        let url = panel.dataset.url, generation = 0, directory, savedValue, loading = false, saving = false;

        const updateControls = () => {
            select.disabled = !directory || loading || saving;
            submit.disabled = select.disabled || select.value === 'stale' || select.value === savedValue;
        };
        const render = data => {
            directory = data;
            const mapping = data.mapping;
            savedValue = mapping ? (mapping.available ? String(mapping.id) : 'stale') : '';
            select.replaceChildren(new Option('Aucune liaison', ''));
            if (savedValue === 'stale') {
                const unavailable = new Option(mapping.label + ' (indisponible)', 'stale');
                unavailable.disabled = true;
                select.add(unavailable);
            }
            data.options.forEach(option => select.add(new Option(option.label, option.id)));
            select.value = savedValue;
        };
        const request = async (target, method, data) => {
            const response = await fetch(target, {
                method, cache: 'no-store', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, ...(data ? { 'Content-Type': 'application/json' } : {}) },
                body: data ? JSON.stringify(data) : undefined,
            });
            if (response.status === 503) throw new Error('Référentiel Global+ indisponible. Réessaie dans quelques instants.');
            const result = await readApiJson(response);
            if (!response.ok) throw new Error(result.errors?.remote_id?.[0] || result.message || 'Impossible de modifier la liaison.');
            return result;
        };

        panel.addEventListener('global-plus-mapping:target', event => {
            generation++;
            url = event.detail.url;
            panel.open = false;
            directory = null;
            loading = saving = false;
            status.textContent = '';
            select.replaceChildren();
            updateControls();
        });
        panel.addEventListener('toggle', async () => {
            if (!panel.open || !url || loading || saving) return;
            const current = generation;
            loading = true;
            directory = null;
            updateControls();
            status.textContent = 'Chargement du référentiel Global+…';
            try {
                const data = await request(url, 'GET');
                if (current !== generation) return;
                render(data);
                status.textContent = savedValue === 'stale' ? 'La liaison enregistrée n’est plus disponible dans cet environnement. Choisis une autre référence ou retire la liaison.' : '';
            } catch (error) {
                if (current === generation) status.textContent = error.message;
            } finally {
                if (current === generation) {
                    loading = false;
                    updateControls();
                }
            }
        });
        select.addEventListener('change', updateControls);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            updateControls();
            if (submit.disabled || !url) return;
            const current = generation;
            const remoteId = select.value || null;
            saving = true;
            updateControls();
            status.textContent = 'Enregistrement de la liaison…';
            try {
                const { mapping } = await request(url, 'PUT', { remote_id: remoteId, scope: directory.scope });
                if (current !== generation) return;
                render({ ...directory, mapping });
                status.textContent = mapping ? 'Liaison Global+ enregistrée.' : 'Liaison Global+ retirée.';
            } catch (error) {
                if (current === generation) status.textContent = error.message;
            } finally {
                if (current === generation) {
                    saving = false;
                    updateControls();
                }
            }
        });
    });
}
