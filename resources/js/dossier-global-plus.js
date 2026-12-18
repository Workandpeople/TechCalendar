import { updateGlobalPlusSubmit } from './global-plus-form.js';

const statuses = {
    creation_pending: 'Création en cours', creation_uncertain: 'Création à vérifier dans Global+ avant tout nouvel envoi',
    appointment_pending: 'Affectation en cours', appointment_failed: 'Dossier créé, affectation à reprendre',
    appointment_sent: 'Affectation envoyée, non vérifiée', created: 'Créé dans Global+',
    documents_pending: 'Synchronisation des documents en cours', documents_synced: 'Documents synchronisés',
    documents_failed: 'Erreur de synchronisation des documents', failed: 'Création en erreur', added_manually: 'Ajouté à la main',
};

async function request(url, csrf, method = 'GET', body) {
    const response = await fetch(url, { method, cache: 'no-store', credentials: 'same-origin', headers: {
        Accept: 'application/json', 'X-CSRF-TOKEN': csrf, ...(body ? { 'Content-Type': 'application/json' } : {}),
    }, body: body ? JSON.stringify(body) : undefined });
    const result = await response.json().catch(() => null);
    if (!response.ok || !result) throw new Error(result?.message || 'Global+ indisponible.');
    return result;
}

export function initDossierGlobalPlus(root = document) {
    const csrf = root.querySelector('meta[name="csrf-token"]')?.content;
    root.querySelectorAll('[data-dossier-global-plus]').forEach(panel => {
        const status = panel.querySelector('[data-global-plus-status]');
        const prepare = panel.querySelector('[data-global-plus-prepare]');
        const documents = panel.querySelector('[data-global-plus-documents]');
        const form = panel.querySelector('[data-global-plus-form]');
        const referenceForm = panel.querySelector('[data-global-plus-reference-form]');
        const recoverReference = referenceForm.querySelector('[data-global-plus-recover-reference]');
        const creation = form.querySelector('[data-global-plus-creation]');
        const submit = form.querySelector('[data-global-plus-submit]');
        const fields = form.elements;
        const installerDetails = form.querySelector('[data-global-plus-installer]');
        const controller = fields.namedItem('controller_id');
        const version = fields.namedItem('version_formulaire_id');
        const client = fields.namedItem('client_address_id');
        const clientConfirmed = fields.namedItem('client_delegataire_confirmed');
        const installer = fields.namedItem('installer_address_id');
        const installerName = fields.namedItem('installer_name');
        let current, references, timer, checks = 0, loading = false, sending = false;
        const updateSubmit = () => updateGlobalPlusSubmit(form, submit, {
            available: Boolean(panel.open && !form.hidden && current?.can_send && !sending),
            references, retry: Boolean(current?.demand_id), controller, version, client, clientConfirmed, installer, installerName,
        });
        const message = value => { status.textContent = value; };
        const showError = error => message(error.message || 'Global+ indisponible.');
        const fill = (name, data, selected, key = 'id', allowedIds = []) => {
            const select = fields.namedItem(name);
            select.replaceChildren(new Option('Sélectionner', ''));
            (data || []).forEach(item => {
                if (!item[key]) return;
                const option = new Option(item.label || item.name || String(item[key]), item[key], false, String(item[key]) === String(selected));
                option.disabled = Boolean(item.blocked || item.active === false || (allowedIds.length && !allowedIds.includes(option.value)));
                select.add(option);
            });
        };
        const render = value => {
            window.clearTimeout(timer);
            current = value;
            message([statuses[value.status] || (value.can_send ? 'Prêt à envoyer' : 'Pas de rendez-vous physique à envoyer'), value.reference, value.error].filter(Boolean).join(' · '));
            prepare.hidden = !value.can_send;
            prepare.textContent = value.demand_id ? 'Reprendre l’affectation' : 'Préparer l’envoi';
            documents.hidden = !value.can_sync;
            referenceForm.hidden = !(value.demand_id && !value.reference && !value.pending);
            creation.hidden = creation.disabled = Boolean(value.demand_id);
            if (!value.can_send) form.hidden = true;
            updateSubmit();
            if (panel.open && value.pending && checks < 48) timer = window.setTimeout(sync, 5000);
        };
        const sync = async () => {
            if (!panel.open || loading) return;
            loading = true;
            try { checks++; render(await request(panel.dataset.statusUrl, csrf)); }
            catch (error) { showError(error); }
            finally { loading = false; }
        };
        panel.addEventListener('toggle', () => {
            window.clearTimeout(timer);
            updateSubmit();
            if (panel.open) { checks = 0; void sync(); }
        });
        panel.querySelector('[data-global-plus-refresh]').addEventListener('click', () => { checks = 0; void sync(); });
        installer.addEventListener('change', () => { installerDetails.hidden = Boolean(installer.value); });
        client.addEventListener('change', () => { clientConfirmed.checked = false; });
        form.addEventListener('input', updateSubmit);
        form.addEventListener('change', updateSubmit);
        prepare.addEventListener('click', async () => {
            prepare.disabled = true;
            references = null;
            updateSubmit();
            try {
                const refs = await request(panel.dataset.referencesUrl, csrf);
                if (!refs.configured) throw new Error(refs.message || 'Global+ non configuré.');
                fill('controller_id', refs.controllers, refs.suggested_controller_id);
                fill('version_formulaire_id', refs.intervention_versions, refs.suggested_version_formulaire_id, 'version_formulaire_id');
                fill('client_address_id', refs.clients, refs.suggested_client_address_id, 'address_id', (refs.matching_client_address_ids || []).map(String));
                fill('installer_address_id', refs.installers, refs.suggested_installer_address_id, 'address_id');
                installerDetails.hidden = Boolean(installer.value);
                clientConfirmed.checked = false;
                fields.namedItem('installer_name').value = refs.installer_name ?? '';
                fields.namedItem('installer_siren').value = refs.installer_siren ?? '';
                form.querySelector('[data-global-plus-title]').value = refs.default_title ?? '';
                form.querySelector('[data-global-plus-sub-title]').value = refs.default_sub_title ?? '';
                form.querySelector('[data-global-plus-reference-hint]').textContent = refs.sub_title_hint ?? '';
                form.querySelector('[data-global-plus-missing-business-reference]').hidden = Boolean(refs.default_sub_title);
                references = refs;
                form.hidden = false;
                form.dispatchEvent(new Event('global-plus:installer-reset'));
            } catch (error) { showError(error); }
            finally { prepare.disabled = false; updateSubmit(); }
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!updateSubmit() || !window.confirm('Confirmer cet envoi dans Global+ ?')) return;
            sending = true;
            updateSubmit();
            try {
                const payload = Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''));
                checks = 0;
                render(await request(panel.dataset.storeUrl, csrf, 'POST', payload));
                form.hidden = true;
            } catch (error) { showError(error); }
            finally { sending = false; updateSubmit(); }
        });
        documents.addEventListener('click', async () => {
            if (!window.confirm('Remplacer les documents du dossier dans Global+ par les pièces du CRM ?')) return;
            documents.disabled = true;
            try { checks = 0; render(await request(panel.dataset.documentsUrl, csrf, 'PUT')); }
            catch (error) { showError(error); }
            finally { documents.disabled = false; }
        });
        referenceForm.addEventListener('submit', async event => {
            event.preventDefault();
            const button = referenceForm.querySelector('[type="submit"]');
            if (button.disabled) return;
            button.disabled = true;
            try {
                const number = referenceForm.elements.namedItem('number').value.trim();
                render(await request(panel.dataset.referenceUrl, csrf, 'POST', { number }));
                referenceForm.reset();
            } catch (error) { showError(error); }
            finally { button.disabled = false; }
        });
        recoverReference.addEventListener('click', async () => {
            if (recoverReference.disabled) return;
            recoverReference.disabled = true;
            try { render(await request(panel.dataset.recoverReferenceUrl, csrf, 'POST')); }
            catch (error) { showError(error); }
            finally { recoverReference.disabled = false; }
        });
    });
}
