import test from 'node:test';
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { build } from 'vite';
import { runInNewContext } from 'node:vm';
import { initMymarActions, validateActionResult } from '../../resources/js/mymar-actions.js';

function fixture({ fetch, storage = new Map(), override = {} } = {}) {
    const nodes = [], calls = [], events = [];
    const document = { createElement(tag) {
        const value = { tag, children: [], handlers: {}, style: {}, value: '', disabled: false, textContent: '',
            classList: { add() {} }, setAttribute() {}, reportValidity: () => true,
            append(...elements) { this.children.push(...elements); }, addEventListener(key, fn) { this.handlers[key] = fn; },
            showModal() { this.open = true; }, close() { this.open = false; }, remove() { this.removed = true; },
            set innerHTML(_) { assert.fail('Unsafe external HTML'); },
        }; nodes.push(value); return value;
    } };
    document.body = document.createElement('body');
    const resume = document.createElement('button');
    const panel = { ownerDocument: document, dataset: { placeUrl: '/mar/place', problemUrl: '/mar/problem',
        statusUrl: '/mar/status/__REQUEST__', rescheduleUrl: '/mar/reschedule', scheduledUrl: '/mar/scheduled/__RDV__', csrf: 'csrf', userId: '1' }, querySelector: () => resume,
        dispatchEvent(event) { events.push(event); } };
    const browser = { location: { origin: 'https://cofrac.test' }, crypto: { randomUUID }, AbortController,
        sessionStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) },
        Event, CustomEvent, dispatchEvent: event => events.push(event), setTimeout, clearTimeout,
        TechCalendarDateTime: { serializeAppointmentInput: input => `${input}:00+01:00` },
        fetch: async (url, options) => { calls.push([url, options]); return fetch(url, options); }, ...override };
    return { root: { querySelector: () => panel, dispatchEvent: event => events.push(event) }, browser, nodes, calls, panel, storage, events, resume };
}
const json = (body, status = 200) => ({ ok: status < 400, status, redirected: false,
    headers: new Headers({ 'Content-Type': 'application/json' }), json: async () => body });
const result = (id, state) => ({ request_id: id, state, confirmed: state === 'confirmed', terminal: ['confirmed', 'rejected'].includes(state), message: state });
const payload = { dossier_id: 12, expected_revision: 'a'.repeat(64), technician_id: 3, starts_at: '2026-11-05T10:00:00+01:00', duration_minutes: 60 };

const mailButton = ui => ui.nodes.findLast(node => node.textContent === 'Envoyer le mail de confirmation après travaux');
const receipt = (id, action) => ({ ...result(id, 'confirmed'), action, dossier_id: 12,
    source_result: { rdv_id: 556, starts_at: payload.starts_at } });
const scheduled = { rdv_id: 556, dossier_id: 12, email: 'beneficiaire@example.test', starts_at: '2026-11-05T09:00:00Z',
    expected_revision: 'b'.repeat(64) };

test('a confirmed placement offers a separate recipient check and sends only on explicit confirmation', async () => {
    const ui = fixture({ fetch: async (url, options) => {
        if (url.endsWith('/place')) return json(receipt(JSON.parse(options.body).request_id, 'place'));
        if (url.endsWith('/scheduled/556')) return json(scheduled);
        return json({ state: 'sent', message: 'Confirmation envoyée.' });
    } });
    ui.panel.dataset.mailUrl = '/mar/mail/__RDV__';
    await initMymarActions(ui.root, ui.browser).place(payload);
    assert.equal(ui.calls.length, 1);
    await mailButton(ui).handlers.click();
    assert.equal(ui.calls.length, 2);
    assert.equal(ui.calls[1][1].method, 'GET');
    assert.ok(ui.nodes.some(node => node.textContent.includes(scheduled.email)));
    const send = ui.nodes.find(node => node.textContent === 'Confirmer l’envoi');
    await Promise.all([send.handlers.click(), send.handlers.click()]);
    assert.equal(ui.calls.length, 3);
    assert.equal(ui.calls[2][0], 'https://cofrac.test/mar/mail/556');
    assert.equal(ui.calls[2][1].method, 'POST');
    assert.deepEqual(JSON.parse(ui.calls[2][1].body), { expected_revision: scheduled.expected_revision });
    assert.ok(send.hidden);
});

