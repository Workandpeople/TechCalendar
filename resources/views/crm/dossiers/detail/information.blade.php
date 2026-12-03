<section id="synthese" class="gc-card gc-dossier-panel" aria-labelledby="dossier-information-title">
    <header class="gc-dossier-panel-heading">
        <h2 id="dossier-information-title"><x-nav-icon name="dossiers" />Dossier</h2>
        <a class="gc-btn-secondary" href="{{ route('v2.dossiers.edit', $dossier) }}" data-dialog-target="modifier-dossier"><x-nav-icon name="edit" /> Modifier</a>
    </header>
    <div class="gc-dossier-panel-body">
        <dl class="gc-dossier-information">
            <div><dt>Numéro de lot</dt><dd>{{ $dossier->listing_lot ?: 'Non renseigné' }}</dd></div>
        </dl>
        <h3 class="gc-dossier-subtitle"><x-nav-icon name="users" />Bénéficiaire</h3>
        <dl class="gc-dossier-information">
            <div><dt>Raison sociale</dt><dd>{{ $dossier->company_name ?: $dossier->legacy_label ?: 'Non renseignée' }}</dd></div>
            <div><dt>Nom et prénom</dt><dd class="flex flex-wrap items-center gap-2">{{ trim($dossier->first_name.' '.$dossier->last_name) ?: 'Non renseignés' }} <x-dossier-copy :value="trim($dossier->first_name.' '.$dossier->last_name)" label="le nom et le prénom" /></dd></div>
            <div><dt>Téléphone</dt><dd class="flex flex-wrap items-center gap-2">{{ $dossier->phone ?: 'Non renseigné' }} <x-dossier-copy :value="$dossier->phone" label="le téléphone" /></dd></div>
            <div><dt>Email</dt><dd>{{ $dossier->email ?: 'Non renseigné' }}</dd></div>
            @if ($dossier->beneficiary_address)<div class="gc-dossier-information-wide"><dt>Adresse administrative</dt><dd>{{ $dossier->beneficiary_address }} {{ $dossier->beneficiary_postal_code }} {{ $dossier->beneficiary_city }}</dd></div>@endif
        </dl>
        <h3 class="gc-dossier-subtitle"><x-nav-icon name="location" />Lieu d’inspection</h3>
        <dl class="gc-dossier-information">
            <div><dt>Nom du site</dt><dd>{{ $dossier->site_name ?: 'Non renseigné' }}</dd></div>
            <div class="gc-dossier-information-wide"><dt>Adresse de l’intervention</dt><dd class="gc-dossier-address-row"><span>{{ $dossier->address }}<span class="block">{{ $dossier->postal_code }} {{ $dossier->city }}</span><x-dossier-location-warning :dossier="$dossier" /></span>
                <x-dossier-copy :value="\App\Services\Crm\DossierLocation::address($dossier)" label="l’adresse complète" />
                @can('update', $dossier)<button type="button" class="gc-btn-secondary gc-address-edit" data-dialog-target="corriger-adresse"><x-nav-icon name="edit" />Modifier l’adresse</button>@endcan
            </dd></div>
        </dl>
        <p data-dossier-copy-status class="mt-2 text-xs text-slate-600 empty:hidden" role="status" aria-live="polite"></p>
    </div>
</section>
@can('update', $dossier)
    @php
        $retainedAddress = old('display_address', app(\App\Services\Crm\DossierAddressCorrection::class)->retainedAddress($dossier));
        $approximateLocation = ($dossier->inspection_geocode['precision'] ?? null) === 'city' && \App\Services\Crm\DossierLocation::coordinates($dossier);
        $locationQuery = $approximateLocation ? trim($dossier->postal_code.' '.$dossier->city) : \App\Services\Crm\DossierLocation::address($dossier);
    @endphp
    <x-dossier-dialog id="corriger-adresse" title="Modifier l’adresse de l’intervention" class="gc-address-dialog" :reopen="$errors->any() && old('_form') === 'address'">
        <form method="POST" action="{{ route('v2.dossiers.address.update', $dossier, false) }}" class="space-y-4" data-dossier-address data-location-precision="{{ $approximateLocation ? 'city' : 'address' }}" data-suggestions-url="{{ route('v2.dossiers.address.suggestions', $dossier, false) }}">
            @csrf @method('PATCH')
            <input type="hidden" name="_form" value="address">
            <input type="hidden" name="version" value="{{ $dossier->version }}">
            <input type="hidden" name="mapbox_id" value="{{ old('mapbox_id') }}">
            <p class="text-sm text-slate-600">Recherchez une adresse ou saisissez le code postal et la commune. Les communes sont vérifiées dans le référentiel public français ; leur centre donne une position approximative, pas l’adresse exacte.</p>
            <div><label class="gc-label" for="dossier-address-query">Localisation pour le planning (adresse ou commune)</label>
                <input id="dossier-address-query" name="address_query" type="text" required minlength="3" maxlength="255" class="gc-input" value="{{ old('address_query', $locationQuery) }}" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="dossier-address-options" aria-describedby="dossier-address-status">
                <ul id="dossier-address-options" class="gc-address-suggestions" role="listbox" aria-label="Adresses ou communes proposées" hidden></ul>
            </div>
            <p id="dossier-address-status" data-address-status role="status" aria-live="polite" class="text-xs text-slate-500">Cliquez dans le champ, puis choisissez une adresse ou une commune dans les suggestions.</p>
            @if (filled($dossier->postal_code) || filled($dossier->city))
                <button type="button" class="text-sm font-semibold text-blue-700 underline" data-address-locality-search data-query="{{ trim($dossier->postal_code.' '.$dossier->city) }}">Rechercher uniquement le code postal et la commune</button>
            @endif
            <div data-address-street>
                <label class="gc-label" for="dossier-display-address">Voie / lieu-dit à conserver sur la fiche</label>
                <input id="dossier-display-address" name="display_address" type="text" maxlength="500" class="gc-input" value="{{ is_string($retainedAddress) ? $retainedAddress : '' }}" aria-describedby="dossier-display-address-help">
                <p id="dossier-display-address-help" class="text-xs text-slate-500 mt-1">Avec une commune sélectionnée, cette voie reste affichée sur le dossier mais n’est pas utilisée pour calculer la position. Vous pouvez la compléter sans changer le point de la commune.</p>
            </div>
            <p class="text-xs text-slate-500">Les rendez-vous déjà planifiés et l’historique sont conservés. Une localisation sur la commune reste approximative jusqu’à confirmation de l’adresse exacte.</p>
            <footer class="gc-dialog-actions"><button type="button" class="gc-btn-secondary" data-dialog-close>Annuler</button><button type="submit" class="gc-btn-primary">Valider</button></footer>
        </form>
    </x-dossier-dialog>
@endcan
