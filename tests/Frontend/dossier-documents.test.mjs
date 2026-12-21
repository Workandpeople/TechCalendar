import { test } from 'node:test';
import assert from 'node:assert/strict';
import { reportActions, documentPreviewKind, initDocumentPreview, syncDossierDocumentUpload, initDossierDocuments } from '../../resources/js/dossier-documents.js';

test('report actions follow existing states instead of permitting arbitrary status jumps', () => {
    assert.deepEqual(reportActions('visited'), ['submit_control']);
    assert.deepEqual(reportActions('rt_control'), ['validate_report']);
    assert.deepEqual(reportActions('rt_control', false), []);
    assert.deepEqual(reportActions('recontrol'), ['validate_report']);
    assert.deepEqual(reportActions('report'), ['validate_report']);
    assert.deepEqual(reportActions('report', false), []);
    for (const state of ['pending', 'awaiting_visit', 'non_compliant', 'invoiced', undefined]) {
        assert.deepEqual(reportActions(state), []);
    }
});

test('a PDF pointer intent only preflights once and still refuses an attachment', async () => {
    for (const disposition of ['inline', 'attachment']) {
        const ui = previewHarness(async () => response('application/pdf', disposition));
        ui.link.dataset.documentPdf = '1';
        ui.link.handlers.pointerdown({ button: 0 });
        assert.equal(ui.calls.length, 1);
        assert.equal(ui.calls[0][1].method, 'HEAD');
        assert.equal(ui.content.children.length, 0);
        await ui.click();
        assert.equal(ui.calls.length, 1);
        assert.equal(ui.content.children.length, disposition === 'inline' ? 1 : 0);
    }
});

test('hover on a PDF never preflights off site or with data saver on', () => {
    const ui = previewHarness();
    ui.link.dataset.documentPdf = '1';
    ui.browser.navigator.connection = { saveData: true };
    ui.link.handlers.pointerdown({ button: 0 });
    ui.browser.navigator.connection.saveData = false;
    ui.link.href = 'https://other.example/file';
    ui.link.handlers.pointerdown({ button: 0 });
    assert.equal(ui.calls.length, 0);
});

function uploadHarness(states = ['report'], canReview = true) {
    const select = options => ({
        options: [{ value: '', dataset: {}, textContent: 'Choisir' }, ...options], value: '', required: true,
        get selectedOptions() { return this.options.filter(option => option.value === this.value); },
    });
    const operation = select(states.map((state, index) => ({ value: String(index + 1), dataset: { state }, textContent: `Fiche ${index + 1}` })));
    const appointment = select([{ value: '10', dataset: { operation: '1' } }]);
    const name = {};
    const nameField = { querySelector: () => name };
    const reportInput = { required: true };
    const fields = inputs => ({ querySelectorAll: () => inputs });
    const nodes = {
        '[data-report-operation]': operation, '[data-document-name]': nameField,
        '[data-operation-picker]': {}, '[data-operation-summary]': {},
        '[data-operation-fields]': fields([operation]), '[data-report-fields]': fields([reportInput]),
        '[data-visit-fields]': fields([appointment]), '[data-visit-appointment]': appointment,
        '[data-document-effect]': {}, '[type="file"]': {}, '[type="submit"]': {},
    };
    const handlers = {};
    const form = { type: 'report', audience: 'client', dataset: { canReview: canReview ? '1' : '0' },
        querySelector(selector) {
            if (selector === '[name="document_type"]:checked') return { value: this.type };
            if (selector === '[name="audience"]:checked') return { value: this.audience };
            return nodes[selector];
        },
        querySelectorAll(selector) {
            if (selector !== '[name="audience"]') return [];
            return ['internal', 'client', 'shared'].map(value => ({ value, set checked(checked) { if (checked) form.audience = value; } }));
        },
        addEventListener(name, handler) { handlers[name] = handler; },
    };
    return { form, nodes, operation, appointment, handlers, name, reportInput };
}

test('auto-selects the sole published report prestation without any hidden invalid required field', () => {
    const ui = uploadHarness();
    assert.equal(syncDossierDocumentUpload(ui.form), true);
    assert.equal(ui.operation.value, '1');
    assert.equal(ui.operation.disabled, false);
    assert.equal(ui.operation.required, false);
    assert.equal(ui.nodes['[data-operation-picker]'].hidden, true);
    assert.equal(ui.nodes['[data-operation-summary]'].textContent, 'Prestation : Fiche 1');
    assert.equal(ui.nodes['[type="submit"]'].disabled, false);
    assert.match(ui.nodes['[data-document-effect]'].textContent, /Rapport Genius/);
});

