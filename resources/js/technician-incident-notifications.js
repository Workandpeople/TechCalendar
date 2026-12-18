import { refreshPlanningSectionCounts } from './booking-pending-count.js';

const updatedKey = 'techcalendar.incidents.updated';

export function validIncidentCounts(data) {
    return data && (data.appointment_changes == null || (['pending', 'revision'].every(key => Number.isSafeInteger(data.appointment_changes[key]) && data.appointment_changes[key] >= 0)
        && (data.appointment_changes.fingerprint == null || (typeof data.appointment_changes.fingerprint === 'string' && /^[a-f0-9]{64}$/.test(data.appointment_changes.fingerprint)))))
        && ['pending', 'latest_id'].every(key => Number.isSafeInteger(data[key]) && data[key] >= 0)
        && (data.billing === null || (Number.isSafeInteger(data.billing) && data.billing >= 0));
}

export function initTechnicianIncidentNotifications(root = document, browser = window) {
    const panel = root.querySelector('[data-incident-notifications]');
    if (!panel || panel.dataset.ready) return;
    panel.dataset.ready = 'true';
    let latest = Number(panel.dataset.latestId) || 0;
    let changeRevision = Number(panel.dataset.changeRevision) || 0;
    let changeFingerprint = panel.dataset.changeFingerprint || '';
    let timer, controller, paused = false, stopped = false, delay = 45000;
    const cancel = () => { browser.clearTimeout(timer); controller?.abort(); controller = null; };
    const schedule = () => {
        browser.clearTimeout(timer);
        if (!root.hidden && !paused && !stopped) timer = browser.setTimeout(check, delay);
    };
    const check = async (refresh = false) => {
        if (controller || root.hidden || paused || stopped) return;
        const current = new AbortController(); controller = current;
        const timeout = browser.setTimeout(() => current.abort(), 10000);
        try {
            const response = await browser.fetch(panel.dataset.countsUrl, { credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json', ...(!refresh && { 'X-Planning-Count-Mode': 'poll' }) }, signal: current.signal });
            if (controller !== current || current.signal.aborted) return;
            if (response.redirected || [401, 403, 419].includes(response.status)) { stopped = true; return; }
            if (!response.ok) throw new Error('Incident counts unavailable');
            const counts = await response.json();
            if (controller !== current || current.signal.aborted) return;
            if (!validIncidentCounts(counts)) throw new Error('Invalid incident counts');
            root.querySelectorAll('[data-incident-pending-count]').forEach(node => {
                node.textContent = String(counts.pending);
                if (!node.closest?.('.sidebar-link')) return;
                node.classList.toggle('hidden', counts.pending === 0);
                node.title = `${counts.pending} signalement(s) à traiter`;
                node.setAttribute('aria-label', node.title);
            });
            root.querySelectorAll('[data-incident-billing-count]').forEach(node => { node.textContent = String(counts.billing ?? 0); });
            if (counts.pending === 0) root.querySelector('[data-incident-alert]')?.classList.add('hidden');
            else if (counts.latest_id > latest) root.querySelector('[data-incident-alert]')?.classList.remove('hidden');
            if (counts.appointment_changes) {
                const changes = counts.appointment_changes;
                root.querySelectorAll('[data-appointment-change-count]').forEach(node => {
                    node.textContent = String(changes.pending);
                    if (node.closest?.('.sidebar-link')) node.classList.toggle('hidden', changes.pending === 0);
                });
                const changed = changes.fingerprint ? changes.fingerprint !== changeFingerprint : changes.revision !== changeRevision;
                if (changes.pending > 0 && changed) root.querySelector('[data-appointment-change-alert]')?.classList.remove('hidden');
                if (changes.pending === 0) root.querySelector('[data-appointment-change-alert]')?.classList.add('hidden');
                changeRevision = changes.revision;
                changeFingerprint = changes.fingerprint || '';
            }
            refreshPlanningSectionCounts(root);
            latest = Math.max(latest, counts.latest_id);
            delay = 45000;
        } catch {
            if (controller === current) delay = Math.min(delay * 2, 300000);
        } finally {
            browser.clearTimeout(timeout);
            if (controller === current) { controller = null; schedule(); }
        }
    };
    const refresh = () => { cancel(); return check(); };
    const notifyTabs = () => {
        // Only signal a change. Each tab reloads counts within its own billing permissions.
        try { browser.localStorage.setItem(updatedKey, String(Date.now())); } catch { /* Polling remains available. */ }
    };
    if (panel.dataset.incidentsUpdated !== undefined) notifyTabs();
    root.addEventListener('techcalendar:incident-reviewed', notifyTabs);
    browser.addEventListener('storage', event => { if (event.key === updatedKey) return refresh(); });
    root.addEventListener('visibilitychange', refresh);
    root.addEventListener('techcalendar:appointment-rescheduled', () => { cancel(); void check(true); });
    browser.addEventListener('pagehide', () => { paused = true; cancel(); });
    browser.addEventListener('pageshow', event => {
        paused = false;
        if (event?.persisted) return refresh();
        schedule();
    });
    schedule();
}
