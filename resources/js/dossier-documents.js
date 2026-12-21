export function reportActions(state, canReview = true) {
    if (state === 'visited') return ['submit_control'];
    return canReview && ['rt_control', 'recontrol', 'report'].includes(state) ? ['validate_report'] : [];
}

export function syncDossierDocumentUpload(form) {
    const operation = form.querySelector('[data-report-operation]');
    const type = form.querySelector('[name="document_type"]:checked')?.value || 'free';
    const report = type === 'report';
    const canReview = form.dataset.canReview === '1';
    const nameField = form.querySelector('[data-document-name]');
    nameField.hidden = type !== 'free';
    nameField.querySelector('input').disabled = type !== 'free';
    const options = Array.from(operation.options);
    options.forEach(option => {
        option.disabled = !!option.value && (report ? reportActions(option.dataset.state, canReview).length === 0
            : type === 'visit' && option.dataset.state !== 'awaiting_visit');
    });
    if (operation.selectedOptions[0]?.disabled) operation.value = '';
    const available = options.filter(option => option.value && !option.disabled);
    if (!operation.value && available.length === 1) operation.value = available[0].value;
    const single = options.filter(option => option.value).length === 1 && available.length === 1;
    const blocked = type !== 'free' && available.length === 0;
    // A sole prestation is inferred on the server too: never hide an invalid required select.
    operation.required = type !== 'free' && !single && !blocked;
    form.querySelector('[data-operation-picker]').hidden = single;
    const summary = form.querySelector('[data-operation-summary]');
    summary.hidden = !single;
    summary.textContent = single ? `Prestation : ${operation.selectedOptions[0].textContent}` : '';
    for (const [selector, visible] of [['[data-operation-fields]', type !== 'free'], ['[data-report-fields]', report], ['[data-visit-fields]', type === 'visit']]) {
        const fields = form.querySelector(selector);
        fields.hidden = !visible;
        fields.disabled = !visible || blocked;
        fields.querySelectorAll('select, input').forEach(input => { input.disabled = !visible || blocked; });
    }
    const state = operation.selectedOptions[0]?.dataset.state;
    const appointment = form.querySelector('[data-visit-appointment]');
    Array.from(appointment.options).forEach(option => { option.disabled = !!option.value && option.dataset.operation !== operation.value; });
    if (appointment.selectedOptions[0]?.disabled) appointment.value = '';
    const candidates = Array.from(appointment.options).filter(option => option.value && !option.disabled);
    if (!appointment.value && candidates.length === 1) appointment.value = candidates[0].value;
    const unavailableVisit = type === 'visit' && operation.value && candidates.length === 0;
    form.querySelector('[data-document-effect]').textContent = blocked
        ? (report ? 'Aucune fiche ne permet ce dépôt avec vos droits actuels. Le rapport est disponible en RDV visité, contrôle RT, recontrôle ou Rapport Genius.'
            : 'Aucune fiche en attente de visite. Choisissez une autre pièce ou vérifiez l’état du dossier.')
        : unavailableVisit ? 'Aucun rendez-vous réalisé pour cette fiche. Vérifiez le rendez-vous avant d’ajouter la visite technique.'
        : type === 'free' ? 'Pièce libre : aucun changement d’état.'
        : type === 'visit' ? 'Ce document confirmera la visite et passera la fiche en RDV visité.'
        : state ? (form.querySelector('[name="audience"]:checked')?.value === 'internal'
            ? 'Rapport privé : la fiche passera en Contrôle RT, quel que soit l’avis.'
            : 'Rapport partagé : la fiche passera en Rapport Genius, quel que soit l’avis.')
        : 'Choisissez la fiche concernée par le rapport.';
    const documentTypes = '.pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx';
    form.querySelector('[type="file"]').accept = report ? '.pdf,application/pdf'
        : type === 'free' ? `${documentTypes},.xls` : documentTypes;
    form.querySelector('[type="submit"]').disabled = Boolean(blocked || unavailableVisit);
    return !blocked && !unavailableVisit;
}

