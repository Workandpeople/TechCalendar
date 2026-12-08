import test from 'node:test';
import assert from 'node:assert/strict';
import { initMymarPending, pendingPage, renderPendingRows } from '../../resources/js/mymar-pending.js';

const page = (after = 0, count = 25, next = null) => ({ format: 'cofrac.mymar-pending-bookings', version: 1, read_only: true,
    checked_at: 1793450000, next_after: next, items: Array.from({ length: count }, (_, i) => ({ dossier_id: after + i + 1,
        status_id: 14, phase: 'after_works', first_name: 'Test', last_name: '<img src=x onerror=alert(1)>',
        address: 'Lieu-dit', postal_code: '01560', city: 'Lescheroux', phone: '0600000000' })) });

function fixture({ hidden = true, url = '/planner/book/mar', fetch } = {}) {
    const nodes = [];
    const document = { createElement(tag) {
        const node = { tag, children: [], attrs: {}, handlers: {}, dataset: {}, ownerDocument: document, hidden: false,
            textContent: '', className: '', disabled: false,
            append(...children) { this.children.push(...children); },
            replaceChildren(...children) { this.children = children; },
            setAttribute(key, value) { this.attrs[key] = value; },
            addEventListener(key, callback) { (this.handlers[key] ??= []).push(callback); },
            dispatch(type) { for (const callback of this.handlers[type] ?? []) callback(); },
            set innerHTML(_) { assert.fail('unsafe HTML rendering'); },
        };
        nodes.push(node);
        return node;
    } };
    const panel = document.createElement('section');
    panel.hidden = hidden;
    panel.dataset.url = url;
    const children = Object.fromEntries(['list', 'status', 'refresh', 'previous', 'next', 'pagination', 'page'].map(key => [key, document.createElement('div')]));
    panel.querySelector = selector => children[selector.replace('[data-mymar-', '').replace(']', '')];
    const root = { querySelector: () => panel };
    const calls = [], timers = new Map();
    const browser = { location: { origin: 'https://cofrac.example' }, AbortController, addEventListener() {},
        setTimeout(callback) { const id = Symbol(); timers.set(id, callback); return id; },
        clearTimeout(id) { timers.delete(id); },
        fetch: async (...args) => { calls.push(args); return fetch ? fetch(...args) : response(page()); },
    };
    const activate = () => { panel.hidden = false; panel.dispatch('cofrac:mymar:activate'); };
    const deactivate = () => { panel.hidden = true; panel.dispatch('cofrac:mymar:deactivate'); };
    return { root, panel, children, browser, calls, timers, nodes, activate, deactivate };
}
const response = value => ({ ok: true, redirected: false, headers: new Headers({ 'Content-Type': 'application/json; charset=utf-8' }), json: async () => value });
const settle = () => new Promise(resolve => setImmediate(resolve));

test('pending MAR is deferred, same-origin, non-posting and initializes once', async () => {
    const ui = fixture();
    initMymarPending(ui.root, ui.browser);
    initMymarPending(ui.root, ui.browser);
    assert.equal(ui.calls.length, 0);
    ui.activate(); await settle();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.calls[0][0], 'https://cofrac.example/planner/book/mar?after=0');
    assert.equal(ui.calls[0][1].credentials, 'same-origin');
    assert.equal(ui.calls[0][1].cache, 'no-store');
    assert.equal(ui.calls[0][1].method, undefined);
    assert.match(ui.children.status.textContent, /25 demande/);
    ui.deactivate(); ui.activate(); await settle();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.panel.attrs['aria-busy'], 'false');
});

test('external and parameterized endpoints never cause a fetch', async () => {
    for (const url of ['https://evil.test/list', '//evil.test/list', '/list?token=secret', '/list#token', 'https://u:p@cofrac.example/list']) {
        const ui = fixture({ hidden: false, url });
        initMymarPending(ui.root, ui.browser); await settle();
        assert.equal(ui.calls.length, 0);
    }
});

