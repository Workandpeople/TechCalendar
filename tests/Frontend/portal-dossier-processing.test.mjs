import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initPortalDossierProcessing } from '../../resources/js/portal-dossier-processing.js';

function fixture({ filtered = false } = {}) {
    const handlers = {}, requests = [], refreshes = [];
    const checkbox = { checked: false, defaultChecked: false, disabled: false };
    const label = { textContent: 'À traiter' }, feedback = { textContent: '' };
    const listing = {
        querySelector: () => filtered ? { value: 'pending' } : null,
        dispatchEvent: event => refreshes.push(event.type),
    };
    const form = {
        action: 'https://example.test/espace-client/dossiers/12/traitement', isConnected: true,
        matches: (selector) => selector === 'form[data-portal-dossier-processing]',
        querySelector: (selector) => selector.includes('checkbox') ? checkbox : selector === '[data-processing-label]' ? label : feedback,
        closest: () => listing,
    };
    const root = { addEventListener: (name, handler) => { handlers[name] = handler; } };
    const browser = {
        Event, FormData: class extends URLSearchParams { constructor() { super([['_method', 'PUT'], ['_token', 'test']]); } },
        fetch: (url, options) => new Promise(resolve => requests.push({ url, options, resolve })),
    };
    initPortalDossierProcessing(root, browser);
    const submit = () => handlers.submit({ target: form, preventDefault() {} });
    form.requestSubmit = submit;
    checkbox.form = form;
    checkbox.matches = () => true;

    return { checkbox, label, feedback, requests, refreshes, submit, change: () => handlers.change({ target: checkbox }) };
}

test('a checkbox change saves immediately with the CSRF form and preserves the unfiltered table', async () => {
    const ui = fixture();
    ui.checkbox.checked = true;
    ui.change();
    const request = ui.requests[0];
    assert.ok(ui.checkbox.disabled);
    assert.equal(request.options.body.get('_method'), 'PUT');
    assert.equal(request.options.body.get('_token'), 'test');
    assert.equal(request.options.body.get('processed'), '1');
    request.resolve(Response.json({ processed: true }));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.checkbox.disabled, false);
    assert.equal(ui.checkbox.defaultChecked, true);
    assert.equal(ui.label.textContent, 'Traité');
    assert.deepEqual(ui.refreshes, []);
});

test('a save reloads the filtered list and a rejected reset restores the last saved value', async () => {
    const ui = fixture({ filtered: true });
    ui.checkbox.checked = true;
    const mark = ui.submit();
    ui.requests[0].resolve(Response.json({ processed: true }));
    await mark;
    assert.deepEqual(ui.refreshes, ['techcalendar:refresh-filter-list']);
    ui.checkbox.checked = false;
    const reset = ui.submit();
    assert.equal(ui.requests[1].options.body.get('processed'), '0');
    ui.requests[1].resolve(Response.json({ message: 'Expired' }, { status: 419 }));
    await reset;
    assert.equal(ui.checkbox.checked, true);
    assert.equal(ui.label.textContent, 'Traité');
    assert.match(ui.feedback.textContent, /session a expiré/);
    assert.equal(ui.refreshes.length, 1);
});
