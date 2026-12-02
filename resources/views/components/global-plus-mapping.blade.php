@props(['url' => null, 'fieldId', 'label'])

<details class="gc-card p-5" data-global-plus-mapping @if ($url) data-url="{{ $url }}" @endif>
    <summary class="cursor-pointer font-semibold">Liaison Global+</summary>
    <p class="mt-2 text-sm text-slate-600">La référence choisie sera présélectionnée lors des prochains envois. Enregistrer la liaison ne transmet aucun dossier à Global+.</p>
    <form class="mt-3 space-y-3" method="POST">
        <div>
            <label class="gc-label" for="{{ $fieldId }}">{{ $label }}</label>
            <select id="{{ $fieldId }}" name="remote_id" class="gc-input" data-searchable disabled>
                <option value="">Aucune liaison</option>
            </select>
        </div>
        <p class="text-sm text-slate-600" role="status" data-global-plus-mapping-status></p>
        <button type="submit" class="gc-btn-secondary disabled:cursor-not-allowed disabled:opacity-50" disabled>Enregistrer la liaison</button>
    </form>
</details>
