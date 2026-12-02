function hasActiveSelection(select) {
    const option = select?.selectedOptions[0];
    return Boolean(option && /^[1-9]\d*$/.test(option.value) && !option.matches(':disabled') && !select.matches(':disabled'));
}

export function updateGlobalPlusSubmit(form, submit, {
    available, references, retry, controller, version, client, clientConfirmed, installer, installerName,
}) {
    if (!form || !submit) return false;

    let issue = '';
    if (available && references) {
        const matchingClients = (references.matching_client_address_ids || []).map(String);
        if (!retry && (!hasActiveSelection(client) || (matchingClients.length && !matchingClients.includes(client.value)))) {
            issue = 'Choisis le client ou délégataire Global+ correspondant.';
        } else if (!retry && !matchingClients.length && !clientConfirmed?.checked) {
            issue = 'Confirme la correspondance avec le client ou délégataire.';
        } else if (!retry && !hasActiveSelection(version)) {
            issue = 'Choisis la prestation Global+.';
        } else if (!hasActiveSelection(controller)) {
            issue = 'Choisis un technicien Global+ actif.';
        } else if (!retry && (installer?.value ? !hasActiveSelection(installer) : !installerName?.value.trim())) {
            issue = 'Sélectionne un installateur ou renseigne son nom.';
        } else if (!form.checkValidity()) {
            issue = 'Vérifie les champs du formulaire.';
        }
    }

    submit.disabled = !available || !references || Boolean(issue);
    const hint = form.querySelector('[data-global-plus-submit-hint]');
    if (hint && hint.textContent !== issue) {
        hint.textContent = issue;
        hint.hidden = !issue;
    }
    return !submit.disabled;
}
