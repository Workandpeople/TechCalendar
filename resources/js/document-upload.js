const unconfirmed = 'Enregistrement non confirmé. Vérifiez les documents du dossier avant de renvoyer le fichier.';
const number = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });

function uploadError(status, data) {
    if (status === 401 || status === 419) return 'Session expirée. Reconnectez-vous avant de réessayer.';
    if (status === 403) return 'Vous n’avez pas le droit de déposer ce document.';
    if (status === 413) return 'Le fichier est trop volumineux (1 Go maximum).';
    if (status === 429) return 'Trop de demandes. Patientez une minute avant de réessayer.';
    if (status === 422) {
        const { document: fileErrors, ...otherErrors } = data?.errors ?? {};
        const message = [fileErrors, ...Object.values(otherErrors)].flat()
            .find(value => typeof value === 'string' && value.trim() && !value.startsWith('validation.'));
        return message ?? 'Vérifiez les champs et le format du document.';
    }
    return unconfirmed;
}

function showProgress(meter, file, position, stopSending) {
    const stage = meter.querySelector('[data-upload-stage]');
    const percent = meter.querySelector('[data-upload-percent]');
    const bar = meter.querySelector('progress');
    const stop = meter.querySelector('[data-upload-stop]');
    const prefix = position ? `Fichier ${position} · ` : '';
    meter.querySelector('[data-upload-filename]').textContent = file.name;
    meter.querySelector('[data-upload-size]').textContent = file.size < 1024 ** 2
        ? `${number.format(file.size / 1024)} Ko` : `${number.format(file.size / 1024 ** 2)} Mo`;
    meter.dataset.phase = 'sending';
    stage.textContent = prefix + 'Envoi en cours…';
    percent.textContent = '';
    bar.removeAttribute('value');
    stop.hidden = false;
    stop.onclick = stopSending;
    meter.hidden = false;
    meter.focus({ preventScroll: true });
    meter.scrollIntoView({ block: 'nearest' });

    return {
        update(event) {
            if (!event.lengthComputable || event.total <= 0) return;
            bar.value = Math.floor(event.loaded * 100 / event.total);
            percent.textContent = `${bar.value} %`;
        },
        saving() {
            stop.hidden = true;
            stop.onclick = null;
            meter.dataset.phase = 'saving';
            stage.textContent = prefix + 'Enregistrement en cours…';
            bar.value = 100;
            percent.textContent = '';
        },
        saved() {
            meter.dataset.phase = 'saved';
            stage.textContent = prefix + 'Document enregistré';
            bar.value = 100;
            percent.textContent = '100 %';
        },
    };
}

export function uploadDocument({ url, data, meter, position }, browser = window) {
    return new Promise((resolve, reject) => {
        const target = new URL(url, browser.location.href);
        if (target.origin !== browser.location.origin) throw new Error('Adresse de dépôt invalide.');
        const request = new browser.XMLHttpRequest();
        const progress = showProgress(meter, data.get('document'), position, () => request.abort());
        request.upload.onprogress = progress.update;
        // The last byte sent does not mean Laravel accepted the document.
        request.upload.onload = progress.saving;
        request.onload = () => {
            if (request.status !== 201 || !request.response) {
                reject(new Error(uploadError(request.status, request.response)));
                return;
            }
            progress.saved();
            resolve(request.response);
        };
        request.onerror = request.ontimeout = () => reject(new Error(unconfirmed));
        request.onabort = () => reject(new Error('Envoi interrompu. Vérifiez le dossier avant de réessayer.'));
        request.open('POST', target.href);
        request.timeout = 3_900_000; // Match the server timeout, including large uploads.
        request.responseType = 'json';
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.send(data);
    }).finally(() => { meter.querySelector('[data-upload-stop]').onclick = null; });
}

export async function uploadLotDocuments(context, appointment, fixedName, csrfToken, browser = window) {
    const meter = context.form.querySelector('[data-upload-meter]');
    const files = context.stagedFiles;
    let snapshot = appointment;
    for (let index = context.uploadedCount; index < files.length; index++) {
        const file = files[index];
        const field = name => context.uploadList.querySelector(`[data-staged-document-${name}="${index}"]`);
        const data = new browser.FormData();
        data.append('_token', csrfToken);
        data.append('document', file);
        const intermediate = index < files.length - 1;
        if (intermediate) data.append('batch_intermediate', '1');
        data.append('name', fixedName || field('name')?.value || file.name);
        const audience = field('audience');
        if (audience) data.append('audience', audience.value);
        else data.append('is_private', field('private')?.checked ? '1' : '0');

        const result = await uploadDocument({
            url: appointment.documents_upload_url, data, meter,
            position: files.length > 1 ? `${index + 1}/${files.length}` : null,
        }, browser);
        if (result.appointment?.id === appointment.id) {
            snapshot = result.appointment;
        } else if (intermediate && result.lot_appointment_id === appointment.id && result.document?.id) {
            const documents = [result.document, ...(snapshot.documents || [])];
            snapshot = { ...snapshot, documents, documents_count: documents.length };
        } else {
            throw new Error(unconfirmed);
        }
        // A retry resumes at the first unconfirmed file, preserving names and sharing choices.
        context.uploadedCount = index + 1;
        context.uploadList.children[index].hidden = true;
        context.onAppointmentUpdated(snapshot);
    }
}

function refreshDossier(browser, url) {
    if (!url) throw new Error(unconfirmed);
    const target = new URL(url, browser.location.href);
    if (target.origin !== browser.location.origin) throw new Error(unconfirmed);
    if (target.pathname !== browser.location.pathname) {
        browser.location.assign(target.href);
        return;
    }
    // Navigating to the same dossier with only a new fragment would skip the GET.
    browser.history.replaceState(browser.history.state, '', target.href);
    browser.location.reload();
}

export function initDocumentUploads(root = document, browser = window) {
    if (!browser.XMLHttpRequest || !browser.FormData) return;
    root.querySelectorAll('[data-dossier-dialog] [data-upload-meter]').forEach(meter => {
        const form = meter.closest('form');
        const dialog = form.closest('dialog');
        const error = form.querySelector('[data-upload-error]');
        const input = form.querySelector('input[type="file"]');
        const submit = form.querySelector('[type="submit"]');
        const close = dialog.querySelector('header [data-dialog-close]');
        function setBusy(busy) {
            form.toggleAttribute('data-upload-busy', busy);
            for (const field of form.children) {
                if (!field.contains(meter)) field.inert = busy;
            }
            submit.disabled = close.disabled = busy;
            if (!busy) meter.hidden = true;
        }

        dialog.addEventListener('cancel', event => {
            if (form.hasAttribute('data-upload-busy')) event.preventDefault();
        });
        form.addEventListener('submit', async event => {
            if (event.defaultPrevented || !input.files.length) return;
            event.preventDefault();
            if (form.hasAttribute('data-upload-busy')) return;
            const data = new browser.FormData(form);
            error.hidden = true;
            setBusy(true);
            try {
                const result = await uploadDocument({ url: form.action, data, meter }, browser);
                refreshDossier(browser, result.url);
            } catch (failure) {
                setBusy(false);
                error.textContent = failure.message;
                error.hidden = false;
                submit.focus({ preventScroll: true });
            }
        });
    });
}
