export function initBookingDossierDialog(root = document) {
    const dialog = root.querySelector('#lot-booking-dossier-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const frame = dialog.querySelector('iframe');
    let opener;
    root.addEventListener('click', event => {
        const link = event.target.closest('[data-booking-dossier-link]');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.origin !== root.location.origin) return;
        event.preventDefault();
        opener = link;
        frame.src = link.href;
        dialog.showModal();
    });
    frame.addEventListener('load', () => {
        try { frame.contentDocument?.body?.classList.add('gc-embedded-workspace'); } catch { /* Outside CRM. */ }
    });
    dialog.querySelector('[data-dialog-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        frame.removeAttribute('src');
        opener?.focus();
        root.dispatchEvent(new CustomEvent('techcalendar:booking-pending-changed'));
    });
}
