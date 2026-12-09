import { readApiJson } from './api-response.js';

export function initLotDossierMembership() {
    const form = document.querySelector('[data-lot-dossier-picker]');
    if (!form) return;

    const scope = [...form.querySelectorAll('[data-membership-scope]')];
    const type = form.querySelector('[data-membership-type]');
    const rates = form.querySelectorAll('[data-membership-rate]');
    const query = form.querySelector('[data-membership-query]');
    const search = form.querySelector('[data-membership-search]');
    const status = form.querySelector('[data-membership-status]');
    const results = form.querySelector('[data-membership-results]');
    const selectedList = form.querySelector('[data-membership-selected]');
    const count = form.querySelector('[data-membership-count]');
    const submit = form.querySelector('[data-membership-submit]');
    const maximum = Number(form.dataset.maxSelection);
    const selected = new Map(JSON.parse(form.querySelector('[data-membership-initial]').textContent).map(item => [item.id, item]));
    let active = null;
    let matches = [];
    let timer;

    const describe = item => [item.reference, item.locality].filter(Boolean).join(' · ');
    const renderItem = (item, action, isSelected, onAction) => {
        const row = document.createElement('li');
        row.className = 'flex items-center justify-between gap-3 py-3';
        const text = document.createElement('div');
        text.className = 'min-w-0 break-words';
        const name = document.createElement('p');
        name.className = 'text-sm font-semibold';
        name.textContent = item.name;
        const details = document.createElement('p');
        details.className = 'text-xs text-slate-600';
        details.textContent = describe(item);
        text.append(name, details);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'gc-btn-secondary shrink-0 text-xs';
        button.textContent = action;
        button.setAttribute('aria-label', `${action} : ${item.name}, ${item.reference}`);
        button.dataset.membershipItem = String(item.id);
        if (isSelected !== null) button.setAttribute('aria-pressed', String(isSelected));
        if (isSelected === false && selected.size >= maximum) button.disabled = true;
        button.addEventListener('click', onAction);
        row.append(text, button);
        return row;
    };

    const render = () => {
        count.textContent = selected.size ? `${selected.size} dossier(s) sélectionné(s)` : 'Aucun dossier sélectionné';
        submit.disabled = selected.size === 0;
        selectedList.replaceChildren(...[...selected.values()].map(item => {
            const row = renderItem(item, 'Retirer', null, () => {
                selected.delete(item.id);
                render();
                (selectedList.querySelector('[data-membership-item]') || query).focus({ preventScroll: true });
            });
            const input = document.createElement('input');
            input.name = 'dossiers[]';
            input.type = 'hidden';
            input.value = String(item.id);
            row.append(input);
            return row;
        }));
        results.replaceChildren(...matches.map(item => renderItem(item, selected.has(item.id) ? 'Ajouté' : 'Ajouter', selected.has(item.id), () => {
            if (selected.has(item.id)) selected.delete(item.id);
            else if (selected.size < maximum) selected.set(item.id, item);
            render();
            results.querySelector(`[data-membership-item="${item.id}"]`)?.focus({ preventScroll: true });
        })));
    };

    const syncRates = () => {
        rates.forEach(group => {
            const visible = group.dataset.membershipRate.split('|').includes(type.value);
            group.hidden = !visible;
            const input = group.querySelector('input');
            input.disabled = !visible;
            input.required = visible;
        });
    };

    const load = async () => {
        window.clearTimeout(timer);
        active?.abort();
        active = null;
        matches = [];
        results.replaceChildren();
        const ready = scope.every(field => field.value);
        search.disabled = query.disabled = !ready;
        if (!ready) {
            status.textContent = 'Choisis un délégataire et une prestation pour commencer.';
            return;
        }
        const current = new AbortController();
        active = current;
        const url = new URL(form.dataset.searchUrl, window.location.href);
        for (const field of scope) url.searchParams.set(field.name, field.value);
        url.searchParams.set('q', query.value.trim());
        status.textContent = 'Recherche des dossiers…';
        const timeout = window.setTimeout(() => current.abort(), 12000);
        try {
            const response = await fetch(url, { signal: current.signal, cache: 'no-store', headers: { Accept: 'application/json' } });
            const data = await readApiJson(response);
            if (active !== current) return;
            if (!response.ok || !Array.isArray(data.dossiers)) throw new Error();
            matches = data.dossiers;
            status.textContent = matches.length === 0 ? 'Aucun dossier disponible pour cette recherche.'
                : data.more ? '30 dossiers affichés. Affine la recherche pour en trouver d’autres.'
                    : `${matches.length} dossier(s) disponible(s).`;
            render();
        } catch {
            if (active === current) status.textContent = 'Recherche indisponible. Réessaie dans un instant.';
        } finally {
            window.clearTimeout(timeout);
        }
    };

    scope.forEach(field => field.addEventListener('change', () => {
        selected.clear();
        render();
        load();
    }));
    type.addEventListener('change', syncRates);
    search.addEventListener('click', load);
    query.addEventListener('input', () => {
        active?.abort();
        active = null;
        matches = [];
        results.replaceChildren();
        window.clearTimeout(timer);
        timer = window.setTimeout(load, 350);
    });
    query.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            load();
        }
    });
    form.addEventListener('submit', event => {
        if (!selected.size) event.preventDefault();
        submit.disabled = true;
    });
    window.addEventListener('pageshow', event => { if (event.persisted) render(); });
    syncRates();
    render();
    load();
}