test('keeps a required multi-prestation choice visible and selects the only eligible prestation', () => {
    const ui = uploadHarness(['pending', 'report']);
    assert.equal(syncDossierDocumentUpload(ui.form), true);
    assert.equal(ui.operation.value, '2');
    assert.equal(ui.operation.required, true);
    assert.equal(ui.nodes['[data-operation-picker]'].hidden, false);
    const multiple = uploadHarness(['visited', 'report']);
    syncDossierDocumentUpload(multiple.form);
    assert.equal(multiple.operation.value, '');
    assert.equal(multiple.operation.required, true);
    assert.equal(multiple.nodes['[data-operation-picker]'].hidden, false);
});

test('explains unavailable report types or review rights instead of leaving a hidden required error', () => {
    for (const ui of [uploadHarness(['pending']), uploadHarness(['report'], false), uploadHarness([])]) {
        assert.equal(syncDossierDocumentUpload(ui.form), false);
        assert.equal(ui.operation.required, false);
        assert.equal(ui.operation.disabled, true);
        assert.equal(ui.nodes['[data-operation-picker]'].hidden, false);
        assert.equal(ui.nodes['[type="submit"]'].disabled, true);
        assert.match(ui.nodes['[data-document-effect]'].textContent, /Aucune fiche/);
        ui.form.type = 'free';
        assert.equal(syncDossierDocumentUpload(ui.form), true);
        assert.equal(ui.nodes['[type="submit"]'].disabled, false);
        assert.equal(ui.name.disabled, false);
        assert.equal(ui.reportInput.disabled, true);
    }
});

test('resynchronizes visit, report and free fields without disabling the selected report by mistake', () => {
    const ui = uploadHarness(['awaiting_visit', 'report']);
    ui.form.type = 'visit';
    assert.equal(syncDossierDocumentUpload(ui.form), true);
    assert.equal(ui.operation.value, '1');
    assert.equal(ui.appointment.value, '10');
    assert.equal(ui.appointment.disabled, false);
    assert.equal(ui.reportInput.disabled, true);
    assert.ok(!ui.nodes['[type="file"]'].accept.split(',').includes('.xls'));
    ui.form.type = 'report';
    ui.form.audience = 'internal';
    assert.equal(syncDossierDocumentUpload(ui.form), true);
    assert.equal(ui.operation.value, '2');
    assert.equal(ui.appointment.disabled, true);
    assert.equal(ui.reportInput.disabled, false);
    assert.equal(ui.nodes['[type="file"]'].accept, '.pdf,application/pdf');
    assert.match(ui.nodes['[data-document-effect]'].textContent, /Contrôle RT/);
    ui.form.type = 'free';
    syncDossierDocumentUpload(ui.form);
    assert.equal(ui.operation.disabled, true);
    assert.equal(ui.operation.required, false);
    assert.equal(ui.nodes['[data-document-name]'].hidden, false);
    assert.ok(ui.nodes['[type="file"]'].accept.split(',').includes('.xls'));
    assert.ok(ui.nodes['[type="file"]'].accept.split(',').includes('.xlsx'));
});

test('blocks an impossible keyboard submission and allows a valid report after switching type', () => {
    const ui = uploadHarness(['report']);
    ui.form.type = 'visit';
    initDossierDocuments({ querySelectorAll: selector => selector === '[data-document-upload]' ? [ui.form] : [], querySelector: () => null }, {});
    let prevented = false;
    ui.handlers.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    ui.form.type = 'report';
    ui.handlers.change({ target: { name: 'document_type', value: 'report' } });
    assert.equal(ui.form.audience, 'shared');
    prevented = false;
    ui.handlers.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
    assert.equal(ui.nodes['[type="submit"]'].disabled, false);
    ui.form.type = 'visit';
    ui.handlers.change({ target: { name: 'document_type', value: 'visit' } });
    assert.equal(ui.form.audience, 'client');
});

function response(mime = 'application/pdf', disposition = 'inline; filename="report.pdf"', extra = {}) {
    return { ok: true, redirected: false, headers: new Headers({ 'Content-Type': mime, 'Content-Disposition': disposition }), ...extra };
}

