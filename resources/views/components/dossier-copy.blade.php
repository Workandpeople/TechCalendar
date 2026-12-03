@props(['value', 'label'])
@if (filled($value))
    <button type="button" class="gc-link shrink-0 text-xs" data-dossier-copy="{{ $value }}" aria-label="Copier {{ $label }}">Copier</button>
@endif