export function initDossierDocuments(root = document, browser = window) {
    root.querySelectorAll('[data-contact-form]').forEach((section) => {
        section.querySelector('[data-contact-select]')?.addEventListener('change', (event) => {
            const option = event.target.selectedOptions[0];
            // Switching to manual entry keeps the entered coordinates, but removes account access.
            if (!option?.value) return;
            let contact;
            try { contact = JSON.parse(option.dataset.contact); } catch { return; }
            section.querySelectorAll('[data-contact-field]').forEach((input) => {
                input.value = typeof contact[input.dataset.contactField] === 'string' ? contact[input.dataset.contactField] : '';
            });
        });
    });

    root.querySelectorAll('[data-document-upload]').forEach((form) => {
        const operation = form.querySelector('[data-report-operation]');
        const update = () => syncDossierDocumentUpload(form);
        const audiences = new Map();
        let currentType = form.querySelector('[name="document_type"]:checked')?.value || 'free';
        form.addEventListener('change', (event) => {
            if (event.target.name === 'document_type') {
                const nextType = event.target.value;
                audiences.set(currentType, form.querySelector('[name="audience"]:checked')?.value);
                const next = audiences.get(nextType) || (nextType === 'report' ? 'shared' : 'client');
                form.querySelectorAll('[name="audience"]').forEach(option => { option.checked = option.value === next; });
                currentType = nextType;
            }
            if (['document_type', 'audience'].includes(event.target.name) || event.target === operation) update();
        });
        form.addEventListener('submit', event => { if (!update()) event.preventDefault(); });
        form.addEventListener('reset', () => browser.setTimeout(() => {
            audiences.clear();
            currentType = form.querySelector('[name="document_type"]:checked')?.value || 'free';
            update();
        }, 0));
        update();
    });

    initDocumentPreview(root, browser);
}

