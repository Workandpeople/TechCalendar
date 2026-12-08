import { mymarFollowUp } from './mymar-follow-up.js';

export function pendingPage(value, after) {
    if (!value || value.format !== 'cofrac.mymar-pending-bookings' || value.version !== 1 || value.read_only !== true
        || !Array.isArray(value.items) || value.items.length > 25 || !Number.isSafeInteger(value.checked_at)
        || (value.next_after !== null && (!Number.isSafeInteger(value.next_after) || value.next_after <= after))) throw new Error('invalid page');
    let last = after;
    for (const item of value.items) {
        if (!item || !Number.isSafeInteger(item.dossier_id) || item.dossier_id <= last
            || item.status_id !== 14 || item.phase !== 'after_works'
            || ['first_name', 'last_name', 'address', 'phone'].some(key => typeof item[key] !== 'string' || item[key].length > 4096)
            || (item.company_name !== undefined && (typeof item.company_name !== 'string' || item.company_name.length > 1024))) throw new Error('invalid item');
        last = item.dossier_id;
    }
    if (value.next_after !== null && value.next_after < last) throw new Error('invalid cursor');
    return value;
}

export function renderPendingRows(list, items, actions = null, details = null) {
    list.replaceChildren();
    const element = (tag, className, text) => {
        const node = list.ownerDocument.createElement(tag);
        node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    };
    for (const item of items.filter(item => item.status_id === 14 && item.phase === 'after_works')) {
        const row = element('article', 'gc-booking-request-row');
        row.setAttribute('role', 'listitem');
        const client = element('div', 'gc-booking-request-client');
        client.append(element('strong', 'gc-booking-request-name', `${item.last_name} ${item.first_name}`.trim() || 'Bénéficiaire non renseigné'));
        client.append(element('p', 'gc-booking-request-meta', item.company_name?.trim() || 'Société non renseignée'));
        const service = element('div', 'gc-booking-request-service');
        service.append(element('span', 'gc-booking-request-service-type', 'MAR'),
            element('span', 'gc-booking-request-service-name', 'Visite après travaux'));
        const location = element('div', 'gc-booking-request-location');
        const locality = [item.postal_code, item.city].filter(Boolean).join(' ');
        const address = [item.address, locality && !item.address.toLocaleLowerCase('fr').includes(locality.toLocaleLowerCase('fr')) ? locality : ''].filter(Boolean).join(', ');
        location.append(element('p', 'gc-booking-request-address', address || 'Adresse non renseignée'),
            element('span', 'gc-booking-request-postal', item.postal_code ? `CP ${item.postal_code}` : 'CP non renseigné'));
        const phone = element('strong', 'gc-booking-request-phone', item.phone || 'Téléphone non renseigné');
        row.append(client, phone, location, service);
        if (actions || details) {
            const controls = element('div', 'gc-booking-request-actions');
            if (details) {
                const open = element('button', 'gc-booking-request-action', 'Voir');
                open.type = 'button';
                open.setAttribute('aria-label', `Voir : ${item.last_name} ${item.first_name}`.trim());
                open.addEventListener('click', () => details(item, address, actions, open)); controls.append(open);
            }
            for (const [title, method, style] of (actions ? [['Placer le RDV', 'choose', 'primary'], ['Problème RDV', 'problem', 'warning']] : [])) {
                const button = element('button', `gc-booking-request-action gc-booking-request-action-${style}`, title);
                button.type = 'button';
                button.setAttribute('aria-label', `${title} : ${item.last_name} ${item.first_name}`.trim());
                button.addEventListener('click', () => actions[method](item)); controls.append(button);
            }
            row.append(controls);
        }
        list.append(row);
    }
}