function element() {
    return {
        handlers: {}, attributes: {}, children: [], hidden: false,
        addEventListener(type, handler) { this.handlers[type] = handler; },
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this[name]; delete this.attributes[name]; },
        replaceChildren(...children) { this.children = children; },
    };
}

function previewHarness(fetch = async () => response(), loadPdfPreview) {
    const content = element();
    const status = element();
    const title = element();
    const download = element();
    const external = element();
    const close = element();
    const owner = { ...element(), createElement: (tagName) => ({ ...element(), tagName }) };
    const dialog = { ...element(), open: false, ownerDocument: owner,
        showModal() { this.open = true; },
        close() { this.open = false; this.handlers.close(); },
        querySelector: (selector) => ({ '[data-preview-content]': content, '[data-preview-status]': status,
            '[data-preview-title]': title, '[data-preview-download]': download,
            '[data-preview-external]': external, '[data-preview-close]': close })[selector],
    };
    const link = { ...element(), href: 'https://app.test/document/1?preview=1',
        dataset: { documentTitle: '<script>not markup</script>', documentDownload: 'https://app.test/document/1' },
        focus() { this.focused = true; },
    };
    const timers = new Map();
    let nextTimer = 0;
    const calls = [];
    const browser = { ...element(), location: new URL('https://app.test/dossier/1'), navigator: { pdfViewerEnabled: true },
        fetch: (...args) => { calls.push(args); return fetch(...args); },
        setTimeout: (callback) => { const id = ++nextTimer; timers.set(id, callback); return id; },
        clearTimeout: (id) => timers.delete(id),
    };
    initDocumentPreview({ querySelector: () => dialog, querySelectorAll: () => [link] }, browser, loadPdfPreview);
    const click = (extra = {}) => link.handlers.click({ button: 0, preventDefault() { this.defaultPrevented = true; }, ...extra });
    return { content, status, title, download, external, close, owner, dialog, link, browser, calls, timers, click };
}

test('only successful inline PDF and raster responses can become preview elements', () => {
    assert.equal(documentPreviewKind(response()), 'iframe');
    for (const mime of ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'IMAGE/PNG; charset=binary']) {
        assert.equal(documentPreviewKind(response(mime)), 'img');
    }
    for (const mime of ['text/html', 'image/svg+xml', 'application/octet-stream', 'application/zip', 'text/plain']) {
        assert.equal(documentPreviewKind(response(mime)), null);
    }
    for (const invalid of [response('application/pdf', 'attachment'), response('application/pdf', ''),
        response('application/pdf', 'inline-bogus'), response('application/pdf', 'inline', { ok: false }),
        response('application/pdf', 'inline', { redirected: true })]) assert.equal(documentPreviewKind(invalid), null);
});

test('mobile PDFs use one transfer only when the verified size is small', async () => {
    for (const [size, expected] of [[3145728, true], [8388608, true], [8388609, false], [0, false], [null, false]]) {
        const head = response();
        if (size !== null) head.headers.set('Content-Length', String(size));
        let single;
        const ui = previewHarness(async () => head, async () => ({
            renderPdfPreview(_url, _title, _content, _signal, singleTransfer) { single = singleTransfer; },
        }));
        ui.browser.navigator.userAgent = 'Android';
        await ui.click();
        assert.equal(single, expected);
        ui.dialog.close();
    }
});

test('mobile PDF opens the local canvas renderer and closing cancels the document', async () => {
    let active;
    const ui = previewHarness(undefined, async () => ({ renderPdfPreview(url, title, content, signal) {
        active = { url, title, signal };
        content.replaceChildren({ tagName: 'canvas' });
    } }));
    ui.browser.navigator.userAgent = 'Android';
    await ui.click();
    assert.equal(active.url, ui.link.href);
    assert.equal(ui.content.children[0].tagName, 'canvas');
    assert.equal(ui.status.hidden, true);
    ui.dialog.close();
    assert.equal(active.signal.aborted, true);
    assert.equal(ui.content.children.length, 0);
});

