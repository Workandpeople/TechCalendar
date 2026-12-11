import assert from 'node:assert/strict';
import { test } from 'node:test';
import { commentTooltipPosition, initDossierComments } from '../../resources/js/dossier-comments.js';

test('keeps comment tooltips within the screen and flips them above the bottom edge', () => {
    const viewport = { width: 1000, height: 800 };
    assert.deepEqual(commentTooltipPosition({ x: 200, y: 100 }, { width: 384, height: 300 }, viewport), { left: 200, top: 112 });
    assert.deepEqual(commentTooltipPosition({ x: 950, y: 740 }, { width: 384, height: 300 }, viewport), { left: 604, top: 428 });
    assert.deepEqual(commentTooltipPosition({ x: 950, y: 740, top: 720 }, { width: 384, height: 300 }, viewport), { left: 604, top: 408 });
    assert.deepEqual(commentTooltipPosition({ x: -5, y: 40 }, { width: 366, height: 600 }, { width: 390, height: 640 }), { left: 12, top: 12 });
});

function fixture({ empty = false, path, fetch } = {}) {
    const handlers = new Map();
    const attributes = new Map();
    const listen = (name) => (event, handler) => handlers.set(`${name}:${event}`, handler);
    const trigger = {
        dataset: { dossierCommentsUrl: path },
        addEventListener: listen('trigger'),
        getBoundingClientRect: () => ({ left: 100, top: 40, bottom: 60 }),
        setAttribute: (key, value) => attributes.set(key, value),
        removeAttribute: (key) => attributes.delete(key),
    };
    const row = {
        addEventListener: listen('row'),
        querySelector: () => trigger,
    };
    const tooltip = {
        style: {}, setAttribute() {}, addEventListener: listen('tooltip'),
        querySelectorAll: () => [],
        getBoundingClientRect: () => ({ width: 384, height: 200 }),
        contains: (target) => target === tooltip,
    };
    const timers = new Map();
    let nextTimer = 0;
    const root = {
        rows: empty ? [] : [row], querySelectorAll: () => root.rows,
        querySelector: selector => selector === '[data-dossier-list]' ? {} : null,
        createElement: () => tooltip, body: { append() {} },
        documentElement: { clientWidth: 1000 }, activeElement: null, addEventListener: listen('root'),
    };
    const browser = {
        innerHeight: 800, addEventListener: listen('browser'),
        location: { origin: 'https://crm.example.test' }, fetch,
        clearTimeout: id => timers.delete(id),
        setTimeout: (callback, delay) => { timers.set(++nextTimer, { callback, delay }); return nextTimer; },
    };
    initDossierComments(root, browser);
    return { root, row, trigger, tooltip, attributes, handlers, emit: (name, event = {}) => handlers.get(name)(event),
        tick(delay) {
            const entry = [...timers].find(([, timer]) => delay == null || timer.delay === delay);
            if (!entry) return;
            timers.delete(entry[0]);
            return entry[1].callback();
        },
    };
}

test('shows an empty state without a request and remains hoverable', () => {
    const ui = fixture();
    ui.emit('trigger:pointerenter', { pointerType: 'mouse', clientX: 100, clientY: 200 });
    assert.equal(ui.tooltip.hidden, false);
    assert.match(ui.tooltip.textContent, /Aucun commentaire/);
    assert.equal(ui.attributes.get('aria-describedby'), 'dossier-comments-tooltip');
    ui.emit('trigger:pointerleave');
    ui.emit('tooltip:pointerenter');
    ui.tick();
    assert.equal(ui.tooltip.hidden, false);
    ui.emit('tooltip:pointerleave');
    ui.tick();
    assert.equal(ui.tooltip.hidden, true);
    assert.equal(ui.attributes.has('aria-describedby'), false);
});

