import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initBookingPendingCounts, renderBookingCounts, refreshPlanningSectionCounts, validBookingCounts } from '../../resources/js/booking-pending-count.js';

const counts = (cofrac = 3, lots = 4, mar = 427) => ({ sources: { cofrac, lots, mar }, total: cofrac + lots + (mar ?? 0), complete: mar !== null });
const settle = () => new Promise(resolve => setImmediate(resolve));
function counter(text = '0') {
    const attributes = new Map();
    const node = { textContent: text, hidden: false, dataset: { bookingSectionLabel: 'Planning' },
        setAttribute(key, value) { attributes.set(key, value); }, getAttribute: key => attributes.get(key),
        classList: { toggle(_name, hidden) { node.hidden = hidden; }, remove() { node.hidden = false; } },
    };
    return node;
}

function fixture({ enabled = true, hidden = false, endpoint = '/planner/book/counts', response = counts(), deferred = false, complete } = {}) {
    const events = {}, browserEvents = {}, marEvents = {}, timers = new Map(), requests = [], replies = [], resolvers = [];
    let nextTimer = 1;
    const pending = [counter('1'), counter('1')], sections = [counter('6'), counter('6')];
    const changes = [counter('5'), counter('5')];
    const sources = ['cofrac', 'lots', 'mar'].map(key => {
        const node = counter();
        node.dataset.bookingSourceCount = key;
        return node;
    });
    sections.forEach((node, index) => { node.closest = () => ({ querySelectorAll: () => [pending[index], changes[index]] }); });
    const panel = { dataset: { bookingCountsUrl: endpoint, bookingCountsComplete: complete } };
    const root = { hidden,
        querySelector: selector => selector === '[data-booking-counts-url]' ? (enabled ? panel : null)
            : selector === '[data-mymar-pending]' ? { addEventListener(name, fn) { marEvents[name] = fn; } } : null,
        querySelectorAll: selector => selector === '[data-booking-pending-count]' ? pending : selector === '[data-booking-section-count]' ? sections
            : selector === '[data-booking-source-count]' ? sources : [],
        addEventListener(name, fn) { events[name] = fn; },
    };
    const json = value => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => value });
    const browser = { location: { origin: 'https://crm.example.test' },
        setTimeout(fn, delay) { const id = nextTimer++; timers.set(id, { fn, delay }); return id; },
        clearTimeout(id) { timers.delete(id); },
        addEventListener(name, fn) { browserEvents[name] = fn; },
        async fetch(url, options) {
            requests.push({ url, options });
            return deferred ? new Promise(resolve => resolvers.push(value => resolve(json(value)))) : replies.shift() ?? json(response);
        },
    };
    initBookingPendingCounts(root, browser);
    return { root, browser, events, browserEvents, marEvents, timers, requests, replies, resolvers, pending, sections, changes, sources,
        async tick(delay = 45000) {
            const entry = [...timers].find(([, timer]) => timer.delay === delay);
            assert.ok(entry, `Missing timer ${delay}`); timers.delete(entry[0]); await entry[1].fn();
        },
    };
}

test('updates both booking badges without overwriting the sum of the folded Planning section', async () => {
    const ui = fixture(); await settle();
    for (const node of ui.pending) {
        assert.equal(node.textContent, '434');
        assert.equal(node.title, 'Cofrac : 3 · Lots : 4 · MAR : 427');
        assert.equal(node.getAttribute('aria-label'), '434 RDV à prendre');
    }
    for (const node of ui.sections) assert.equal(node.textContent, '439');
    assert.deepEqual(ui.sources.map(badge => badge.textContent), ['3', '4', '427']);
    ui.changes.forEach(node => { node.textContent = '1'; });
    refreshPlanningSectionCounts(ui.root);
    for (const node of ui.sections) assert.equal(node.textContent, '435');
    assert.equal(ui.requests[0].options.cache, 'no-store');
    assert.equal(ui.requests[0].options.credentials, 'same-origin');
    assert.equal(ui.requests[0].options.headers['X-Planning-Count-Mode'], 'poll');
});

test('does not request the count immediately if the page already shows a complete count', async () => {
    const ui = fixture({ complete: 'true' });
    ui.browserEvents.pageshow();
    assert.equal(ui.requests.length, 0);
    await ui.tick(15000);
    assert.equal(ui.requests.length, 1);
});

