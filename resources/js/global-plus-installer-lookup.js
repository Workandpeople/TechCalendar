export function normalizeInstallerSiren(value) {
    const siren = value.replace(/\s/g, '');
    return /^[0-9]{9}$/.test(siren) ? siren : '';
}

export function applyInstallerSuggestion(fields, installer, autofilled) {
    for (const [key, field] of Object.entries(fields)) {
        const suggestion = installer?.[key];
        if (typeof suggestion !== 'string' || (field.value.trim() && field.value !== autofilled.get(field))) continue;
        field.value = suggestion;
        autofilled.set(field, suggestion);
    }
}

export function initGlobalPlusInstallerLookup(root = document) {
    root.querySelectorAll('[data-global-plus-installer-lookup]').forEach(widget => {
        const form = widget.closest('form');
        const select = form.querySelector('[data-global-plus-installer-select]');
        const siren = form.querySelector('[data-global-plus-installer-field="siren"]');
        const button = widget.querySelector('[data-global-plus-installer-search]');
        const status = widget.querySelector('[data-global-plus-installer-status]');
        const fields = Object.fromEntries([...form.querySelectorAll('[data-global-plus-installer-field]')]
            .filter(field => field !== siren).map(field => [field.dataset.globalPlusInstallerField, field]));
        let current = null;
        let autofilled = new Map();
        let matchedSiren = '';
        const unavailable = () => select.value || siren.readOnly || siren.matches(':disabled');
        const sync = () => {
            button.hidden = Boolean(unavailable());
            button.disabled = Boolean(current || unavailable());
        };
        const reset = () => {
            current?.abort();
            current = null;
            status.textContent = '';
            autofilled = new Map();
            matchedSiren = '';
            sync();
        };
        form.addEventListener('global-plus:installer-reset', reset);
        select.addEventListener('change', reset);
        siren.addEventListener('input', () => {
            if (normalizeInstallerSiren(siren.value) === matchedSiren) return;
            for (const [field, value] of autofilled) {
                if (field.value === value) field.value = '';
            }
            reset();
        });
        button.addEventListener('click', async () => {
            if (current || unavailable()) return;
            const value = normalizeInstallerSiren(siren.value);
            if (!value) {
                status.textContent = 'Saisissez un SIREN à 9 chiffres.';
                siren.focus();
                return;
            }
            const request = new AbortController();
            current = request;
            matchedSiren = value;
            sync();
            status.textContent = 'Recherche de l’installateur…';
            const url = new URL(widget.dataset.globalPlusInstallerLookup, window.location.href);
            url.searchParams.set('siren', value);
            const timeout = window.setTimeout(() => request.abort(), 9000);
            try {
                const response = await fetch(url, { signal: request.signal, cache: 'no-store', headers: { Accept: 'application/json' } });
                const data = await response.json().catch(() => null);
                if (current !== request || unavailable() || normalizeInstallerSiren(siren.value) !== value || !widget.getClientRects().length) return;
                if (response.status === 429) throw new Error('Trop de recherches. Attendez un instant avant de réessayer.');
                if (!response.ok || !data) throw new Error(data?.message || 'Recherche indisponible. Saisissez les coordonnées à la main.');
                if (data.status === 'catalogue') {
                    if ([...select.options].some(option => option.value === String(data.address_id) && !option.disabled)) {
                        select.value = String(data.address_id);
                        select.dispatchEvent(new Event('change', { bubbles: true }));
                        status.textContent = 'Installateur déjà présent dans Global+ : sa fiche a été sélectionnée.';
                    } else {
                        status.textContent = 'Cet installateur existe déjà dans Global+. Rechargez la liste pour le sélectionner.';
                    }
                    return;
                }
                if (data.status !== 'public') {
                    status.textContent = {
                        blocked: 'Cet installateur est bloqué dans Global+.',
                        multiple: 'Plusieurs fiches Global+ correspondent. Choisissez le bon établissement dans la liste.',
                        closed: 'L’entreprise est signalée comme cessée. Vérifiez le SIREN.',
                        not_found: 'Aucune fiche publique trouvée pour ce SIREN. Saisissez les coordonnées à la main.',
                    }[data.status] || 'Aucune coordonnée disponible.';
                    return;
                }
                siren.value = value;
                applyInstallerSuggestion(fields, data.installer, autofilled);
                status.textContent = 'Coordonnées publiques du siège proposées. Vérifiez-les et complétez le téléphone si vous l’avez.';
                form.dispatchEvent(new Event('input', { bubbles: true }));
            } catch (error) {
                if (current === request) status.textContent = error.name === 'AbortError'
                    ? 'La recherche a expiré. Réessayez ou saisissez les coordonnées.'
                    : error.message || 'Recherche indisponible. Saisissez les coordonnées à la main.';
            } finally {
                window.clearTimeout(timeout);
                if (current === request) {
                    current = null;
                    sync();
                }
            }
        });
        sync();
    });
}