test('fetches the escaped fragment only after deliberate hover, then reuses it on focus', async () => {
    const preview = '<p>&lt;script&gt;Commentaire&lt;/script&gt;</p>';
    const calls = [];
    const ui = fixture({ path: '/v2/dossiers/7/commentaires/apercu', fetch: async (url, options) => {
        calls.push({ url, options });
        return { ok: true, headers: { get: () => 'application/json' }, json: async () => ({ preview }) };
    } });
    ui.emit('trigger:pointerenter', { pointerType: 'mouse', clientX: 100, clientY: 200 });
    assert.equal(calls.length, 0);
    ui.emit('trigger:pointerleave');
    ui.tick(150);
    await ui.tick(200);
    assert.equal(calls.length, 0);

    ui.emit('trigger:pointerenter', { pointerType: 'mouse', clientX: 100, clientY: 200 });
    await ui.tick(200);
    assert.equal(calls[0].url, 'https://crm.example.test/v2/dossiers/7/commentaires/apercu');
    assert.equal(calls[0].options.redirect, 'error');
    assert.equal(ui.tooltip.innerHTML, preview);
    ui.emit('root:techcalendar:dossiers-before-update');
    ui.emit('trigger:focus');
    assert.equal(calls.length, 1);
    assert.equal(ui.tooltip.innerHTML, preview);
});

test('aborts a pending preview before replacing the list and ignores its late response', async () => {
    let resolve, signal;
    const ui = fixture({ path: '/preview', fetch: (_url, options) => {
        signal = options.signal;
        return new Promise(resolver => { resolve = resolver; });
    } });
    ui.emit('trigger:focus');
    ui.emit('root:techcalendar:dossiers-before-update');
    assert.equal(signal.aborted, true);
    resolve({ ok: true, headers: { get: () => 'application/json' }, json: async () => ({ preview: '<p>Stale</p>' }) });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.tooltip.hidden, true);
    assert.equal(ui.tooltip.innerHTML, undefined);
});

test('supports keyboard focus and dismissal without interfering with touch navigation', () => {
    const ui = fixture();
    ui.emit('trigger:pointerenter', { pointerType: 'touch' });
    assert.equal(ui.tooltip.hidden, true);
    ui.root.activeElement = ui.trigger;
    ui.emit('trigger:focus');
    assert.equal(ui.tooltip.hidden, false);
    ui.emit('root:scroll', { target: ui.root });
    assert.equal(ui.tooltip.hidden, false);
    assert.equal(ui.tooltip.style.top, '72px');
    ui.emit('trigger:pointerleave');
    ui.tick();
    assert.equal(ui.tooltip.hidden, false);
    ui.emit('root:keydown', { key: 'Escape' });
    assert.equal(ui.tooltip.hidden, true);
    ui.emit('trigger:focus');
    ui.emit('trigger:blur');
    assert.equal(ui.tooltip.hidden, true);
});

test('closes on page scrolling or resizing but allows scrolling long comments', () => {
    const ui = fixture();
    ui.emit('trigger:focus');
    ui.emit('root:scroll', { target: ui.tooltip });
    assert.equal(ui.tooltip.hidden, false);
    ui.emit('root:scroll', { target: ui.root });
    assert.equal(ui.tooltip.hidden, true);
    ui.emit('trigger:focus');
    ui.emit('browser:resize');
    assert.equal(ui.tooltip.hidden, true);
});

test('does not create a tooltip on unrelated pages', () => {
    initDossierComments({ querySelectorAll: () => [] }, {});
});

test('does not replace an open map on client hover but allows explicit keyboard focus', () => {
    const ui = fixture();
    ui.root.querySelector = () => ({ hidden: false });
    ui.emit('trigger:pointerenter', { pointerType: 'mouse', clientX: 100, clientY: 200 });
    assert.equal(ui.tooltip.hidden, true);
    ui.emit('trigger:focus');
    assert.equal(ui.tooltip.hidden, false);
});

test('binds ajax rows even after an initially empty search and dismisses stale tooltips', () => {
    const ui = fixture({ empty: true });
    ui.root.rows = [ui.row];
    ui.emit('root:techcalendar:dossiers-updated');
    ui.emit('trigger:focus');
    assert.equal(ui.tooltip.hidden, false);
    ui.emit('root:techcalendar:dossiers-before-update');
    assert.equal(ui.tooltip.hidden, true);
    assert.equal(ui.attributes.has('aria-describedby'), false);
    ui.emit('root:techcalendar:dossiers-updated');
    ui.emit('trigger:focus');
    assert.equal(ui.tooltip.hidden, false);
});

test('does not bind comment tooltips to the whole dossier row', () => {
    const ui = fixture();
    assert.equal([...ui.handlers.keys()].some(name => name.startsWith('row:')), false);
    assert.equal(ui.handlers.has('trigger:pointerenter'), true);
    assert.equal(ui.handlers.has('trigger:pointerleave'), true);
});