export function initMymarPending(root = document, browser = window) {
    const panel = root.querySelector('[data-mymar-pending]');
    if (!panel || typeof browser.fetch !== 'function' || typeof browser.AbortController !== 'function') return;
    if (panel.dataset.mymarInitialized) return;
    panel.dataset.mymarInitialized = 'true';
    const list = panel.querySelector('[data-mymar-list]');
    const status = panel.querySelector('[data-mymar-status]');
    const refresh = panel.querySelector('[data-mymar-refresh]');
    const previous = panel.querySelector('[data-mymar-previous]');
    const next = panel.querySelector('[data-mymar-next]');
    const pager = panel.querySelector('[data-mymar-pagination]');
    if (!list || !status || !refresh || !previous || !next || !pager || !panel.querySelector('[data-mymar-page]')) return;
    const details = mymarFollowUp(panel, browser);
    let endpoint;
    try {
        endpoint = new URL(panel.dataset.url, browser.location.origin);
        if (endpoint.origin !== browser.location.origin || endpoint.username || endpoint.password || endpoint.hash || endpoint.search) return;
    } catch { return; }
    let after = 0, history = [], nextAfter = null, loaded = false, lastLoaded = 0, request = null, version = 0;
    const controls = busy => {
        panel.setAttribute('aria-busy', String(busy));
        refresh.disabled = busy;
        previous.disabled = busy || history.length === 0;
        next.disabled = busy || nextAfter === null;
    };
    const load = async (cursor = after, { fresh = false, back = false } = {}) => {
        request?.abort();
        const own = ++version;
        const controller = new browser.AbortController();
        request = controller;
        controls(true);
        status.textContent = loaded ? 'Actualisation des demandes MAR…' : 'Chargement des demandes MAR…';
        if (!loaded) {
            const skeleton = list.ownerDocument.createElement('div');
            skeleton.className = 'animate-pulse rounded-xl h-32 bg-slate-100';
            skeleton.setAttribute('aria-hidden', 'true');
            list.replaceChildren(skeleton);
        }
        const timer = browser.setTimeout(() => controller.abort(), 12000);
        try {
            const url = new URL(endpoint.href);
            url.searchParams.set('after', String(cursor));
            if (fresh) url.searchParams.set('refresh', '1');
            const response = await browser.fetch(url.href, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
            if (!response.ok || response.redirected || !/^application\/json(?:;|$)/i.test(response.headers.get('Content-Type') || '')) throw new Error('unavailable');
            const value = pendingPage(await response.json(), cursor);
            if (own !== version || controller.signal.aborted) return;
            if (cursor !== after) {
                if (back) history.pop();
                else history.push(after);
            }
            after = cursor;
            nextAfter = value.next_after;
            loaded = true;
            lastLoaded = Date.now();
            const actions = value.actions_enabled === true ? browser.CofracMymarActions : null;
            renderPendingRows(list, value.items, actions, details);
            const note = panel.querySelector('[data-mymar-readonly-note]');
            if (note) note.hidden = Boolean(actions);
            status.textContent = value.items.length ? `${value.items.length} demande(s) après travaux sur cette page${actions ? '' : ' · lecture seule'}` : 'Aucune demande MAR après travaux à placer sur cette page.';
            panel.querySelector('[data-mymar-page]').textContent = `Page ${history.length + 1}`;
            pager.hidden = history.length === 0 && nextAfter === null;
        } catch {
            if (own !== version) return;
            if (!loaded) list.replaceChildren();
            status.textContent = 'Lecture des demandes MAR indisponible. Réessayez avec « Actualiser ».';
        } finally {
            browser.clearTimeout(timer);
            if (own === version) { request = null; controls(false); }
        }
    };
    const activate = () => { if (!panel.hidden && (!loaded || Date.now() - lastLoaded > 30000)) void load(); };
    panel.addEventListener('cofrac:mymar:activate', activate);
    const deactivate = () => { ++version; request?.abort(); request = null; controls(false); };
    panel.addEventListener('cofrac:mymar:deactivate', deactivate);
    panel.addEventListener('cofrac:mymar:changed', () => { loaded = false; if (!panel.hidden) void load(after, { fresh: true }); });
    browser.addEventListener('pagehide', deactivate);
    refresh.addEventListener('click', () => { if (!panel.hidden) void load(after, { fresh: true }); });
    previous.addEventListener('click', () => { if (!panel.hidden && !request && history.length) void load(history.at(-1), { back: true }); });
    next.addEventListener('click', () => { if (!panel.hidden && !request && nextAfter !== null) void load(nextAfter); });
    controls(false);
    activate();
}
