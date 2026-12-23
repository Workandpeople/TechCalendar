import { bindCounterUpdates, countRetryDelay } from './planning-count-sync.js';

export function validBookingCounts(value) {
    if (!value || !value.sources || typeof value.complete !== 'boolean') return false;
    const { cofrac, lots, mar } = value.sources;
    const count = number => Number.isSafeInteger(number) && number >= 0;
    return count(cofrac) && count(lots) && (mar === null || count(mar)) && count(value.total)
        && value.total === cofrac + lots + (mar ?? 0) && value.complete === (mar !== null);
}

export function refreshPlanningSectionCounts(root) {
    root.querySelectorAll('[data-booking-section-count]').forEach(badge => {
        const section = badge.closest?.('.sidebar-section');
        if (!section) return;
        const values = [...section.querySelectorAll('.sidebar-link .sidebar-notification')].map(node => node.textContent.trim());
        const total = values.reduce((sum, value) => sum + (Number.parseInt(value, 10) || 0), 0);
        const partial = values.some(value => value.endsWith('+'));
        badge.textContent = `${total}${partial ? '+' : ''}`;
        badge.classList.toggle('hidden', total === 0 && !partial);
        const label = `${total} notification(s) dans ${badge.dataset.bookingSectionLabel}${partial ? ' (total partiel)' : ''}`;
        badge.setAttribute('aria-label', label);
        badge.title = label;
    });
}

export function renderBookingCounts(root, counts) {
    if (!validBookingCounts(counts)) return false;
    const label = `${counts.total} RDV à prendre${counts.complete ? '' : ' (total partiel, MAR indisponible)'}`;
    const title = `Cofrac : ${counts.sources.cofrac} · Lots : ${counts.sources.lots} · MAR : ${counts.sources.mar ?? 'indisponible'}`;
    root.querySelectorAll('[data-booking-pending-count]').forEach(badge => {
        badge.textContent = `${counts.total}${counts.complete ? '' : '+'}`;
        badge.classList.toggle('hidden', counts.total === 0 && counts.complete);
        badge.setAttribute('aria-label', label);
        badge.title = title;
    });
    root.querySelectorAll('[data-booking-source-count]').forEach(badge => {
        const count = counts.sources[badge.dataset.bookingSourceCount];
        badge.textContent = count === null ? '?' : String(count);
        badge.title = count === null ? 'Décompte indisponible' : `${count} RDV à prendre`;
        badge.setAttribute('aria-label', badge.title);
        badge.classList.remove('hidden');
    });
    refreshPlanningSectionCounts(root);
    return true;
}

export function initBookingPendingCounts(root = document, browser = window) {
    const panel = root.querySelector('[data-booking-counts-url]');
    if (!panel || panel.dataset.bookingCountsReady || typeof browser.fetch !== 'function') return;
    let endpoint;
    try {
        endpoint = new URL(panel.dataset.bookingCountsUrl, browser.location.origin);
        if (endpoint.origin !== browser.location.origin || endpoint.username || endpoint.password || endpoint.hash || endpoint.search) return;
    } catch { return; }
    panel.dataset.bookingCountsReady = 'true';
    let controller = null, timer, paused = false, stopped = false, delay = 45000, partial = false;
    const schedule = (wait = delay) => {
        browser.clearTimeout(timer);
        if (!root.hidden && !paused && !stopped) timer = browser.setTimeout(check, wait);
    };
    const cancel = () => { browser.clearTimeout(timer); controller?.abort(); controller = null; };
    let needsRefresh = false;
    const check = async () => {
        if (controller || root.hidden || paused || stopped) return;
        const own = new AbortController();
        controller = own;
        const timeout = browser.setTimeout(() => own.abort(), 8000);
        try {
            const response = await browser.fetch(endpoint.href, { credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json', ...(!needsRefresh && { 'X-Planning-Count-Mode': 'poll' }) }, signal: own.signal });
            if (controller !== own || own.signal.aborted) return;
            if (response.redirected || [401, 403, 419].includes(response.status)) { stopped = true; return; }
            if (response.status === 429) { delay = countRetryDelay(response); return; }
            if (!response.ok || !/^application\/json(?:;|$)/i.test(response.headers.get('Content-Type') || '')) throw new Error('Unavailable');
            const counts = await response.json();
            if (controller !== own || own.signal.aborted) return;
            if (!renderBookingCounts(root, counts)) throw new Error('Invalid counts');
            needsRefresh = false;
            // Give the background MAR reader one quick retry, then back off during outages.
            delay = counts.complete ? 45000 : (partial ? 15000 : 4000);
            partial = !counts.complete;
        } catch {
            if (controller === own) delay = needsRefresh ? 15000 : Math.min(delay * 2, 300000);
        } finally {
            browser.clearTimeout(timeout);
            if (controller === own) { controller = null; schedule(); }
        }
    };
    const refresh = () => { needsRefresh = true; cancel(); return check(); };
    root.addEventListener('visibilitychange', () => { cancel(); if (!root.hidden) void check(); });
    const changed = bindCounterUpdates(root, browser, 'techcalendar.bookings.updated', [
        'techcalendar:booking-pending-changed', 'techcalendar:appointment-rescheduled', 'techcalendar:incident-reviewed',
    ], refresh);
    const mar = root.querySelector('[data-mymar-pending]') || root.querySelector('[data-mymar-actions]');
    mar?.addEventListener('cofrac:mymar:changed', changed);
    browser.addEventListener('pagehide', () => { paused = true; cancel(); });
    browser.addEventListener('pageshow', () => { if (paused) { paused = false; void check(); } });
    if (panel.dataset.bookingCountsComplete === 'true' && !root.querySelector('[data-booking-source-count]')) schedule(15000);
    else void check();
}