test('only the verified replacement offers a mail for the new appointment, never the previous one', async () => {
    let id;
    const ui = fixture({ fetch: async (url, options) => {
        if (options.method === 'POST') {
            id = JSON.parse(options.body).request_id;
            return json(result(id, 'queued'));
        }
        return json(url.includes('/status/') ? receipt(id, 'reschedule') : scheduled);
    } });
    ui.panel.dataset.mailUrl = '/mar/mail/__RDV__';
    await initMymarActions(ui.root, ui.browser).reschedule({ ...payload, rdv_id: 555 });
    assert.equal(mailButton(ui), undefined);
    await ui.nodes.find(node => node.textContent === 'Vérifier la confirmation').handlers.click();
    await mailButton(ui).handlers.click();
    assert.equal(ui.calls.at(-1)[0], 'https://cofrac.test/mar/scheduled/556');
    assert.equal(ui.calls.filter(([, options]) => options.method === 'POST').length, 1);
});

test('no send button for a changed visit, missing email or missing revision', async () => {
    for (const change of [{ rdv_id: 557 }, { dossier_id: 13 }, { starts_at: '2026-11-08T10:00:00Z' },
        { email: null }, { expected_revision: null }]) {
        const ui = fixture({ fetch: async (_url, options) => options.method === 'POST'
            ? json(receipt(JSON.parse(options.body).request_id, 'place')) : json({ ...scheduled, ...change }) });
        ui.panel.dataset.mailUrl = '/mar/mail/__RDV__';
        await initMymarActions(ui.root, ui.browser).place(payload);
        await mailButton(ui).handlers.click();
        assert.ok(!ui.nodes.some(node => node.textContent === 'Confirmer l’envoi'));
        assert.equal(ui.calls.length, 2);
    }
});

test('does not offer an email on an unrelated or invalid receipt', async () => {
    for (const change of [{ action: 'problem' }, { dossier_id: 13 }, { source_result: null }, { source_result: { rdv_id: 0 } }]) {
        const ui = fixture({ fetch: async (_url, options) => json({ ...receipt(JSON.parse(options.body).request_id, 'place'), ...change }) });
        ui.panel.dataset.mailUrl = '/mar/mail/__RDV__';
        await initMymarActions(ui.root, ui.browser).place(payload);
        assert.equal(mailButton(ui), undefined);
    }
});

test('never sends during initialization and posts once with CSRF and a persistent request identity', async () => {
    const ui = fixture({ fetch: async (_url, options) => json(result(JSON.parse(options.body).request_id, 'confirmed')) });
    const actions = initMymarActions(ui.root, ui.browser);
    assert.equal(ui.calls.length, 0);
    const response = await actions.place(payload);
    assert.equal(response.confirmed, true);
    assert.equal(ui.calls[0][1].headers['X-CSRF-TOKEN'], 'csrf');
    assert.equal(ui.calls[0][1].credentials, 'same-origin');
    assert.equal(ui.calls[0][1].method, 'POST');
    assert.deepEqual(JSON.parse(ui.storage.get('cofrac.mar.confirmations.1')), {});
    assert.equal(ui.events.some(event => event.type === 'cofrac:mymar:updated'), true);
});

test('a timeout does not retry POST; reopening or reloading only offers receipt verification', async () => {
    const ui = fixture({ fetch: async () => { throw new Error('Network lost'); } });
    const actions = initMymarActions(ui.root, ui.browser);
    assert.equal(await actions.place(payload), null);
    assert.equal(await actions.place(payload), null);
    assert.equal(ui.calls.length, 1);
    const record = JSON.parse(ui.storage.get('cofrac.mar.confirmations.1'))['12'];
    const reloaded = fixture({ storage: ui.storage, fetch: async (_url, options) => {
        assert.equal(options.method, 'GET'); return json(result(record.id, 'confirmed'));
    } });
    const restored = initMymarActions(reloaded.root, reloaded.browser);
    restored.resume();
    const verify = reloaded.nodes.findLast(node => node.textContent === 'Vérifier la confirmation');
    await verify.handlers.click();
    assert.equal(reloaded.calls.length, 1);
    assert.match(reloaded.calls[0][0], new RegExp(`/mar/status/${record.id}$`));
    assert.deepEqual(JSON.parse(reloaded.storage.get('cofrac.mar.confirmations.1')), {});
    assert.equal(verify.hidden, true);
});

test('initial placement allows the same bounded confirmation and cache refresh time as replacement', async () => {
    const delays = [];
    const ui = fixture({ override: { setTimeout: (_callback, delay) => { delays.push(delay); return 1; }, clearTimeout() {} },
        fetch: async (_url, options) => json(result(JSON.parse(options.body).request_id, 'confirmed')) });
    await initMymarActions(ui.root, ui.browser).place(payload);
    assert.deepEqual(delays, [30000]);
});

