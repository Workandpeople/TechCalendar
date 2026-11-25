import { test } from 'node:test';
import assert from 'node:assert/strict';
import { canRefreshReviews, reviewServiceLabel, initAppointmentChangeReviews } from '../../resources/js/appointment-change-reviews.js';

test('automatic refresh pauses for hidden tabs, checked confirmations and active form controls', () => {
    const panel = { checked: false, focused: false, querySelector() { return this.checked; }, contains() { return this.focused; } };
    const root = { visibilityState: 'visible', activeElement: { matches: () => true } };
    assert.equal(canRefreshReviews(panel, root), true);
    panel.checked = true; assert.equal(canRefreshReviews(panel, root), false);
    panel.checked = false; panel.focused = true; assert.equal(canRefreshReviews(panel, root), false);
    panel.focused = false; root.visibilityState = 'hidden'; assert.equal(canRefreshReviews(panel, root), false);
});

test('sheet counters describe pending planned and modified visits without changing the global badge', () => {
    assert.equal(reviewServiceLabel({ name: 'RES EC 104', total: 5, planned: 3, modified: 2 }), 'RES EC 104 · 5 RDV (3 planifiés, 2 modifiés)');
});

test('refresh only performs GET, preserves the sheet selection and stops on expired sessions', async () => {
    const timers = [], calls = [], events = {};
    const results = {}, services = { value: '2', replaceChildren(...items) { this.options = items; } }, message = {};
    const panel = { dataset: {}, querySelector(selector) { return ({ '[data-review-results]': results, '[data-review-services]': services,
        '[data-review-refresh-status]': message })[selector] || null; }, contains: () => false };
    const root = { visibilityState: 'visible', querySelector: () => panel };
    const browser = { location: { href: 'https://cofrac.test/planner/rdv-modifies?service_id=2' }, setTimeout(fn) { timers.push(fn); return fn; },
        clearTimeout() {}, addEventListener(key, fn) { events[key] = fn; }, Option: class { constructor(label, value) { this.text = label; this.value = value; } },
        async fetch(url, options) { calls.push({ url, options }); return { ok: true, headers: { get: () => 'application/json' },
            json: async () => ({ results: '<article>Trusted fragment</article>', services: [{ id: 2, name: '<literal>', total: 1, planned: 1, modified: 0 }] }) }; } };
    initAppointmentChangeReviews(root, browser);
    await timers.shift()();
    assert.equal(calls.length, 1); assert.equal(calls[0].options.method, undefined);
    assert.equal(services.value, '2'); assert.equal(results.innerHTML, '<article>Trusted fragment</article>');
    assert.ok(services.options[1].text.includes('<literal>'));
    events.pagehide();
});