test('a PDF hint loads the mobile viewer while HEAD is pending, but never reads an unapproved file', async () => {
    for (const disposition of ['inline', 'attachment']) {
        let resolveHead, moduleStarted = false, rendered = false;
        const head = new Promise(resolve => { resolveHead = resolve; });
        const ui = previewHarness(() => head, async () => {
            moduleStarted = true;
            return { renderPdfPreview() { rendered = true; } };
        });
        ui.browser.navigator.userAgent = 'Android';
        ui.link.dataset.documentPdf = '1';
        const opening = ui.click();
        assert.equal(moduleStarted, true);
        assert.equal(rendered, false);
        assert.equal(ui.calls.length, 1);
        assert.equal(ui.calls[0][1].method, 'HEAD');
        resolveHead(response('application/pdf', disposition));
        await opening;
        assert.equal(rendered, disposition === 'inline');
    }
});

test('a mobile image does not load the PDF module', async () => {
    let moduleStarted = false;
    const ui = previewHarness(async () => response('image/png'), async () => { moduleStarted = true; });
    ui.browser.navigator.userAgent = 'Android';
    await ui.click();
    assert.equal(ui.content.children[0].tagName, 'img');
    assert.equal(moduleStarted, false);
});

test('a preview-only report never inherits the previous download link', async () => {
    const ui = previewHarness();
    await ui.click();
    assert.ok(ui.download.href);
    ui.link.dataset.documentPreviewOnly = '1';
    await ui.click();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.download.hidden, true);
    assert.equal(ui.download.href, undefined);
    delete ui.link.dataset.documentPreviewOnly;
    await ui.click();
    assert.equal(ui.download.hidden, false);
    assert.equal(ui.download.href, ui.link.dataset.documentDownload);
});

test('preflights with same-origin HEAD then embeds a PDF without a blocking sandbox or blob copy', async () => {
    const ui = previewHarness();
    await ui.click();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.title.textContent, ui.link.dataset.documentTitle);
    assert.equal(ui.external.href, ui.link.href);
    assert.equal(ui.download.href, ui.link.dataset.documentDownload);
    const [url, options] = ui.calls[0];
    assert.equal(url, ui.link.href);
    assert.equal(options.method, 'HEAD');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.cache, 'no-store');
    assert.equal(options.redirect, 'error');
    const media = ui.content.children[0];
    assert.equal(media.tagName, 'iframe');
    assert.equal(media.src, ui.link.href);
    assert.equal(media.title, ui.link.dataset.documentTitle);
    assert.equal(media.sandbox, undefined);
    media.handlers.load();
    assert.equal(ui.status.hidden, true);
    assert.equal(ui.dialog.attributes['aria-busy'], 'false');
    assert.equal(ui.timers.size, 0);
    ui.close.handlers.click();
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.content.children.length, 0);
    assert.equal(media.src, undefined);
    assert.equal(options.signal.aborted, true);
    assert.equal(ui.link.focused, true);
});

test('renders an image directly and reports decoding errors with accessible fallback links', async () => {
    const ui = previewHarness(async () => response('image/png'));
    await ui.click();
    const media = ui.content.children[0];
    assert.equal(media.tagName, 'img');
    assert.equal(media.alt, ui.link.dataset.documentTitle);
    media.handlers.error();
    assert.equal(ui.status.hidden, false);
    assert.match(ui.status.textContent, /Aperçu indisponible/);
    assert.equal(ui.content.children.length, 0);
    assert.equal(ui.dialog.attributes['aria-busy'], 'false');
});

test('keeps technician previews inside a dismissible dialog on mobile and installed apps without navigating', async () => {
    const ui = previewHarness();
    ui.link.dataset.documentNativeMobile = '';
    ui.browser.matchMedia = () => ({ matches: true });
    await ui.click();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.browser.location.href, 'https://app.test/dossier/1');
    ui.close.handlers.click();
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.link.focused, true);
    assert.equal(ui.browser.location.href, 'https://app.test/dossier/1');
    ui.browser.matchMedia = () => ({ matches: false });
    await ui.click();
    assert.equal(ui.dialog.open, true);
    const otherPortal = previewHarness();
    otherPortal.browser.matchMedia = () => ({ matches: true });
    await otherPortal.click();
    assert.equal(otherPortal.dialog.open, true);
});