test('renders external text safely and includes town without native booking actions', () => {
    const ui = fixture();
    renderPendingRows(ui.children.list, page(0, 1).items);
    const row = ui.children.list.children[0];
    assert.equal(row.attrs.role, 'listitem');
    assert.equal(row.className, 'gc-booking-request-row');
    assert.equal(ui.nodes.find(node => node.className === 'gc-booking-request-name').textContent, '<img src=x onerror=alert(1)> Test');
    assert.equal(ui.nodes.find(node => node.className === 'gc-booking-request-address').textContent, 'Lieu-dit, 01560 Lescheroux');
    assert.equal(ui.nodes.find(node => node.className === 'gc-booking-request-postal').textContent, 'CP 01560');
    assert.equal(row.tag, 'article');
    assert.equal(row.children.some(node => ['button', 'a', 'form'].includes(node.tag)), false);
});

test('shows the source company under the beneficiary safely and does not guess a missing company', () => {
    const ui = fixture(), value = page(0, 1);
    value.items[0].company_name = '<img src=x onerror=alert(1)> Société';
    pendingPage(value, 0);
    renderPendingRows(ui.children.list, value.items);
    assert.equal(ui.nodes.find(node => node.className === 'gc-booking-request-meta').textContent, value.items[0].company_name);
    const older = fixture();
    renderPendingRows(older.children.list, page(0, 1).items);
    assert.equal(older.nodes.find(node => node.className === 'gc-booking-request-meta').textContent, 'Société non renseignée');
    value.items[0].company_name = { unsafe: true };
    assert.throws(() => pendingPage(value, 0));
});

test('MAR actions use the common compact controls without changing their target or sending on render', () => {
    const ui = fixture(), calls = [], item = page(0, 1).items[0];
    renderPendingRows(ui.children.list, [item], { choose: value => calls.push(['choose', value]), problem: value => calls.push(['problem', value]) });
    assert.equal(calls.length, 0);
    const buttons = ui.nodes.filter(node => node.tag === 'button');
    assert.equal(buttons.length, 2);
    assert.equal(buttons[0].className, 'gc-booking-request-action gc-booking-request-action-primary');
    assert.equal(buttons[1].className, 'gc-booking-request-action gc-booking-request-action-warning');
    assert.match(buttons[0].attrs['aria-label'], /Placer le RDV :/);
    buttons[0].dispatch('click'); buttons[1].dispatch('click');
    assert.deepEqual(calls, [['choose', item], ['problem', item]]);
    assert.equal(ui.calls.length, 0);
});

test('only after-works rows render, keeping locality and missing data explicit', () => {
    const projected = fixture();
    const item = { ...page(0, 1).items[0], address: '1 rue du Test, 01560 LESCHEROUX' };
    renderPendingRows(projected.children.list, [item, { ...item, dossier_id: 2, status_id: 1, phase: 'initial' }]);
    assert.equal(projected.children.list.children.length, 1);
    assert.equal(projected.nodes.find(node => node.className === 'gc-booking-request-service-name').textContent, 'Visite après travaux');
    assert.equal(projected.nodes.find(node => node.className === 'gc-booking-request-address').textContent, item.address);
    const ui = fixture();
    renderPendingRows(ui.children.list, [{ ...page(0, 1).items[0], first_name: '', last_name: '', address: '', city: '', postal_code: '', phone: '' }]);
    for (const text of ['Bénéficiaire non renseigné', 'Adresse non renseignée', 'CP non renseigné', 'Téléphone non renseigné']) {
        assert.ok(ui.nodes.some(node => node.textContent === text));
    }
});

test('opens the MAR details with the full address even when source writes are disabled', () => {
    const ui = fixture(), calls = [], item = page(0, 1).items[0];
    renderPendingRows(ui.children.list, [item], null, (...args) => calls.push(args));
    assert.equal(calls.length, 0);
    const buttons = ui.nodes.filter(node => node.tag === 'button');
    assert.equal(buttons.length, 1);
    assert.equal(buttons[0].textContent, 'Voir');
    buttons[0].dispatch('click');
    assert.deepEqual(calls, [[item, 'Lieu-dit, 01560 Lescheroux', null, buttons[0]]]);
    assert.equal(ui.calls.length, 0);
});

