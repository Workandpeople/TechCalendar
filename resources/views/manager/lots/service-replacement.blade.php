<div @if(config('crm.v2_enabled')) data-lot-service class="md:col-span-2 grid gap-3 md:grid-cols-2" @endif>
    @if(config('crm.v2_enabled'))
        <div data-source-wrap hidden>
            <label class="gc-label" for="{{ $fieldId }}_source">Fiche à remplacer</label>
            <select id="{{ $fieldId }}_source" class="gc-input" name="source_service_id" disabled></select>
            <input type="hidden" name="service_id" data-original-service disabled>
        </div>
    @endif
    <div data-target-wrap>
        <label class="gc-label" for="{{ $fieldId }}">Prestation</label>
        <select id="{{ $fieldId }}" name="service_id" class="gc-input" required>
            <option value="">Sélectionner</option>
            @foreach ($services as $service)
                <option value="{{ $service->id }}" @selected((int) $initialService === (int) $service->id)>
                    {{ $service->display_type }} - {{ $service->name }} ({{ $service->average_duration_minutes }} min)
                </option>
            @endforeach
        </select>
    </div>
    @if(config('crm.v2_enabled'))
        <p data-service-hint class="text-xs self-end pb-2" style="color:var(--gc-text-soft)" hidden></p>
        <div data-service-review class="md:col-span-2 rounded-xl border p-3 text-sm space-y-2" hidden>
            <div aria-live="polite" role="status" data-service-result class="space-y-1"></div>
            <label data-service-confirm class="flex items-start gap-2 font-semibold" hidden>
                <input type="checkbox" class="mt-1" name="service_confirmation" disabled>
                Je confirme le remplacement des fiches indiquées.
            </label>
        </div>
    @endif
</div>
