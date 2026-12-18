<section id="global-plus" class="gc-card space-y-3 p-5">
    <h2 class="gc-workspace-section-title"><x-nav-icon name="services" /> Global+</h2>
    <p class="text-sm text-slate-600">Créer le dossier, affecter le technicien et synchroniser les pièces par prestation. Aucun envoi sans confirmation.</p>
    @forelse ($dossier->operations as $operation)
        @php($params = ['dossier' => $dossier, 'operation' => $operation])
        <details class="rounded-xl border border-slate-200 p-3" data-dossier-global-plus
            data-status-url="{{ route('v2.dossiers.global-plus.show', $params, false) }}"
            data-references-url="{{ route('v2.dossiers.global-plus.references', $params, false) }}"
            data-store-url="{{ route('v2.dossiers.global-plus.store', $params, false) }}"
            data-reference-url="{{ route('v2.dossiers.global-plus.reference', $params, false) }}"
            data-recover-reference-url="{{ route('v2.dossiers.global-plus.reference.recover', $params, false) }}"
            data-documents-url="{{ route('v2.dossiers.global-plus.documents', $params, false) }}">
            <summary class="cursor-pointer font-semibold">{{ $operation->service?->name ?? 'Prestation sans fiche' }}</summary>
            <p class="mt-2 text-sm" role="status" data-global-plus-status>Ouvrez pour consulter le suivi.</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button class="gc-btn-primary" type="button" data-global-plus-prepare hidden>Préparer l’envoi</button>
                <button class="gc-btn-secondary" type="button" data-global-plus-documents hidden>Synchroniser les documents</button>
                <button class="gc-btn-secondary" type="button" data-global-plus-refresh>Actualiser</button>
            </div>
            <form class="mt-3 flex flex-wrap items-end gap-2" data-global-plus-reference-form hidden>
                <button class="gc-btn-secondary" type="button" data-global-plus-recover-reference>Récupérer le numéro dans Global+</button>
                <label class="flex-1"><span class="gc-label">Numéro visible dans Global+ (XX-XXXX)</span><input name="number" class="gc-input" maxlength="26" required></label>
                <button class="gc-btn-secondary" type="submit">Ajouter en commentaire privé</button>
                <p class="w-full text-xs text-slate-600">La recherche ne recrée pas le dossier. Si elle ne trouve rien, vous pouvez copier le numéro affiché dans Global+.</p>
            </form>
            <form class="mt-4 space-y-3" data-global-plus-form hidden>
                <fieldset class="grid gap-3 md:grid-cols-2" data-global-plus-creation>
                    <label class="block"><span class="gc-label">Client / délégataire Global+</span><select name="client_address_id" class="gc-input" data-searchable required></select></label>
                    <label class="block"><span class="gc-label">Prestation Global+</span><select name="version_formulaire_id" class="gc-input" data-searchable required></select></label>
                    <label class="flex items-center gap-2 text-sm md:col-span-2"><input name="client_delegataire_confirmed" type="checkbox" value="1"> Je confirme la correspondance avec l’organisation du dossier si elle n’est pas reconnue automatiquement.</label>
                    <label class="block md:col-span-2"><span class="gc-label">Installateur Global+</span><select name="installer_address_id" class="gc-input" data-searchable data-global-plus-installer-select></select></label>
                    <div class="grid gap-3 md:col-span-2 md:grid-cols-2" data-global-plus-installer>
                        @foreach (['installer_name' => ['Nom de l’installateur', 255], 'installer_siren' => ['SIREN', 20], 'installer_phone' => ['Téléphone', 40], 'installer_address' => ['Adresse', 255], 'installer_postal_code' => ['Code postal', 20], 'installer_city' => ['Ville', 120]] as $field => [$label, $maximum])
                            <label class="block"><span class="gc-label">{{ $label }}</span><input name="{{ $field }}" class="gc-input" maxlength="{{ $maximum }}" data-global-plus-installer-field="{{ substr($field, 10) }}" @if ($field === 'installer_siren') inputmode="numeric" @endif></label>
                        @endforeach
                    </div>
                    <div class="md:col-span-2"><x-global-plus-installer-lookup /></div>
                    <label class="block"><span class="gc-label">Titre Global+</span><input data-global-plus-title class="gc-input" readonly></label>
                    <div>
                        <label class="block"><span class="gc-label">Sous-titre Global+ (référence interne)</span><input data-global-plus-sub-title class="gc-input" placeholder="Référence non renseignée" readonly></label>
                        <p class="mt-1 text-xs text-slate-600 empty:hidden" data-global-plus-reference-hint></p>
                        <p class="mt-1 text-xs text-slate-600" data-global-plus-missing-business-reference hidden>Si vous avez la référence Excel, ajoutez-la dans <a href="{{ route('v2.dossiers.edit', $dossier) }}" class="gc-link" data-dialog-target="modifier-dossier">Modifier les informations</a>, puis préparez à nouveau l’envoi.</p>
                    </div>
                    <label class="block"><span class="gc-label">Précarité</span><input type="number" name="precariousness" class="gc-input" min="0" max="10"></label>
                    <label class="flex items-center gap-2 text-sm"><input name="send_documents" type="checkbox" value="1"> Joindre les documents</label>
                </fieldset>
                <label class="block"><span class="gc-label">Technicien Global+</span><select name="controller_id" class="gc-input" data-searchable required></select></label>
                <p id="global-plus-submit-hint-{{ $operation->id }}" class="text-sm text-slate-600" data-global-plus-submit-hint role="status" hidden></p>
                <button class="gc-btn-primary disabled:cursor-not-allowed disabled:opacity-50" type="submit" data-global-plus-submit aria-describedby="global-plus-submit-hint-{{ $operation->id }}" disabled>Confirmer l’envoi dans Global+</button>
            </form>
        </details>
    @empty
        <p class="text-sm text-slate-600">Aucune prestation à transmettre.</p>
    @endforelse
</section>