test('uses keyset pagination with previous navigation and refresh preserving rows', async () => {
    const ui = fixture({ hidden: false, fetch: async url => {
        const cursor = Number(new URL(url).searchParams.get('after'));
        return response(page(cursor, cursor ? 1 : 25, cursor ? null : 25));
    } });
    initMymarPending(ui.root, ui.browser); await settle();
    assert.equal(ui.children.next.disabled, false);
    ui.children.next.dispatch('click'); await settle();
    assert.match(ui.calls[1][0], /after=25$/);
    assert.equal(ui.children.page.textContent, 'Page 2');
    assert.equal(ui.children.previous.disabled, false);
    assert.equal(ui.children.next.disabled, true);
    ui.children.previous.dispatch('click'); await settle();
    assert.equal(ui.children.page.textContent, 'Page 1');
    const row = ui.children.list.children[0];
    ui.children.refresh.dispatch('click');
    assert.equal(ui.children.list.children[0], row);
    await settle();
    assert.match(ui.calls.at(-1)[0], /after=0&refresh=1$/);
});

test('tab deactivation aborts and rejects late responses without replacing the list', async () => {
    let resolve;
    const ui = fixture({ fetch: () => new Promise(done => { resolve = done; }) });
    initMymarPending(ui.root, ui.browser);
    ui.activate();
    ui.deactivate();
    assert.equal(ui.calls[0][1].signal.aborted, true);
    resolve(response(page())); await settle();
    assert.equal(ui.children.list.children.some(row => row.tag === 'article'), false);
    assert.equal(ui.panel.attrs['aria-busy'], 'false');
});

test('distinguishes empty results, HTTP failures, login redirects, bad contracts and timeout', async () => {
    for (const failure of [{ ok: false }, { redirected: true }, { headers: new Headers({ 'Content-Type': 'text/html' }) }, { malformed: true }, { timeout: true }]) {
        const ui = fixture({ hidden: false, fetch: (_url, { signal }) => failure.timeout
            ? new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new Error('timeout'))))
            : Promise.resolve({ ...response(failure.malformed ? {} : page()), ...failure }) });
        initMymarPending(ui.root, ui.browser);
        if (failure.timeout) for (const callback of ui.timers.values()) callback();
        await settle();
        assert.match(ui.children.status.textContent, /indisponible/);
        assert.equal(ui.children.list.children.length, 0);
        assert.equal(ui.children.refresh.disabled, false);
    }
    const ui = fixture({ hidden: false, fetch: async () => response(page(0, 0)) });
    initMymarPending(ui.root, ui.browser); await settle();
    assert.match(ui.children.status.textContent, /Aucune demande/);
});

test('rejects unordered, oversized, mismatched-phase and unsafe cursor pages', () => {
    for (const change of [value => { value.items[0].dossier_id = 0; }, value => { value.items.reverse(); },
        value => { value.items.push(value.items[0]); }, value => { value.items[0].phase = 'initial'; },
        value => { value.items[0].status_id = 1; value.items[0].phase = 'initial'; },
        value => { value.next_after = 24; }, value => { value.read_only = false; }]) {
        const value = page(); change(value);
        assert.throws(() => pendingPage(value, 0));
    }
});

test('filtered pages advance through scanned initial visits even when the eligible page is short or empty', async () => {
    const value = page(0, 1, 50);
    assert.equal(pendingPage(value, 0).next_after, 50);
    assert.equal(pendingPage(page(0, 0, 50), 0).next_after, 50);
    const ui = fixture({ hidden: false, fetch: async url => response(Number(new URL(url).searchParams.get('after')) === 0 ? page(0, 0, 50) : page(50, 3)) });
    initMymarPending(ui.root, ui.browser); await settle();
    assert.equal(ui.children.next.disabled, false);
    ui.children.next.dispatch('click'); await settle();
    assert.match(ui.calls.at(-1)[0], /after=50$/);
    assert.equal(ui.children.list.children.length, 3);
    assert.match(ui.children.status.textContent, /3 demande\(s\) après travaux/);
});