test('definitive validation errors do not leave a misleading in-flight command', async () => {
    const ui = fixture({ fetch: async () => json({ errors: { starts_at: ['Créneau indisponible'] } }, 422) });
    await assert.rejects(initMymarActions(ui.root, ui.browser).place(payload), /Créneau indisponible/);
    assert.deepEqual(JSON.parse(ui.storage.get('cofrac.mar.confirmations.1')), {});
});

test('malformed success and rejected HTML are never displayed as confirmed delivery', async () => {
    for (const fetch of [async () => json({ confirmed: true }), async () => ({ ...json({}), headers: new Headers({ 'Content-Type': 'text/html' }) })]) {
        const ui = fixture({ fetch });
        assert.equal(await initMymarActions(ui.root, ui.browser).place(payload), null);
        assert.equal(Object.keys(JSON.parse(ui.storage.get('cofrac.mar.confirmations.1'))).length, 1);
    }
    assert.throws(() => validateActionResult({ ...result('id', 'queued'), confirmed: true }, 'id'));
});

test('choosing a MAR visit starts analysis directly without a duration dialog or a write request', () => {
    const ui = fixture();
    initMymarActions(ui.root, ui.browser).choose({ dossier_id: 12, first_name: 'Test', last_name: '<script>not HTML</script>' });
    assert.equal(ui.nodes.some(node => ['select', 'dialog'].includes(node.tag)), false);
    assert.equal(ui.calls.length, 0);
    assert.equal(ui.events.at(-1).type, 'cofrac:mymar:select');
    assert.deepEqual(ui.events.at(-1).detail, { dossier_id: 12 });
});

test('does not initialize action endpoints pointing to a different origin', () => {
    const ui = fixture(); ui.panel.dataset.placeUrl = 'https://evil.test/place';
    assert.equal(initMymarActions(ui.root, ui.browser), null);
    assert.equal(ui.calls.length, 0);
});

test('production-minified actions initialize with the browser defaults, including on unrelated pages', async () => {
    const output = await build({ configFile: false, logLevel: 'silent', build: {
        write: false, minify: true, lib: { entry: new URL('../../resources/js/mymar-actions.js', import.meta.url).pathname,
            name: 'MymarActions', formats: ['iife'] },
    } });
    const code = (Array.isArray(output) ? output[0] : output).output.find(chunk => chunk.type === 'chunk').code;
    const ui = fixture();
    const context = { document: ui.root, window: ui.browser, URL };
    runInNewContext(`${code}\nglobalThis.result = MymarActions.initMymarActions();`, context);
    assert.equal(typeof context.result.choose, 'function');
    assert.equal(ui.calls.length, 0);
    const unrelated = { document: { querySelector: () => null }, window: ui.browser, URL };
    runInNewContext(`${code}\nglobalThis.result = MymarActions.initMymarActions();`, unrelated);
    assert.equal(unrelated.result, null);
});

test('quick replacement reads its source first and confirms one POST with a distinct result dialog', async () => {
    const ui = fixture({ fetch: async (_url, options) => options.method === 'GET' ? json({ rdv_id: 555 })
        : json(result(JSON.parse(options.body).request_id, 'confirmed')) });
    const actions = initMymarActions(ui.root, ui.browser);
    assert.equal((await actions.scheduled(555)).rdv_id, 555);
    assert.equal(ui.calls[0][1].method, 'GET');
    await actions.reschedule({ ...payload, rdv_id: 555 });
    assert.equal(JSON.parse(ui.calls[1][1].body).rdv_id, 555);
    assert.equal(ui.calls[1][0], 'https://cofrac.test/mar/reschedule');
    assert.equal(ui.nodes.some(node => node.tag === 'h2' && node.textContent === 'Confirmation MYMAR'), true);
    assert.equal(ui.nodes.findLast(node => node.textContent === 'Vérifier la confirmation').hidden, true);
});

test('a replacement timeout is only verified, never posted twice', async () => {
    const ui = fixture({ fetch: async () => { throw new Error('timeout'); } });
    const actions = initMymarActions(ui.root, ui.browser);
    await actions.reschedule({ ...payload, rdv_id: 555 });
    await actions.reschedule({ ...payload, rdv_id: 555 });
    assert.equal(ui.calls.length, 1);
    assert.equal(JSON.parse(ui.storage.get('cofrac.mar.confirmations.1'))['12'].action, 'reschedule');
});

test('rejected commands refresh the pending list but do not announce a changed calendar', async () => {
    const ui = fixture({ fetch: async (_url, options) => json(result(JSON.parse(options.body).request_id, 'rejected')) });
    await initMymarActions(ui.root, ui.browser).place(payload);
    assert.equal(ui.events.some(event => event.type === 'cofrac:mymar:changed'), true);
    assert.equal(ui.events.some(event => event.type === 'cofrac:mymar:updated'), false);
});
