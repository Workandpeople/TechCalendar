import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initDocumentUploads, uploadLotDocuments } from '../../resources/js/document-upload.js';

function harness() {
    const requests = [];
    const handlers = {};
    const browser = {
        location: { href: 'https://crm.test/dossier#autre', origin: 'https://crm.test', pathname: '/dossier',
            reload() { this.reloaded = true; } },
        history: { replaceState(state, title, url) { this.url = url; } },
        FormData: class extends FormData {
            constructor(form) {
                super();
                if (form) this.append('document', form.input.files[0]);
            }
        },
        XMLHttpRequest: class {
            upload = {};
            headers = {};
            open(method, url) { this.method = method; this.url = url; }
            setRequestHeader(key, value) { this.headers[key] = value; }
            send(data) { this.data = data; requests.push(this); }
            abort() { this.onabort(); }
            finish(status, data) { this.status = status; this.response = data; this.onload(); }
        },
    };
    const bar = { removeAttribute() { delete this.value; } };
    const fields = { progress: bar, '[data-upload-stage]': {}, '[data-upload-percent]': {}, '[data-upload-stop]': {},
        '[data-upload-filename]': {}, '[data-upload-size]': {} };
    const error = {};
    const submit = { focus() {} };
    const close = {};
    const dialog = { querySelector: () => close, addEventListener(name, fn) { handlers[name] = fn; } };
    const meter = { hidden: true, dataset: {}, focus() {}, scrollIntoView() {}, querySelector: key => fields[key], closest: () => form };
    const form = {
        input: { files: [new File(['test'], 'preuve.pdf')] }, action: '/documents', children: [],
        addEventListener(name, fn) { handlers[name] = fn; }, closest: () => dialog,
        toggleAttribute(name, state) { this.busy = state; }, hasAttribute() { return this.busy; },
        querySelector(key) { return { '[data-upload-meter]': meter, '[data-upload-error]': error,
            '[type="submit"]': submit, 'input[type="file"]': this.input }[key]; },
    };
    initDocumentUploads({ querySelectorAll: () => [meter] }, browser);
    return { browser, requests, form, bar, error, meter, close, submit, send: () => handlers.submit({ preventDefault() {} }), handlers };
}

test('reports actual progress, locks duplicate submissions and waits for confirmation before reloading a fragment', async () => {
    const ui = harness();
    const result = ui.send();
    await ui.send();
    assert.equal(ui.requests.length, 1);
    const [request] = ui.requests;
    assert.equal(request.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(ui.submit.disabled, true);
    assert.equal(ui.close.disabled, true);
    assert.equal(ui.meter.dataset.phase, 'sending');
    request.upload.onprogress({ lengthComputable: false });
    assert.equal(ui.bar.value, undefined);
    request.upload.onprogress({ lengthComputable: true, loaded: 10, total: 40 });
    assert.equal(ui.bar.value, 25);
    request.upload.onload();
    assert.equal(ui.meter.querySelector('[data-upload-stop]').hidden, true);
    assert.equal(ui.meter.dataset.phase, 'saving');
    assert.equal(ui.browser.location.reloaded, undefined);
    request.finish(201, { url: '/dossier#documents' });
    await result;
    assert.equal(ui.meter.dataset.phase, 'saved');
    assert.equal(ui.browser.history.url, 'https://crm.test/dossier#documents');
    assert.equal(ui.browser.location.reloaded, true);
});

test('allows stopping an active transfer without losing the selection or starting another request', async () => {
    const ui = harness();
    const result = ui.send();
    ui.meter.querySelector('[data-upload-stop]').onclick();
    await result;
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.submit.disabled, false);
    assert.equal(ui.form.input.files[0].name, 'preuve.pdf');
    assert.match(ui.error.textContent, /interrompu/);
});

test('honours existing validation and leaves a recontrol without a file to native submission', async () => {
    const ui = harness();
    await ui.handlers.submit({ defaultPrevented: true });
    ui.form.input.files = [];
    await ui.handlers.submit({});
    assert.equal(ui.requests.length, 0);
    assert.equal(ui.meter.hidden, true);
});

test('keeps form data after validation or network failure, never resends automatically or follows an external URL', async () => {
    const ui = harness();
    const file = ui.form.input.files[0];
    for (const [fail, expected] of [
        [xhr => xhr.finish(422, { errors: { document: ['Fichier invalide'] } }), /Fichier invalide/],
        [xhr => xhr.finish(422, { errors: { name: ['validation.required'], document: ['Classeur Excel invalide'] } }), /Classeur Excel invalide/],
        [xhr => xhr.finish(422, { errors: { document: ['validation.mimes'] } }), /Vérifiez les champs/],
        [xhr => xhr.finish(419, null), /Session expirée/],
        [xhr => xhr.finish(413, null), /1 Go/],
        [xhr => xhr.onerror(), /non confirmé/],
        [xhr => xhr.finish(201, { url: 'https://other.test/' }), /non confirmé/],
    ]) {
        const result = ui.send();
        assert.equal(ui.requests.length, 1);
        fail(ui.requests.shift());
        await result;
        assert.match(ui.error.textContent, expected);
        assert.equal(ui.submit.disabled, false);
        assert.equal(ui.close.disabled, false);
        assert.equal(ui.meter.hidden, true);
        assert.equal(ui.form.input.files[0], file);
        assert.equal(ui.browser.location.reloaded, undefined);
    }
});

test('a failed second lot upload can resume without repeating the first file or changing sharing', async () => {
    const ui = harness();
    const appointment = { id: 8, documents_upload_url: '/lot/documents' };
    const context = {
        form: ui.form, uploadedCount: 0, onAppointmentUpdated() {},
        stagedFiles: [new File(['one'], 'a.pdf'), new File(['two'], 'b.pdf')],
        uploadList: { children: [{}, {}], querySelector: key => key.includes('audience') ? { value: 'client' } : null },
    };
    const send = () => uploadLotDocuments(context, appointment, 'Devis', 'test-token', ui.browser);
    const first = send();
    assert.equal(ui.requests[0].data.get('batch_intermediate'), '1');
    ui.requests[0].finish(201, { lot_appointment_id: appointment.id, document: { id: 12, name: 'Devis' } });
    await new Promise(resolve => setImmediate(resolve));
    ui.requests[1].finish(422, { errors: { document: ['Refusé'] } });
    await assert.rejects(first, /Refusé/);
    assert.equal(context.uploadedCount, 1);
    const retry = send();
    assert.equal(ui.requests[2].data.has('batch_intermediate'), false);
    ui.requests[2].finish(201, { appointment });
    await retry;
    assert.deepEqual(ui.requests.map(xhr => xhr.data.get('document').name), ['a.pdf', 'b.pdf', 'b.pdf']);
    assert.equal(ui.requests[2].data.get('audience'), 'client');
    assert.equal(ui.requests[2].data.get('_token'), 'test-token');
});
