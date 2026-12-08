import { readApiJson } from './api-response.js';
import { formatAppointmentInput } from './appointment-date-time.js';

export const lotEditFields = [
    ['internal_reference', 'Référence interne', 255], ['company_name', 'Raison sociale bénéficiaire', 190],
    ['customer_last_name', 'Nom du bénéficiaire', 120], ['customer_first_name', 'Prénom du bénéficiaire', 120],
    ['customer_phone', 'Téléphone', 255], ['customer_email', 'Email', 255, 'email'],
    ['address', 'Adresse d’inspection', 255], ['postal_code', 'Code postal', 20], ['city', 'Ville', 120],
    ['site_name', 'Nom du site', 190], ['installer_name', 'Installateur', 190], ['installer_siren', 'SIREN', 9],
    ['beneficiary_address', 'Adresse du siège', 500], ['beneficiary_postal_code', 'Code postal du siège', 20], ['beneficiary_city', 'Ville du siège', 120],
];

export function lotFollowUpPayload(context, fields) {
    return { row_version: context.row_version, version: context.version, status: fields.status.value || null,
        comment: fields.comment.value.trim() || null, recall_date: fields.recall_date.value || null, recall_time: fields.recall_time.value || null };
}

export function createLotWorkspace(root = document, browser = window) {
    const panels = new Map();
    const element = (tag, text = '', classes = '') => {
        const node = root.createElement(tag); node.textContent = text; node.className = classes; return node;
    };
    const localUrl = value => {
        const url = new URL(value, browser.location.href);
        if (url.origin !== browser.location.origin) throw new Error('Lien externe refusé.');
        return url.href;
    };
    const request = async (url, payload, method = 'POST', signal) => {
        const controller = new AbortController();
        const abort = () => controller.abort(); signal?.addEventListener('abort', abort, { once: true });
        if (signal?.aborted) abort();
        const timeout = browser.setTimeout(abort, 45000);
        try {
        const response = await browser.fetch(localUrl(url), { method: payload ? method : 'GET', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
            headers: { Accept: 'application/json', ...(payload ? { 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': root.querySelector('meta[name="csrf-token"]')?.content || '' } : {}) },
            ...(payload ? { body: JSON.stringify(payload) } : {}) });
        const data = await readApiJson(response);
        if (!response.ok) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Enregistrement impossible.');
        return data;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('Réponse interrompue. Rouvrez le détail pour vérifier le résultat avant de réessayer.');
            throw error;
        } finally { browser.clearTimeout(timeout); signal?.removeEventListener('abort', abort); }
    };
    const button = (text, action, classes = 'gc-btn-soft') => {
        const node = element('button', text, classes); node.type = 'button'; node.addEventListener('click', action); return node;
    };
    const link = (text, url) => { const node = element('a', text, 'gc-btn-soft'); node.href = localUrl(url); return node; };
    const when = date => new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Europe/Paris' }).format(new Date(date));
    let editor;
    let editing = false;

    function edit(row) {
        if (editing) return;
        editor?.remove();
        editor = element('dialog', '', 'gc-dossier-dialog'); editor.setAttribute('aria-labelledby', 'lot-row-edit-title');
        const heading = element('header');
        const title = element('h2', 'Modifier les informations du RDV'); title.id = 'lot-row-edit-title';
        const close = button('Fermer', () => { if (!editing) editor.close(); }); heading.append(title, close);
        const body = element('div', '', 'gc-dossier-dialog-body');
        body.append(element('p', 'Les dates et techniciens se modifient avec « Replacer rapidement ». Les preuves et horaires existants sont conservés.', 'mb-4 text-sm text-slate-600'));
        const feedback = element('p', '', 'mb-3 text-sm'); feedback.setAttribute('role', 'status');
        const form = element('form');
        const fields = element('fieldset', '', 'grid grid-cols-1 gap-3 md:grid-cols-2');
        let editContext = null;
        for (const [name, label, max, type = 'text'] of lotEditFields) {
            const wrapper = element('label', label, 'gc-label');
            const input = element('input', '', 'gc-input mt-1'); input.name = name; input.type = type; input.maxLength = max;
            input.value = row[name] || ''; wrapper.append(input); fields.append(wrapper);
        }
        const save = element('button', 'Enregistrer', 'gc-btn-primary mt-4'); save.type = 'submit';
        form.append(fields, feedback, save); body.append(form); editor.append(heading, body); root.body.append(editor);
        editor.addEventListener('cancel', event => { if (editing) event.preventDefault(); });
        form.addEventListener('submit', async event => {
            event.preventDefault(); if (editing || !form.reportValidity()) return;
            const payload = Object.fromEntries(new FormData(form));
            if (editContext) { payload.edit_version = editContext.edit_version; payload.dossier_version = editContext.version; }
            editing = true; fields.disabled = true; save.disabled = true; close.disabled = true; feedback.textContent = 'Enregistrement…';
            try {
                const data = await request(row.update_url, payload, 'PATCH');
                root.dispatchEvent(new browser.CustomEvent('techcalendar:lot-row-updated', { detail: data.appointment }));
                editor.close();
            } catch (error) { feedback.textContent = error.message; }
            finally { editing = false; fields.disabled = false; save.disabled = false; close.disabled = false; }
        });
        editor.showModal();
        if (row.follow_up_url) {
            const current = editor; fields.disabled = true; save.disabled = true; feedback.textContent = 'Chargement des informations à jour…';
            request(row.follow_up_url).then(context => {
                if (editor !== current || !current.open) return;
                editContext = context;
                for (const [name] of lotEditFields) form.elements[name].value = context.edit_values[name] || '';
                fields.disabled = context.read_only; save.disabled = context.read_only; feedback.textContent = context.read_only ? 'Lecture seule.' : '';
            }).catch(error => { if (editor === current && current.open) feedback.textContent = error.message; });
        }
    }

    async function load(state) {
        state.loading?.abort(); state.loading = new AbortController(); const generation = ++state.generation;
        state.feedback.textContent = 'Chargement du suivi…'; state.fields.disabled = true;
        const timeout = browser.setTimeout(() => state.loading.abort(), 20000);
        try {
            const context = await request(state.row.follow_up_url, null, 'GET', state.loading.signal);
            if (generation !== state.generation) return;
            state.context = context; renderContext(state); state.feedback.textContent = '';
        } catch (error) {
            if (generation === state.generation) state.feedback.textContent = error.name === 'AbortError' ? 'Chargement interrompu. Rouvrez le détail pour réessayer.' : error.message;
        } finally { browser.clearTimeout(timeout); if (generation === state.generation) state.fields.disabled = !state.context || state.context.read_only; }
    }

    function renderContext(state) {
        const { context, actions, history, form } = state;
        actions.replaceChildren(); history.replaceChildren();
        if (context.dossier_url) actions.append(link('Ouvrir la fiche CRM', context.dossier_url));
        if (context.prepare_url) {
            const prepare = button('Créer la fiche CRM', async () => {
                prepare.disabled = true;
                state.feedback.textContent = 'Création de la fiche…';
                try {
                    await request(context.prepare_url, {});
                    if (panels.get(state.container) === state) await load(state);
                } catch (error) {
                    state.feedback.textContent = error.message;
                    prepare.disabled = false;
                }
            }, 'gc-btn-primary');
            actions.append(prepare);
        }
        if (context.reschedule_url) {
            const quick = button('Replacer rapidement', () => {}, 'gc-btn-primary');
            quick.dataset.quickRescheduleUrl = localUrl(context.reschedule_url); actions.append(quick);
        }
        if (context.planning_url) actions.append(link('Replanifier avec le planning', context.planning_url));
        if (context.message) history.append(element('p', context.message, 'text-sm text-slate-600'));
        const selected = form.elements.status.value;
        form.elements.status.replaceChildren();
        const unchanged = element('option', 'Conserver le statut actuel'); unchanged.value = ''; form.elements.status.append(unchanged);
        for (const [key, label] of Object.entries(context.status_options || {})) {
            const option = element('option', label); option.value = key; form.elements.status.append(option);
        }
        form.elements.status.value = selected;
        form.elements.status.disabled = !Object.keys(context.status_options || {}).length;
        if (context.status) actions.append(element('p', `Statut CRM : ${context.status_options[context.status] || context.status}`, 'w-full text-sm font-semibold'));
        for (const activity of context.activities || []) {
            const item = element('article', '', 'rounded-xl border border-slate-200 bg-slate-50 p-3');
            item.append(element('p', `${activity.author} · ${when(activity.created_at)}`, 'text-xs font-semibold text-slate-600'));
            const body = element('p', '', 'mt-1 whitespace-pre-wrap break-words text-sm');
            body.textContent = browser.TechCalendarComments?.text(activity.body) ?? activity.body; item.append(body);
            if (activity.recall_at) item.append(element('p', `Rappel prévu : ${when(activity.recall_at)}`, 'mt-2 text-sm font-semibold text-amber-800'));
            history.append(item);
        }
    }

    function open(container, row) {
        if (!container || !row.follow_up_url) return;
        const previous = panels.get(container); previous?.loading?.abort();
        if (previous) previous.generation++;
        container.replaceChildren();
        container.append(element('h3', 'Suivi, commentaires et statut', 'gc-workspace-section-title'));
        const actions = element('div', '', 'my-3 flex flex-wrap gap-2');
        const form = element('form', '', 'space-y-3');
        const fields = element('fieldset', '', 'space-y-3');
        for (const [name, label, type] of [['status', 'État du dossier', 'select'], ['comment', 'Commentaire de suivi / client NRP', 'textarea'],
            ['recall_date', 'Date de rappel', 'date'], ['recall_time', 'Heure de rappel (Paris)', 'time']]) {
            const wrapper = element('div');
            wrapper.hidden = Boolean(row.notes_only && name !== 'comment');
            const caption = element('label', label, 'gc-label block');
            const input = element(type === 'select' || type === 'textarea' ? type : 'input', '', 'gc-input mt-1');
            input.id = `${container.id}-${name}`; caption.htmlFor = input.id;
            input.name = name; if (type === 'date' || type === 'time') input.type = type;
            if (type === 'date') input.min = formatAppointmentInput(new Date()).slice(0, 10);
            if (type === 'textarea') { input.maxLength = 2000; input.rows = 3; }
            wrapper.append(caption, input); fields.append(wrapper);
        }
        fields.append(element('p', row.notes_only ? 'Le commentaire reste interne. Il sera repris dans la fiche CRM au placement.'
            : 'Pour un retour automatique en prise de RDV à l’échéance, choisissez « Problème rendez-vous » et renseignez le rappel. Les commentaires restent internes.', 'text-xs text-slate-600'));
        const save = element('button', 'Enregistrer le suivi', 'gc-btn-primary w-full justify-center'); save.type = 'submit'; fields.append(save);
        const feedback = element('p', '', 'text-sm'); feedback.setAttribute('role', 'status');
        const history = element('div', '', 'mt-4 space-y-2');
        form.append(fields); container.append(actions, form, feedback, history);
        const state = { row, form, fields, feedback, history, actions, container, context: null, generation: 0, saving: false };
        panels.set(container, state);
        form.addEventListener('submit', async event => {
            event.preventDefault(); if (!state.context || state.saving || !form.reportValidity()) return;
            const payload = lotFollowUpPayload(state.context, form.elements);
            if (!payload.comment && !payload.status) { feedback.textContent = 'Renseignez un commentaire ou choisissez un nouvel état.'; return; }
            state.saving = true; fields.disabled = true; feedback.textContent = 'Enregistrement…';
            try {
                const context = await request(row.follow_up_url, row.notes_only ? { row_version: payload.row_version, comment: payload.comment } : payload);
                if (panels.get(container) !== state) return;
                state.context = context; form.reset(); renderContext(state); feedback.textContent = 'Suivi enregistré.';
            } catch (error) { if (panels.get(container) === state) feedback.textContent = error.message; }
            finally { state.saving = false; fields.disabled = Boolean(state.context?.read_only); }
        });
        load(state);
    }

    root.addEventListener('techcalendar:appointment-rescheduled', () => {
        for (const state of panels.values()) if (!state.saving) load(state);
    });
    root.addEventListener('techcalendar:lot-row-updated', event => {
        for (const state of panels.values()) {
            if (state.row.id === event.detail?.id && !state.saving) { state.row = event.detail; load(state); }
        }
    });
    return { open, edit };
}
