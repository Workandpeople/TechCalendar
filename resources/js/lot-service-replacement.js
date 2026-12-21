export function initLotServiceReplacement(root = document) {
    for (const fields of root.querySelectorAll('[data-lot-service]')) {
        const form = fields.closest('form');
        const source = fields.querySelector('[name="source_service_id"]');
        const target = fields.querySelector('select[name="service_id"]');
        const original = fields.querySelector('[data-original-service]');
        const sourceWrap = fields.querySelector('[data-source-wrap]');
        const targetWrap = fields.querySelector('[data-target-wrap]');
        const review = fields.querySelector('[data-service-review]');
        const result = fields.querySelector('[data-service-result]');
        const hint = fields.querySelector('[data-service-hint]');
        const confirm = fields.querySelector('[name="service_confirmation"]');
        const save = form.querySelector('button[type="submit"]');
        const names = new Map(Array.from(target.options, option => [option.value, option.text.trim()]));
        let url, pending;

        function reset() {
            pending?.abort();
            pending = null;
            result.replaceChildren();
            review.hidden = true;
            confirm.checked = false;
            confirm.disabled = true;
            confirm.value = '';
            confirm.closest('label').hidden = true;
            save.disabled = false;
        }

        function chooseSource() {
            reset();
            const replacing = source.value !== '';
            original.disabled = replacing;
            target.disabled = !replacing;
            targetWrap.hidden = !replacing;
            target.value = '';
            hint.hidden = replacing;
            hint.textContent = 'Seule la fiche choisie sera remplacée. Les autres dossiers conservent leur prestation.';
            save.disabled = replacing;
        }

        form.addEventListener('lot:edit-service', ({ detail: lot }) => {
            reset();
            url = lot.service_preview_url;
            const archived = lot.status === 'complet_archive';
            const rows = lot.service_sources;
            source.replaceChildren(new Option('Conserver les fiches actuelles', ''));
            for (const row of rows) {
                const name = row.id ? names.get(String(row.id)) || 'Fiche n° ' + row.id : 'Sans fiche';
                const count = row.count + (row.count > 1 ? ' dossiers' : ' dossier');
                if (rows.length === 1) source.options[0].text = 'Conserver : ' + name;
                source.add(new Option(name + ' · ' + count, row.id));
            }
            sourceWrap.hidden = rows.length === 0;
            source.disabled = archived || !rows.length;
            original.value = lot.service_id ?? '';
            targetWrap.querySelector('label').textContent = rows.length ? 'Nouvelle fiche' : 'Prestation';
            if (!rows.length) {
                original.disabled = !archived;
                target.disabled = archived;
                targetWrap.hidden = false;
                target.value = original.value;
                hint.hidden = true;
                return;
            }
            chooseSource();
            if (archived) hint.textContent = 'Les fiches de ce lot archivé sont verrouillées.';
        });

        source.addEventListener('change', chooseSource);
        target.addEventListener('change', async () => {
            reset();
            if (source.disabled || source.value === '') return;
            save.disabled = true;
            if (!target.value) return;

            const request = new AbortController();
            pending = request;
            review.hidden = false;
            result.textContent = 'Vérification des dates, des RDV et des fiches…';
            const line = (text, tag = 'p') => {
                const node = root.createElement(tag);
                node.textContent = text;
                result.append(node);
            };
            try {
                const response = await fetch(url, {
                    method: 'POST', credentials: 'same-origin', signal: request.signal, redirect: 'error',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
                    body: JSON.stringify({ source_service_id: Number(source.value), service_id: Number(target.value) }),
                });
                const data = await response.json();
                if (pending !== request) return;
                if (!response.ok) {
                    result.textContent = response.status === 422 ? data.message : 'Aperçu indisponible. Rechargez la page pour réessayer.';
                    return;
                }
                result.replaceChildren();
                line('Dossiers à modifier : ' + data.changed + ' · Inchangés : ' + data.unchanged, 'strong');
                for (const variant of data.variants) line(variant.name + ' : ' + variant.count);
                if (data.changed) line('Variante selon la date du devis. Sans date : fiche sélectionnée (' + data.without_date + ').');
                if (data.scheduled) line('Créneaux et techniciens conservés : ' + data.scheduled);
                if (data.other) line('Autres fiches du lot : ' + data.other);
                for (const [reason, count] of Object.entries(data.excluded)) line(reason + ' : ' + count);
                if (!data.confirmation) {
                    line('Aucun remplacement possible. Choisissez une autre fiche ou conservez les fiches actuelles.');
                    return;
                }
                confirm.value = data.confirmation;
                confirm.disabled = false;
                confirm.required = true;
                confirm.closest('label').hidden = false;
                save.disabled = false;
            } catch {
                if (pending === request) result.textContent = 'Vérification impossible. Sélectionnez à nouveau la fiche pour réessayer.';
            }
        });
    }
}
