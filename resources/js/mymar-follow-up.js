import { formatAppointmentDateTime } from './appointment-date-time.js';
import { readApiJson } from './api-response.js';

export function mymarFollowUp(panel, browser) {
    if (!panel.dataset.followUpUrl) return null;
    const owner = panel.ownerDocument;
    let active;
    return (item, address, actions, opener) => {
        const endpoint = new URL(panel.dataset.followUpUrl.replace('__DOSSIER__', String(item.dossier_id)), browser.location.href);
        if (endpoint.origin !== browser.location.origin || endpoint.username || endpoint.password || endpoint.search || endpoint.hash) return;
        active?.close();
        const node = (tag, text = '', className = '') => {
            const element = owner.createElement(tag); element.textContent = text; element.className = className; return element;
        };
        const button = (text, run, className = 'gc-btn-secondary') => {
            const element = node('button', text, className); element.type = 'button'; element.addEventListener('click', run); return element;
        };
        const dialog = node('dialog', '', 'gc-dossier-dialog');
        active = dialog;
        const heading = node('h2', 'Dossier MAR · Après travaux');
        heading.id = 'mymar-follow-up-title';
        dialog.setAttribute('aria-labelledby', heading.id);
        const header = node('header');
        const close = button('Fermer', () => dialog.close());
        header.append(heading, close);
        const body = node('div', '', 'gc-dossier-dialog-body space-y-4');
        const status = node('p', '', 'text-sm');
        status.setAttribute('role', 'status');
        const identity = node('dl', '', 'space-y-2');
        const fullName = `${item.last_name} ${item.first_name}`.trim();
        for (const [label, value] of [['Nom et prénom', fullName], ['Société', item.company_name], ['Adresse', address], ['Téléphone', item.phone]]) {
            const entry = node('div', '', 'flex flex-wrap items-center justify-between gap-2');
            const terms = node('div');
            terms.append(node('dt', label, 'text-xs text-slate-600'), node('dd', value || 'Non renseigné', 'font-semibold break-words'));
            entry.append(terms);
            if (value) {
                const copy = button('Copier', async () => {
                    try {
                        if (!browser.navigator?.clipboard) throw new Error();
                        await browser.navigator.clipboard.writeText(value);
                        status.textContent = `${label} copié.`;
                    } catch { status.textContent = 'Copie impossible dans ce navigateur.'; }
                });
                copy.setAttribute('aria-label', `Copier : ${label}`); entry.append(copy);
            }
            identity.append(entry);
        }
        body.append(identity);
        if (actions) {
            const controls = node('div', '', 'flex flex-wrap gap-2');
            const quick = button('Placer rapidement', () => {}, 'gc-btn-primary');
            quick.dataset.mymarQuickId = String(item.dossier_id);
            controls.append(quick, button('Choisir sur le planning', () => { dialog.close(); actions.choose(item); }),
                button('Problème RDV', () => { dialog.close(); actions.problem(item); }, 'gc-btn-warning'));
            body.append(controls);
        }
        const history = node('ul', '', 'space-y-2');
        const form = node('form', '', 'grid gap-2');
        const label = node('label', 'Commentaire interne', 'gc-label');
        const input = node('textarea', '', 'gc-input'); input.rows = 3; input.minLength = 2; input.maxLength = 2000; input.required = true;
        label.append(input);
        const save = node('button', 'Enregistrer la note', 'gc-btn-secondary'); save.type = 'submit';
        form.append(label, node('p', 'Exemple : NRP, rappeler demain. La note reste dans TechCalendar et ne change pas le statut MYMAR.', 'text-xs text-slate-600'), save);
        body.append(node('h3', 'Suivi interne', 'font-semibold'), history, form, status);
        dialog.append(header, body); owner.body.append(dialog);
        const controller = new browser.AbortController();
        dialog.addEventListener('close', () => {
            controller.abort(); dialog.remove(); if (active === dialog) active = null;
            opener?.focus();
        }, { once: true });
        const request = async (method, data) => {
            const response = await browser.fetch(endpoint.href, { method, credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.csrf },
                ...(data ? { body: JSON.stringify(data) } : {}) });
            const value = await readApiJson(response);
            if (!response.ok) throw new Error(Object.values(value.errors || {}).flat()[0] || value.message || 'Suivi MAR indisponible.');
            return value;
        };
        const refresh = async () => {
            const { notes } = await request('GET');
            history.replaceChildren(...(notes?.length ? notes.map(note => {
                const item = node('li', '', 'rounded-xl border p-3');
                item.append(node('p', [note.author, formatAppointmentDateTime(note.created_at, { dateStyle: 'short', timeStyle: 'short' })].filter(Boolean).join(' · '), 'text-xs text-slate-600'),
                    node('p', note.body, 'whitespace-pre-wrap break-words text-sm'));
                return item;
            }) : [node('li', 'Aucun commentaire.', 'text-sm text-slate-600')]));
        };
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (save.disabled || !form.reportValidity()) return;
            save.disabled = true;
            try {
                const result = await request('POST', { body: input.value.trim() });
                input.value = '';
                status.textContent = result.message;
                await refresh();
            } catch (error) { if (!controller.signal.aborted) status.textContent = error.message; }
            finally { save.disabled = false; }
        });
        dialog.showModal();
        void refresh().catch(error => { if (!controller.signal.aborted) status.textContent = error.message; });
    };
}
