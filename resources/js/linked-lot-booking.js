import { formatAppointmentDateTime } from './appointment-date-time.js';
import { readApiJson } from './api-response.js';

export async function offerLinkedLotBooking(offer, root = document, browser = window) {
    if (!offer?.url || !offer.token) return null;
    const url = new URL(offer.url, browser.location.href);
    if (url.origin !== browser.location.origin) return null;
    const element = (tag, text, classes = '') => {
        const node = root.createElement(tag); node.textContent = text; node.className = classes; return node;
    };
    const dialog = element('dialog', '', 'gc-dossier-dialog');
    if (typeof dialog.showModal !== 'function') return null;
    const heading = element('header', '');
    const title = element('h2', offer.rebook_problem ? 'Replanifier aussi le dossier voisin ?'
        : offer.move ? 'Replacer aussi le dossier voisin ?' : 'Placer aussi le dossier voisin ?');
    title.id = 'linked-lot-booking-title'; heading.append(title);
    dialog.setAttribute('aria-labelledby', title.id);
    const body = element('div', '', 'gc-dossier-dialog-body space-y-3');
    body.append(element('p', [offer.customer, offer.service, offer.reference].filter(Boolean).join(' · '), 'font-semibold'),
        element('p', offer.address),
        element('p', [formatAppointmentDateTime(offer.start, { dateStyle: 'short', timeStyle: 'short' }), offer.technician].filter(Boolean).join(' · ')),
        element('p', 'Le premier RDV est déjà enregistré. Le second ne sera modifié que si tu confirmes.', 'text-sm text-slate-600'));
    if (offer.previous_start) body.append(element('p', `${offer.rebook_problem ? 'Ancien créneau' : 'Créneau actuel'} du dossier voisin : ${formatAppointmentDateTime(offer.previous_start, { dateStyle: 'short', timeStyle: 'short' })}${offer.previous_technician ? ` · ${offer.previous_technician}` : ''}`, 'text-sm text-slate-600'));
    if (offer.location_warning) body.append(element('p', offer.location_warning, 'text-sm font-semibold text-amber-900'));
    if (offer.additional) body.append(element('p', 'L’objectif du lot est atteint. Confirmer ajoute une visite supplémentaire.', 'text-sm font-semibold text-amber-900'));
    const footer = element('footer', '', 'gc-dialog-actions');
    const no = element('button', 'Non, garder uniquement le premier', 'gc-btn-secondary'); no.type = 'button'; no.autofocus = true;
    const yes = element('button', offer.rebook_problem ? 'Replanifier le second RDV'
        : offer.move ? 'Replacer le second RDV' : 'Placer le second RDV', 'gc-btn-primary'); yes.type = 'button';
    const feedback = element('p', '', 'text-sm text-rose-700'); feedback.setAttribute('role', 'status');
    footer.append(no, yes); body.append(feedback, footer); dialog.append(heading, body); root.body.append(dialog);
    const result = await new Promise(resolve => {
        let pending = false;
        const close = value => { dialog.close(); dialog.remove(); resolve(value); };
        dialog.addEventListener('cancel', event => { event.preventDefault(); if (!pending) close(null); });
        no.addEventListener('click', () => close(null));
        yes.addEventListener('click', async () => {
            if (pending) return;
            pending = true; no.disabled = yes.disabled = true; feedback.textContent = '';
            const controller = new AbortController();
            const timeout = browser.setTimeout(() => controller.abort(), 45000);
            try {
                const response = await browser.fetch(url.href, { method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': root.querySelector('meta[name="csrf-token"]')?.content || '' },
                    body: JSON.stringify({ token: offer.token }) });
                const data = await readApiJson(response);
                if (!response.ok) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Second RDV non modifié.');
                root.dispatchEvent(new browser.CustomEvent('techcalendar:booking-pending-changed'));
                close(data);
            } catch (error) {
                feedback.textContent = error.name === 'AbortError' ? 'Réponse interrompue. Vérifie le planning avant de réessayer.' : error.message;
                no.disabled = false;
            } finally { pending = false; browser.clearTimeout(timeout); }
        });
        dialog.showModal();
    });

    return result;
}