test('can close a mobile preview and open the next document without retaining the previous media', async () => {
    const ui = previewHarness();
    ui.browser.matchMedia = () => ({ matches: true });
    await ui.click();
    const first = ui.content.children[0];
    ui.close.handlers.click();
    assert.equal(first.src, undefined);
    ui.link.href = 'https://app.test/document/2?preview=1';
    ui.link.dataset.documentDownload = 'https://app.test/document/2';
    ui.link.dataset.documentTitle = 'Deuxième document';
    await ui.click();
    assert.equal(ui.content.children.length, 1);
    assert.notEqual(ui.content.children[0], first);
    assert.equal(ui.content.children[0].src, ui.link.href);
    assert.equal(ui.title.textContent, 'Deuxième document');
    assert.equal(ui.calls.length, 2);
    assert.equal(ui.browser.location.href, 'https://app.test/dossier/1');
});

test('never embeds attachments, login pages, permission errors or network failures', async () => {
    for (const fetch of [async () => response('text/html'), async () => response('application/pdf', 'attachment'),
        async () => response('application/pdf', 'inline', { ok: false }), async () => { throw new Error('Network or redirect'); }]) {
        const ui = previewHarness(fetch);
        await ui.click();
        assert.equal(ui.content.children.length, 0);
        assert.equal(ui.status.hidden, false);
        assert.match(ui.status.textContent, /Aperçu indisponible/);
        assert.equal(ui.timers.size, 0);
    }
});

test('offers fallback when the local PDF renderer cannot display the document', async () => {
    const ui = previewHarness(undefined, async () => { throw new Error('renderer unavailable'); });
    ui.browser.navigator.pdfViewerEnabled = false;
    await ui.click();
    assert.equal(ui.content.children.length, 0);
    assert.match(ui.status.textContent, /Aperçu indisponible/);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.browser.location.href, 'https://app.test/dossier/1');
    ui.close.handlers.click();
    assert.equal(ui.dialog.open, false);
});

test('preserves modified clicks and refuses cross-origin, credentialed or non-HTTP URLs', async () => {
    const ui = previewHarness();
    for (const extra of [{ ctrlKey: true }, { metaKey: true }, { altKey: true }, { shiftKey: true }, { button: 1 }, { defaultPrevented: true }]) {
        await ui.click(extra);
    }
    for (const href of ['https://other.test/file.pdf', 'javascript:alert(1)', 'data:application/pdf,test', 'https://user:pass@app.test/file']) {
        ui.link.href = href;
        await ui.click();
    }
    ui.link.href = 'https://app.test/file';
    ui.link.dataset.documentDownload = 'https://other.test/file';
    await ui.click();
    assert.equal(ui.calls.length, 0);
    assert.equal(ui.dialog.open, false);
});

test('discards a response received after closing or after a newer preview was opened', async () => {
    const pending = [];
    const ui = previewHarness(() => new Promise((resolve) => pending.push(resolve)));
    const first = ui.click();
    ui.dialog.close();
    pending[0](response());
    await first;
    assert.equal(ui.content.children.length, 0);
    const second = ui.click();
    const third = ui.click();
    pending[2](response('image/png'));
    await third;
    pending[1](response());
    await second;
    assert.equal(ui.content.children[0].tagName, 'img');
    assert.equal(ui.calls[1][1].signal.aborted, true);
});

test('times out hung requests or media and cleans up on page exit', async () => {
    const ui = previewHarness(() => new Promise(() => {}));
    void ui.click();
    [...ui.timers.values()][0]();
    assert.equal(ui.calls[0][1].signal.aborted, true);
    assert.match(ui.status.textContent, /trop de temps/);
    const ready = previewHarness();
    await ready.click();
    [...ready.timers.values()][0]();
    assert.equal(ready.content.children.length, 0);
    await ready.click();
    ready.browser.handlers.pagehide();
    assert.equal(ready.content.children.length, 0);
    assert.equal(ready.timers.size, 0);
});

test('reports an enforced parent CSP block but ignores report-only violations', async () => {
    const ui = previewHarness();
    await ui.click();
    const event = { disposition: 'report', effectiveDirective: 'frame-src', blockedURI: ui.link.href };
    ui.owner.handlers.securitypolicyviolation(event);
    assert.equal(ui.content.children.length, 1);
    ui.owner.handlers.securitypolicyviolation({ ...event, disposition: 'enforce' });
    assert.equal(ui.content.children.length, 0);
    assert.match(ui.status.textContent, /Aperçu indisponible/);
});

test('retains native links when modal dialogs or fetch are unavailable', () => {
    for (const dialog of [null, {}]) {
        initDocumentPreview({ querySelector: () => dialog }, {});
    }
});
