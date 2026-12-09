@if (config('crm.v2_enabled'))
    <div class="flex flex-wrap items-center gap-2" data-global-plus-installer-lookup="{{ route('v2.global-plus.installers.lookup', absolute: false) }}">
        <button type="button" class="gc-btn-secondary" data-global-plus-installer-search>Rechercher par SIREN</button>
        <p class="text-sm text-slate-600" role="status" data-global-plus-installer-status></p>
    </div>
@endif