test('explicitly displays an incomplete MAR source instead of a false complete total', async () => {
    const ui = fixture({ response: counts(3, 4, null) }); await settle();
    for (const node of ui.pending) {
        assert.equal(node.textContent, '7+');
        assert.match(node.title, /MAR : indisponible/);
        assert.match(node.getAttribute('aria-label'), /total partiel/);
    }
    assert.equal(ui.sections[0].textContent, '12+');
    assert.deepEqual(ui.sources.map(badge => badge.textContent), ['3', '4', '?']);
    await ui.tick(4000);
    assert.ok([...ui.timers.values()].some(timer => timer.delay === 15000));
    renderBookingCounts(ui.root, counts(0, 0, 0));
    assert.equal(ui.pending[0].hidden, true);
    renderBookingCounts(ui.root, counts(0, 0, null));
    assert.equal(ui.pending[0].textContent, '0+');
    assert.equal(ui.pending[0].hidden, false);
});

test('rejects strings, negative counts, unsafe totals and inconsistent aggregates', () => {
    for (const value of [null, [], { ...counts(), total: 25 }, { ...counts(), complete: false },
        { ...counts(), sources: { cofrac: '3', lots: 4, mar: 427 } }, counts(-1), counts(1.5), counts(Number.MAX_SAFE_INTEGER)]) {
        assert.equal(validBookingCounts(value), false);
    }
    assert.equal(validBookingCounts(counts()), true);
    assert.equal(validBookingCounts(counts(0, 0, null)), true);
});

test('never sends a request to an external endpoint or from a hidden or nonplanning page', async () => {
    for (const options of [{ enabled: false }, { hidden: true }, { endpoint: 'https://elsewhere.example/counts' }, { endpoint: '/count?token=secret' }]) {
        const ui = fixture(options); await settle(); assert.equal(ui.requests.length, 0);
    }
    const ui = fixture({ hidden: true });
    ui.root.hidden = false; ui.events.visibilitychange(); await settle();
    assert.equal(ui.requests.length, 1);
    ui.browserEvents.pagehide(); assert.equal(ui.timers.size, 0);
    ui.browserEvents.pageshow(); await settle(); assert.equal(ui.requests.length, 2);
});

test('keeps the last valid count on errors, backs off and stops on revoked sessions', async () => {
    const ui = fixture(); await settle();
    ui.replies.push({ ok: false, status: 503 }); await ui.tick();
    assert.equal(ui.pending[0].textContent, '434');
    assert.ok([...ui.timers.values()].some(timer => timer.delay === 90000));
    for (const status of [401, 403, 419]) {
        const stopped = fixture(); await settle();
        stopped.replies.push({ ok: false, status }); await stopped.tick();
        assert.equal(stopped.timers.size, 0);
        stopped.browserEvents.pageshow(); await settle(); assert.equal(stopped.requests.length, 2);
    }
});

test('signals changes without sharing counts, and refreshes hidden tabs only when visible', async () => {
    const ui = fixture({ complete: 'true' });
    const updates = [];
    ui.browser.localStorage = { setItem: (key, value) => updates.push([key, value]) };
    await ui.events['techcalendar:booking-pending-changed']();
    assert.equal(updates[0][0], 'techcalendar.bookings.updated');
    assert.match(updates[0][1], /^\d+$/);
    ui.root.hidden = true;
    await ui.browserEvents.storage({ key: updates[0][0] });
    assert.equal(ui.requests.length, 1);
    ui.root.hidden = false;
    ui.events.visibilitychange(); await settle();
    assert.equal(ui.requests[1].options.headers['X-Planning-Count-Mode'], undefined);
    assert.equal(updates.length, 1);
    await ui.tick();
    assert.equal(ui.requests[2].options.headers['X-Planning-Count-Mode'], 'poll');
});

test('respects the server retry delay after rate limiting and retains the forced refresh', async () => {
    const ui = fixture({ complete: 'true' });
    ui.replies.push({ ok: false, status: 429, headers: { get: () => '8' } });
    await ui.events['techcalendar:incident-reviewed']();
    await ui.tick(8000);
    assert.equal(ui.requests[1].options.headers['X-Planning-Count-Mode'], undefined);
    assert.equal(ui.pending[0].textContent, '434');
});

test('refreshes on source actions and discards responses from an older in flight count', async () => {
    const ui = fixture({ deferred: true });
    assert.equal(ui.resolvers.length, 1);
    ui.events['techcalendar:booking-pending-changed']();
    assert.equal(ui.requests[1].options.headers['X-Planning-Count-Mode'], undefined);
    assert.equal(ui.requests[0].options.signal.aborted, true);
    ui.resolvers[1](counts(2, 0, 3)); await settle();
    ui.resolvers[0](counts(100, 100, 100)); await settle();
    assert.equal(ui.pending[0].textContent, '5');
    ui.marEvents['cofrac:mymar:changed'](); assert.equal(ui.requests.length, 3);
    ui.resolvers[2](counts(2, 0, 2)); await settle();
    assert.equal(ui.pending[0].textContent, '4');
});
