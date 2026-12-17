<x-dossier-dialog id="portal-edit" title="Corriger le dossier" :reopen="old('_form') === 'portal-edit'">
    <form class="gc-portal-form" method="POST" action="{{ route('client.dossiers.update', $dossier) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="_form" value="portal-edit">
        <input type="hidden" name="version" value="{{ $dossier->version }}">
        <p class="gc-portal-form-intro">Ces corrections seront visibles par les équipes autorisées. Elles ne modifient ni les rapports déjà émis ni les rendez-vous.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['company_name' => 'Raison sociale', 'first_name' => 'Prénom', 'last_name' => 'Nom', 'legacy_reference' => 'Référence interne'] as $field => $label)
                <div @class(['sm:col-span-2' => in_array($field, ['company_name', 'legacy_reference'], true)])>
                    <label class="gc-label" for="edit-{{ $field }}">{{ $label }}</label>
                    <input id="edit-{{ $field }}" class="gc-input" name="{{ $field }}" maxlength="{{ match ($field) { 'company_name' => 190, 'legacy_reference' => 255, default => 120 } }}"
                        value="{{ old('_form') === 'portal-edit' && !$errors->has('version') ? old($field) : $dossier->$field }}"
                        @if ($field === 'legacy_reference') placeholder="{{ $dossier->listing_internal_reference }}" @endif>
                </div>
            @endforeach
        </div>
        <footer class="gc-dialog-actions">
            <button type="button" class="gc-btn-secondary" data-dialog-close>Annuler</button>
            <button type="submit" class="gc-btn-primary">Enregistrer les corrections</button>
        </footer>
    </form>
</x-dossier-dialog>