export function documentPreviewKind(response) {
    if (!response.ok || response.redirected || !/^inline(?:;|$)/i.test(response.headers.get('Content-Disposition')?.trim() || '')) return null;
    const mime = response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase();
    if (mime === 'application/pdf') return 'iframe';
    return ['image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes(mime) ? 'img' : null;
}

export function initDocumentPreview(root = document, browser = window, loadPdfPreview = () => import('./document-preview-pdf.js')) {
    const dialog = root.querySelector('[data-document-preview]');
    if (!dialog || typeof dialog.showModal !== 'function' || typeof browser.fetch !== 'function') return;
    const owner = dialog.ownerDocument;
    const content = dialog.querySelector('[data-preview-content]');
    const status = dialog.querySelector('[data-preview-status]');
    const fallback = 'Aperçu indisponible. Ouvrez le document dans un nouvel onglet.';
    let current;
    let opener;
    const reset = () => {
        const previous = current;
        current = null;
        previous?.controller.abort();
        browser.clearTimeout(previous?.timer);
        previous?.media?.removeAttribute('src');
        content.replaceChildren();
        dialog.setAttribute('aria-busy', 'false');
    };
    const fail = (request, message = fallback) => {
        if (current !== request) return;
        reset();
        status.textContent = message;
        status.hidden = false;
    };
    const armTimeout = (request) => {
        browser.clearTimeout(request.timer);
        request.timer = browser.setTimeout(() => fail(request, `Le chargement prend trop de temps. ${fallback}`), 20000);
    };
    const localUrl = (value) => {
        try {
            const url = new URL(value, browser.location.href);
            return ['https:', 'http:'].includes(url.protocol) && url.origin === browser.location.origin && !url.username && !url.password ? url : null;
        } catch { return null; }
    };
    // Overlap one short-lived HEAD with deliberate pointer intent. The browser still
    // authorizes the actual document GET at display time; no body is prefetched.
    let warm, intent;
    const verify = request => browser.fetch(request.url, {
        method: 'HEAD', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: request.controller.signal,
    });
    const discard = () => {
        browser.clearTimeout(intent);
        if (!warm) return;
        browser.clearTimeout(warm.expiry);
        warm.controller.abort();
        warm = null;
    };
    const prepare = link => {
        if (current || browser.navigator?.connection?.saveData || link.dataset.documentPdf !== '1') return;
        const url = localUrl(link.href);
        if (!url || (link.dataset.documentPreviewOnly !== '1' && !localUrl(link.dataset.documentDownload)) || warm?.url === url.href) return;
        discard();
        warm = { url: url.href, controller: new AbortController() };
        warm.verification = verify(warm).catch(() => null);
        warm.expiry = browser.setTimeout(discard, 3000);
    };
    root.querySelectorAll('[data-document-open]').forEach(link => {
        link.addEventListener('pointerenter', event => {
            if (event.pointerType === 'mouse') intent = browser.setTimeout(() => prepare(link), 180);
        });
        link.addEventListener('pointerleave', () => browser.clearTimeout(intent));
        link.addEventListener('pointerdown', event => {
            if (event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) prepare(link);
        });
    });
    root.querySelectorAll('[data-document-open]').forEach((link) => link.addEventListener('click', async (event) => {
        if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const url = localUrl(link.href);
        const previewOnly = link.dataset.documentPreviewOnly === '1';
        const download = !previewOnly && link.dataset.documentDownload && localUrl(link.dataset.documentDownload);
        if (!url || (!previewOnly && !download)) return;
        event.preventDefault();
        reset();
        opener = link;
        const title = link.dataset.documentTitle || 'Aperçu du document';
        dialog.querySelector('[data-preview-title]').textContent = title;
        const downloadLink = dialog.querySelector('[data-preview-download]');
        downloadLink.hidden = previewOnly;
        if (previewOnly) downloadLink.removeAttribute('href');
        else downloadLink.href = download.href;
        dialog.querySelector('[data-preview-external]').href = url.href;
        status.textContent = 'Chargement de l’aperçu…';
        status.hidden = false;
        dialog.setAttribute('aria-busy', 'true');
        if (!dialog.open) dialog.showModal();
        const request = warm?.url === url.href ? warm : { controller: new AbortController(), url: url.href };
        if (request === warm) {
            browser.clearTimeout(warm.expiry);
            warm = null;
        }
        discard();
        current = request;
        armTimeout(request);
        try {
            // Validate access and sniffed MIME without buffering the file or automatically downloading attachments.
            const verification = request.verification || verify(request);
            const useCanvas = browser.navigator?.pdfViewerEnabled === false || /Android|iPhone|iPad|iPod/i.test(browser.navigator?.userAgent || '');
            // A hint may start the public viewer module, never the protected file request.
            const pdfModule = useCanvas && link.dataset.documentPdf === '1' ? loadPdfPreview().catch(() => null) : null;
            const response = await verification;
            if (!response) { fail(request); return; }
            if (current !== request) return;
            const kind = documentPreviewKind(response);
            if (!kind) {
                fail(request);
                return;
            }
            if (kind === 'iframe' && useCanvas) {
                const renderer = await (pdfModule ?? loadPdfPreview());
                if (current !== request) return;
                if (!renderer) { fail(request); return; }
                const bytes = Number(response.headers.get('Content-Length'));
                const singleTransfer = bytes > 0 && bytes <= 8 * 1024 * 1024;
                await renderer.renderPdfPreview(url.href, title, content, request.controller.signal, singleTransfer);
                if (current !== request) return;
                browser.clearTimeout(request.timer);
                status.hidden = true;
                dialog.setAttribute('aria-busy', 'false');
                return;
            }
            const media = owner.createElement(kind);
            request.media = media;
            media.referrerPolicy = 'no-referrer';
            if (kind === 'img') media.alt = title;
            else media.title = title;
            media.addEventListener('load', () => {
                if (current !== request) return;
                browser.clearTimeout(request.timer);
                status.hidden = true;
                dialog.setAttribute('aria-busy', 'false');
            });
            media.addEventListener('error', () => fail(request));
            armTimeout(request);
            media.src = url.href;
            content.replaceChildren(media);
        } catch {
            fail(request);
        }
    }));
    dialog.querySelector('[data-preview-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', () => {
        reset();
        opener?.focus({ preventScroll: true });
    });
    owner.addEventListener('securitypolicyviolation', (event) => {
        if (current && event.disposition === 'enforce' && ['frame-src', 'img-src', 'object-src'].includes(event.effectiveDirective)
            && [current.url, browser.location.origin].includes(event.blockedURI)) fail(current);
    });
    browser.addEventListener('pagehide', () => { discard(); reset(); });
}
