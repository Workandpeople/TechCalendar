import { initCommentMarkup } from './comment-markup.js';

export function commentTooltipPosition(anchor, size, viewport) {
    const margin = 12;
    const left = Math.max(margin, Math.min(anchor.x, viewport.width - size.width - margin));
    const below = anchor.y + margin;
    const top = below + size.height <= viewport.height - margin
        ? below : Math.max(margin, (anchor.top ?? anchor.y) - size.height - margin);
    return { left, top };
}

async function fetchPreview(browser, path, signal) {
    const url = new URL(path, browser.location.origin);
    if (url.origin !== browser.location.origin || url.username || url.password || url.search || url.hash) {
        throw new Error('Invalid comment preview URL');
    }
    const response = await browser.fetch(url.href, { credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json' }, signal });
    if (!response.ok || !/^application\/json(?:;|$)/i.test(response.headers.get('Content-Type') || '')) {
        throw new Error('Comment preview unavailable');
    }
    const data = await response.json();
    if (typeof data?.preview !== 'string') throw new Error('Invalid comment preview');
    return data.preview;
}

export function initDossierComments(root = document, browser = window) {
    const rows = [...root.querySelectorAll('[data-dossier-comments]')];
    if ((rows.length === 0) && !root.querySelector?.('[data-dossier-list]')) return;

    const tooltip = root.createElement('div');
    tooltip.id = 'dossier-comments-tooltip';
    tooltip.className = 'gc-dossier-comments-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    root.body.append(tooltip);
    let activeTrigger = null;
    let hideTimer, previewTimer, request;
    const previews = new WeakMap();

    const cancelHide = () => browser.clearTimeout(hideTimer);
    const hide = () => {
        cancelHide();
        browser.clearTimeout(previewTimer);
        request?.abort();
        request = null;
        activeTrigger?.removeAttribute('aria-describedby');
        activeTrigger = null;
        tooltip.hidden = true;
    };
    const scheduleHide = () => {
        cancelHide();
        hideTimer = browser.setTimeout(() => {
            if (root.activeElement !== activeTrigger) hide();
        }, 150);
    };
    const place = (anchor) => {
        const position = commentTooltipPosition(anchor, tooltip.getBoundingClientRect(), {
            width: root.documentElement.clientWidth, height: browser.innerHeight,
        });
        tooltip.style.left = `${position.left}px`;
        tooltip.style.top = `${position.top}px`;
    };
    const show = (trigger, anchor, fromKeyboard = false) => {
        // Keep the map reachable while crossing the row during its dismissal delay.
        if (!fromKeyboard && root.querySelector?.('#dossier-map-preview')?.hidden === false) return;
        if (activeTrigger === trigger) { cancelHide(); return; }
        hide();
        root.dispatchEvent?.(new browser.CustomEvent('techcalendar:dossier-comments-open'));
        activeTrigger = trigger;
        const path = trigger.dataset.dossierCommentsUrl;
        const render = (preview) => {
            // Same-origin Blade fragment with escaped user content.
            tooltip.innerHTML = preview;
            initCommentMarkup(tooltip);
        };
        if (previews.has(trigger)) render(previews.get(trigger));
        else tooltip.textContent = path ? 'Chargement des commentaires…' : 'Aucun commentaire pour ce dossier.';
        tooltip.hidden = false;
        place(anchor);
        trigger.setAttribute('aria-describedby', tooltip.id);
        if (!path || previews.has(trigger)) return;

        const load = async () => {
            const own = new AbortController();
            request = own;
            const timeout = browser.setTimeout(() => own.abort(), 5000);
            try {
                const preview = await fetchPreview(browser, path, own.signal);
                if (request !== own || own.signal.aborted) return;
                previews.set(trigger, preview);
                render(preview);
            } catch {
                if (request !== own) return;
                tooltip.textContent = 'Aperçu indisponible. Ouvrir le dossier pour lire les commentaires.';
            } finally {
                browser.clearTimeout(timeout);
                if (request === own) {
                    request = null;
                    const rect = trigger.getBoundingClientRect();
                    place({ x: rect.left, y: rect.bottom, top: rect.top });
                }
            }
        };
        if (fromKeyboard) void load();
        else previewTimer = browser.setTimeout(load, 200);
    };
    const bound = new WeakSet();
    const bind = (rows) => rows.forEach((row) => {
        if (bound.has(row)) return;
        const trigger = row.querySelector('[data-dossier-comments-trigger]');
        if (!trigger) return;
        bound.add(row);
        trigger.addEventListener('pointerenter', (event) => {
            if (event.pointerType === 'touch') return;
            show(trigger, { x: event.clientX + 12, y: event.clientY });
        });
        trigger.addEventListener('pointerleave', scheduleHide);
        trigger.addEventListener('focus', () => {
            const rect = trigger.getBoundingClientRect();
            show(trigger, { x: rect.left, y: rect.bottom, top: rect.top }, true);
        });
        trigger.addEventListener('blur', hide);
    });
    bind(rows);
    root.addEventListener('techcalendar:dossiers-before-update', () => hide());
    root.addEventListener('techcalendar:dossiers-updated', () => bind(root.querySelectorAll('[data-dossier-comments]')));
    tooltip.addEventListener('pointerenter', cancelHide);
    tooltip.addEventListener('pointerleave', scheduleHide);
    root.addEventListener('keydown', (event) => { if (event.key === 'Escape') hide(); });
    root.addEventListener('scroll', (event) => {
        if (tooltip.contains(event.target)) return;
        if (activeTrigger && root.activeElement === activeTrigger) {
            const rect = activeTrigger.getBoundingClientRect();
            if (rect.bottom >= 0 && rect.top < browser.innerHeight) {
                place({ x: rect.left, y: rect.bottom, top: rect.top });
                return;
            }
        }
        hide();
    }, true);
    browser.addEventListener('resize', hide);
    root.addEventListener('techcalendar:dossier-map-open', hide);
}
