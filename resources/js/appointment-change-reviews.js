export function canRefreshReviews(panel, root) {
    return root.visibilityState !== 'hidden' && !panel.querySelector('input[type="checkbox"]:checked')
        && !(panel.contains(root.activeElement) && root.activeElement?.matches('input, select, textarea, button'));
}

export function reviewServiceLabel(item) {
    return `${item.name} · ${item.total} RDV (${item.planned} planifiés, ${item.modified} modifiés)`;
}

export function initAppointmentChangeReviews(root = document, browser = window) {
    const panel = root.querySelector('[data-appointment-change-list]');
    if (!panel || panel.dataset.refreshReady) return;
    panel.dataset.refreshReady = 'true';
    const results = panel.querySelector('[data-review-results]');
    const services = panel.querySelector('[data-review-services]');
    const message = panel.querySelector('[data-review-refresh-status]');
    let stopped = false, timer, controller, delay = 30000;
    const schedule = () => { browser.clearTimeout(timer); if (!stopped) timer = browser.setTimeout(refresh, delay); };
    const refresh = async () => {
        if (!canRefreshReviews(panel, root)) { schedule(); return; }
        controller = new AbortController();
        const timeout = browser.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await browser.fetch(browser.location.href, { credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json' }, signal: controller.signal });
            if (response.redirected || [401, 403, 419].includes(response.status)) { stopped = true; return; }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Refresh unavailable');
            const data = await response.json();
            if (typeof data.results !== 'string' || !Array.isArray(data.services) || !data.services.every(item => Number.isSafeInteger(item.id)
                && typeof item.name === 'string' && ['total', 'planned', 'modified'].every(key => Number.isSafeInteger(item[key]) && item[key] >= 0))) throw new Error('Invalid refresh');
            if (stopped || !canRefreshReviews(panel, root)) return;
            // Only the authenticated same-origin Blade fragment is rendered; names stay text-only.
            results.innerHTML = data.results;
            const selected = services.value;
            const options = [new browser.Option('Toutes les fiches', ''), ...data.services.map(item => new browser.Option(reviewServiceLabel(item), String(item.id)))];
            if (selected && !data.services.some(item => String(item.id) === selected)) options.push(new browser.Option('Fiche sélectionnée · 0 RDV', selected));
            services.replaceChildren(...options);
            services.value = selected;
            for (const option of panel.querySelector('[data-review-status]')?.options || []) {
                const count = data.statusCounts?.[option.value];
                if (Number.isSafeInteger(count)) option.textContent = option.dataset.baseLabel + ' (' + count + ')';
            }
            message.textContent = 'Liste actualisée. La consultation ne marque aucun rendez-vous comme traité.';
            delay = 30000;
        } catch {
            delay = Math.min(delay * 2, 300000);
            message.textContent = 'Actualisation indisponible pour le moment. Les résultats précédents sont conservés.';
        } finally {
            browser.clearTimeout(timeout);
            controller = null;
            schedule();
        }
    };
    browser.addEventListener('pagehide', () => { stopped = true; browser.clearTimeout(timer); controller?.abort(); });
    browser.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; delay = 30000; schedule(); } });
    schedule();
}
