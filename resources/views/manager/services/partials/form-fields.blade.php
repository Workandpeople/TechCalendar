<div class="grid grid-cols-1 gap-4 md:grid-cols-2">
    <div>
        <label class="gc-label" for="{{ $prefix }}_type">Type</label>
        <select id="{{ $prefix }}_type" name="type" class="gc-input" required>
            @foreach ($types as $type)
                <option value="{{ $type }}">{{ \App\Support\CofracText::normalize($type) }}</option>
            @endforeach
        </select>
    </div>

    <div>
        <label class="gc-label" for="{{ $prefix }}_average_duration_minutes">Temps moyen (minutes)</label>
        <input id="{{ $prefix }}_average_duration_minutes" name="average_duration_minutes" type="number" min="5" max="1440" class="gc-input" required />
    </div>
</div>

<div>
    <label class="gc-label" for="{{ $prefix }}_name">Nom de la prestation</label>
    <input id="{{ $prefix }}_name" name="name" type="text" class="gc-input" maxlength="190" required />
</div>

@if(config('crm.v2_enabled'))
<fieldset class="space-y-2">
    <legend class="gc-label">Date d’engagement du devis (facultatif)</legend>
    <div class="grid grid-cols-2 gap-3">
        <label>Du (inclus)<input class="gc-input" id="{{ $prefix }}_valid_from" name="valid_from" type="date"></label>
        <label>Au (inclus)<input class="gc-input" id="{{ $prefix }}_valid_until" name="valid_until" type="date"></label>
    </div>
    <p class="text-sm text-slate-600">Laissez une borne vide pour ne pas limiter cette période. Les variantes partagent le même code CEE dans leur nom.</p>
</fieldset>
<div>
    <label class="gc-label" for="{{ $prefix }}_booking_confirmation_template_id">Modèle de confirmation RDV</label>
    <select id="{{ $prefix }}_booking_confirmation_template_id" name="booking_confirmation_template_id" class="gc-input">
        <option value="">Aucun envoi automatique</option>
        @foreach ($bookingConfirmationTemplates as $template)
            <option value="{{ $template->id }}" @selected((string) old('booking_confirmation_template_id') === (string) $template->id)>{{ $template->name }}</option>
        @endforeach
    </select>
    <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Envoi au bénéficiaire au placement d’un RDV, puis si le créneau ou le technicien change. Le modèle doit rester actif.</p>
</div>
@else
<div>
    <label class="gc-label" for="{{ $prefix }}_external_aliases">Alias Cofrac</label>
    <textarea
        id="{{ $prefix }}_external_aliases"
        name="external_aliases"
        class="gc-input min-h-[120px]"
        placeholder="Un libellé Cofrac par ligne. Exemple: RES EC 104 (01/01/25)"
    >{{ old('external_aliases') }}</textarea>
    <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Ces alias permettent de relier automatiquement les prestations reçues depuis Cofrac à cette prestation interne.</p>
</div>

@endif
