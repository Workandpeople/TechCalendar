import { commentTooltipPosition } from './dossier-comments.js';

export function initLotFollowUpPreviews(root = document, browser = window) {
    const triggers = root.querySelectorAll('[data-lot-follow-up-preview]');
    if (!triggers.length) return;
    const tooltip = root.createElement('div');
    tooltip.id = 'lot-follow-up-preview-tooltip';
    tooltip.className = 'gc-dossier-comments-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.style.pointerEvents = 'none';
    tooltip.hidden = true;
    root.body.append(tooltip);
    let active, request, timer;
    const hide = () => {
        browser.clearTimeout(timer);
        request?.abort();
        active?.removeAttribute('aria-describedby');
        active = null;
        tooltip.hidden = true;
    };
    const render = (trigger, items, fallback) => {
        if (active !== trigger) return;
        const heading = root.createElement('strong');
        heading.textContent = 'Commentaires et suivi';
        tooltip.replaceChildren(heading);
        for (const text of items.length ? items : [fallback]) {
            const line = root.createElement('p');
            line.className = 'mt-2 whitespace-pre-wrap break-words';
            line.textContent = text;
            tooltip.append(line);
        }
        tooltip.hidden = false;
        const rect = trigger.getBoundingClientRect();
        const point = commentTooltipPosition({ x: rect.left, y: rect.bottom, top: rect.top }, tooltip.getBoundingClientRect(),
            { width: root.documentElement.clientWidth, height: browser.innerHeight });
        tooltip.style.left = `${point.left}px`;
        tooltip.style.top = `${point.top}px`;
        trigger.setAttribute('aria-describedby', tooltip.id);
    };
    for (const trigger of triggers) {
        const show = () => {
            if (active === trigger) return;
            hide();
            active = trigger;
            timer = browser.setTimeout(async () => {
                const controller = new AbortController();
                request = controller;
                render(trigger, [], 'Chargement…');
                try {
                    const response = await browser.fetch(trigger.dataset.lotFollowUpPreview,
                        { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
                    if (!response.ok) throw new Error('Preview unavailable');
                    const data = await response.json();
                    if (!controller.signal.aborted) render(trigger, data.items.map(item => [
                        item.date, item.text, item.recall ? `Rappel : ${item.recall}` : null,
                    ].filter(Boolean).join('\n')), 'Aucun commentaire.');
                } catch {
                    if (!controller.signal.aborted) render(trigger, [], 'Aperçu indisponible.');
                }
            }, 200);
        };
        trigger.addEventListener('mouseenter', show);
        trigger.addEventListener('focus', show);
        trigger.addEventListener('mouseleave', () => { if (root.activeElement !== trigger && active === trigger) hide(); });
        trigger.addEventListener('blur', () => { if (active === trigger) hide(); });
        trigger.addEventListener('keydown', event => { if (event.key === 'Escape' && active === trigger) hide(); });
    }
}
