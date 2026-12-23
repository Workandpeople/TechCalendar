import { formatAppointmentDateTime } from './appointment-date-time.js';

const terminalStates = new Set(['confirmed', 'rejected']);

export function validateActionResult(value, id) {
    if (!value || value.request_id !== id || !['queued', 'dispatching', 'uncertain', 'confirmed', 'rejected'].includes(value.state)
        || value.confirmed !== (value.state === 'confirmed') || value.terminal !== terminalStates.has(value.state)
        || typeof value.message !== 'string') throw new Error('Réponse MAR non vérifiable.');
    return value;
}

export function initMymarActions(root = document, browser = window) {
    const panel = root.querySelector('[data-mymar-pending]') || root.querySelector('[data-mymar-actions]');
    if (!panel || !browser.crypto?.randomUUID || typeof browser.fetch !== 'function') return null;
    const urls = {};
    try {
        for (const [key, attribute] of [['place', 'placeUrl'], ['problem', 'problemUrl'], ['status', 'statusUrl']]) {
            const url = new URL(panel.dataset[attribute], browser.location.origin);
            if (url.origin !== browser.location.origin || url.search || url.hash || url.username || url.password) return null;
            urls[key] = url.href;
        }
        for (const [key, attribute] of [['reschedule', 'rescheduleUrl'], ['scheduled', 'scheduledUrl'], ['quick', 'quickUrl'], ['mail', 'mailUrl']]) {
            if (!panel.dataset[attribute]) continue;
            const url = new URL(panel.dataset[attribute], browser.location.origin);
            if (url.origin !== browser.location.origin || url.search || url.hash || url.username || url.password) return null;
            urls[key] = url.href;
        }
    } catch { return null; }
    const ownerDocument = panel.ownerDocument;
    const storageKey = `cofrac.mar.confirmations.${panel.dataset.userId}`;
    let records = {};
    try {
        const stored = JSON.parse(browser.sessionStorage.getItem(storageKey) || '{}');
        if (stored && typeof stored === 'object') for (const [key, row] of Object.entries(stored).slice(0, 100)) {
            if (/^[0-9]+$/.test(key) && /^[a-f0-9-]{36}$/.test(row?.id || '')) records[key] = { id: row.id, action: row.action };
        }
    } catch { /* Server-side unique keys still prevent duplicate active commands. */ }
    const resumeButtons = root.querySelectorAll ? [...root.querySelectorAll('[data-mymar-resume]')]
        : [panel.querySelector('[data-mymar-resume]')].filter(Boolean);
    const save = () => {
        try { browser.sessionStorage.setItem(storageKey, JSON.stringify(records)); } catch {}
        for (const button of resumeButtons) button.style.display = Object.keys(records).length ? '' : 'none';
    };
    const node = (tag, text = '', className = '') => { const element = ownerDocument.createElement(tag); element.textContent = text; element.className = className; return element; };
    const button = text => { const value = node('button', text, 'gc-btn-secondary'); value.type = 'button'; return value; };
    let dialog = null;
    const open = title => {
        dialog?.close(); dialog?.remove();
        dialog = node('dialog', '', 'gc-mymar-action-dialog');
        const header = node('header', '', 'flex items-center justify-between gap-3');
        header.append(node('h2', title, 'font-semibold text-lg'));
        const close = button('Fermer'); close.addEventListener('click', () => dialog.close()); header.append(close);
        dialog.append(header); ownerDocument.body.append(dialog); dialog.showModal();
        return dialog;
    };
    const changed = confirmed => {
        panel.dispatchEvent(new browser.Event('cofrac:mymar:changed'));
        if (confirmed) root.dispatchEvent?.(new browser.Event('cofrac:mymar:updated'));
    };
    const request = async (url, method, data = null, timeout = 15000) => {
        const controller = new browser.AbortController();
        const timer = browser.setTimeout(() => controller.abort(), timeout);
        try {
            const response = await browser.fetch(url, { method, credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.csrf },
                ...(data ? { body: JSON.stringify(data) } : {}) });
            if (response.redirected || !/^application\/json(?:;|$)/i.test(response.headers.get('Content-Type') || '')) throw new Error('Confirmation MAR non reçue.');
            const result = await response.json();
            if (!response.ok) {
                const error = new Error(Object.values(result.errors || {})[0]?.[0] || result.message || 'Confirmation MAR indisponible.');
                error.definitelyNotQueued = [403, 409, 419, 422, 429].includes(response.status);
                throw error;
            }
            return result;
        } finally { browser.clearTimeout(timer); }
    };
    const canOfferMail = (dossierId, record, result) => {
        const rdv = result?.source_result;
        return urls.mail && urls.scheduled && result?.confirmed && ['place', 'reschedule'].includes(record.action)
            && result.action === record.action && String(result.dossier_id) === dossierId
            && Number.isSafeInteger(rdv?.rdv_id) && rdv.rdv_id > 0 && Number.isFinite(Date.parse(rdv.starts_at));
    };
    const track = (dossierId, record, initial = null) => {
        const view = open('Confirmation MYMAR');
        const message = node('p', initial?.message || 'Le résultat n’a pas encore été confirmé. Ne renvoyez pas cette demande.', 'mt-4');
        message.setAttribute('role', 'status');
        view.append(message, node('p', `Référence : ${record.id}`, 'text-sm mt-3 break-all'));
        const verify = button('Vérifier la confirmation'); verify.classList.add('mt-4'); view.append(verify);
        verify.hidden = initial?.terminal === true;
        const offerMail = result => {
            if (!view.open || !canOfferMail(dossierId, record, result)) return;
            const mail = button('Envoyer le mail de confirmation après travaux');
            mail.classList.add('gc-btn-primary', 'mt-4');
            mail.addEventListener('click', () => actions.confirmByMail(result.source_result.rdv_id, result));
            view.append(mail);
        };
        offerMail(initial);
        verify.addEventListener('click', async () => {
            if (verify.disabled || verify.hidden) return;
            verify.disabled = true;
            try {
                const result = validateActionResult(await request(urls.status.replace('__REQUEST__', record.id), 'GET'), record.id);
                message.textContent = result.message;
                if (result.terminal) {
                    if (records[dossierId]?.id === record.id) delete records[dossierId];
                    save(); verify.hidden = true; changed(result.confirmed);
                    offerMail(result);
                }
            } catch (error) { message.textContent = `${error.message} Conservez cette référence et ne créez pas une deuxième demande.`; }
            finally { verify.disabled = false; }
        });
    };
    const submit = async (action, payload) => {
        const key = String(payload.dossier_id);
        if (records[key]) { track(key, records[key]); return null; }
        const record = { id: browser.crypto.randomUUID(), action };
        records[key] = record; save();
        try {
            const result = validateActionResult(await request(urls[action], 'POST', { ...payload, request_id: record.id }, 30000), record.id);
            if (result.terminal) { delete records[key]; save(); changed(result.confirmed); }
            if (!result.confirmed || action === 'reschedule' || canOfferMail(key, record, result)) track(key, record, result);
            return result;
        } catch (error) {
            if (error.definitelyNotQueued) { delete records[key]; save(); throw error; }
            track(key, record);
            return null;
        }
    };
    const actions = {
        choose(item) {
            if (records[item.dossier_id]) { track(item.dossier_id, records[item.dossier_id]); return; }
            if (!Number.isSafeInteger(item.dossier_id) || item.dossier_id < 1) return;
            browser.dispatchEvent(new browser.CustomEvent('cofrac:mymar:select', { detail: { dossier_id: item.dossier_id } }));
        },
        problem(item) {
            if (records[item.dossier_id]) { track(item.dossier_id, records[item.dossier_id]); return; }
            const view = open('Signaler un problème RDV MAR');
            const form = node('form', '', 'mt-4 grid gap-4');
            const input = (tag, title, type = null) => { const label = node('label', title); const field = node(tag, '', 'gc-input mt-2'); if (type) field.type = type; label.append(field); form.append(label); return field; };
            const reason = input('input', 'Motif (facultatif)'); reason.maxLength = 100;
            const comment = input('textarea', 'Commentaire'); comment.required = true; comment.minLength = 3; comment.maxLength = 255;
            const recall = input('input', 'Date de rappel (facultative)', 'datetime-local');
            const status = node('p'); status.setAttribute('role', 'status'); form.append(status);
            const send = button('Enregistrer dans MYMAR'); send.type = 'submit'; send.classList.add('gc-btn-primary'); form.append(send);
            view.append(form);
            form.addEventListener('submit', async event => {
                event.preventDefault(); if (send.disabled || !form.reportValidity()) return;
                send.disabled = true;
                try {
                    const result = await submit('problem', { dossier_id: item.dossier_id, expected_revision: item.expected_revision,
                        comment: comment.value.trim(), reason: reason.value.trim() || null,
                        recall_at: recall.value ? browser.TechCalendarDateTime.serializeAppointmentInput(recall.value) : null });
                    if (result?.confirmed) { view.close(); const success = open('Problème enregistré'); success.append(node('p', result.message, 'mt-4')); }
                } catch (error) { status.textContent = error.message; }
                finally { send.disabled = false; }
            });
        },
        place: payload => submit('place', payload),
        quick: id => {
            if (!urls.quick) throw new Error('Le placement rapide MAR n’est pas disponible. Actualisez la page.');
            return request(urls.quick.replace('__DOSSIER__', String(id)), 'GET');
        },
        async confirmByMail(id, receipt = null) {
            if (!urls.mail || !urls.scheduled || !Number.isSafeInteger(id) || id < 1) return;
            const view = open('Envoyer la confirmation MAR');
            const feedback = node('p', 'Vérification du rendez-vous dans MYMAR…', 'mt-4');
            feedback.setAttribute('role', 'status');
            view.append(feedback);
            try {
                const source = await request(urls.scheduled.replace('__RDV__', String(id)), 'GET');
                if (!view.open) return;
                if (source.rdv_id !== id || !source.expected_revision || (receipt && (
                    String(source.dossier_id) !== String(receipt.dossier_id)
                    || Date.parse(source.starts_at) !== Date.parse(receipt.source_result.starts_at)
                ))) {
                    feedback.textContent = 'Le rendez-vous a changé. Rouvrez-le depuis le planning avant de confirmer l’envoi.';
                    return;
                }
                if (!source.email) {
                    feedback.textContent = 'Aucune adresse bénéficiaire valide n’est disponible pour ce rendez-vous dans MYMAR.';
                    return;
                }
                feedback.textContent = '';
                const recipient = node('p', `À : ${source.email}`, 'mt-4 font-semibold break-words');
                const submit = button('Confirmer l’envoi');
                submit.classList.add('gc-btn-primary', 'mt-4');
                const slot = formatAppointmentDateTime(source.starts_at, { dateStyle: 'long', timeStyle: 'short' });
                view.append(recipient, node('p', [source.customer, slot].filter(Boolean).join(' · '), 'mt-2 text-sm'), submit);
                submit.addEventListener('click', async () => {
                    if (submit.disabled || submit.hidden || !view.open) return;
                    submit.disabled = true;
                    try {
                        const result = await request(urls.mail.replace('__RDV__', String(id)), 'POST', { expected_revision: source.expected_revision });
                        feedback.textContent = result.message;
                        submit.hidden = !['queued', 'sending'].includes(result.state);
                        submit.textContent = 'Vérifier le suivi';
                    } catch (error) {
                        feedback.textContent = error.message;
                    } finally { submit.disabled = false; }
                });
            } catch (error) { feedback.textContent = error.message; }
        },
        reschedule: payload => {
            if (!urls.reschedule) throw new Error('Le replacement MAR n’est pas disponible. Actualisez la page.');
            return submit('reschedule', payload);
        },
        scheduled: id => {
            if (!urls.scheduled || !Number.isSafeInteger(id) || id < 1) throw new Error('Rendez-vous MAR invalide.');
            return request(urls.scheduled.replace('__RDV__', String(id)), 'GET');
        },
        resume() { const entry = Object.entries(records)[0]; if (entry) track(...entry); },
    };
    for (const button of resumeButtons) button.addEventListener('click', () => actions.resume());
    save();
    return actions;
}
