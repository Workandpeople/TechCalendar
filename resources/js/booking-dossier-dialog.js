export function initBookingDossierDialog(root = document) {
    bindWorkspaceDialog(root, '#lot-booking-dossier-dialog', '[data-booking-dossier-link]', () => {
        root.dispatchEvent(new CustomEvent('techcalendar:booking-pending-changed'));
    });
    bindWorkspaceDialog(root, '#lot-synthesis-dialog', '[data-lot-synthesis-link]');
}

function bindWorkspaceDialog(root, dialogSelector, linkSelector, onClose) {
    const dialog = root.querySelector(dialogSelector);
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const frame = dialog.querySelector('iframe');
    const fullPage = dialog.querySelector('[data-dialog-full-page]');
    let opener;
    root.addEventListener('click', event => {
        const link = event.target.closest(linkSelector);
        if (!link || dialog.open || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.origin !== root.location.origin) return;
        event.preventDefault();
        opener = link;
        fullPage.href = link.href;
        frame.src = link.href;
        dialog.showModal();
    });
    frame.addEventListener('load', () => {
        try {
            if (!dialog.open || !frame.contentDocument) return;
            const current = new URL(frame.contentDocument.URL);
            if (current.origin !== root.location.origin) return;
            frame.contentDocument.body?.classList.add('gc-embedded-workspace');
            fullPage.href = current.href;
        } catch { /* Outside CRM. */ }
    });
    dialog.querySelector('[data-dialog-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        frame.removeAttribute('src');
        fullPage.removeAttribute('href');
        opener?.focus();
        onClose?.();
    });
}
