        @php $portalCreation = $portalCreation ?? false; @endphp
        <form method="POST" action="{{ $portalCreation ? route('client.dossiers.store') : ($dossier->exists ? route('v2.dossiers.update', $dossier) : route('v2.dossiers.store')) }}" class="space-y-6" @unless ($dossier->exists) data-dossier-creation @endunless>
            @csrf
            @if ($portalCreation)<input type="hidden" name="submission_id" value="{{ is_string(old('submission_id')) ? old('submission_id') : $submissionId }}">@endif
            <input type="hidden" name="_form" value="information">
            @if ($dossier->exists)
                @method('PUT')
                <input type="hidden" name="version" value="{{ old('version', $dossier->version) }}">
            @endif
            @unless ($portalCreation)
            <section class="gc-card grid gap-4 p-5 sm:grid-cols-2">
                <div>
                    <label for="legacy_reference" class="gc-label">Référence interne (tableau Excel)</label>
                    @php $businessReference = old('legacy_reference', $dossier->legacy_reference); @endphp
                    <input id="legacy_reference" name="legacy_reference" class="gc-input" value="{{ is_scalar($businessReference) ? $businessReference : '' }}" maxlength="255" aria-describedby="dossier-business-reference-help">
                    <p id="dossier-business-reference-help" class="mt-2 text-xs text-slate-500">Recopiez la référence exacte du tableau. Pour une ligne importée dans un lot, sa référence Excel reste prioritaire.</p>
                </div>
                <div>
                    <label for="legacy_lot_name" class="gc-label">Numéro de lot (facultatif)</label>
                    <input id="legacy_lot_name" name="legacy_lot_name" class="gc-input" value="{{ is_scalar(old('legacy_lot_name', $dossier->legacy_lot_name)) ? old('legacy_lot_name', $dossier->legacy_lot_name) : '' }}" maxlength="256" aria-describedby="dossier-lot-help">
                    <p id="dossier-lot-help" class="mt-2 text-xs text-slate-500">Référence affichée et recherchable. Si elle est vide, le nom du lot déjà rattaché est utilisé. Ce champ ne change pas les rattachements ni les droits d’accès.</p>
                </div>
            </section>
            <div class="grid gap-6 xl:grid-cols-2">
                @include('crm.dossiers.contact-fields', ['role' => 'client'])
                @include('crm.dossiers.contact-fields', ['role' => 'delegataire'])
            </div>
            @else
            <section class="gc-card p-5">
                <label for="portal-delegataire" class="gc-label">Délégataire (facultatif)</label>
                <select id="portal-delegataire" name="portal_delegataire_id" class="gc-input" data-searchable>
                    <option value="">Aucun délégataire</option>
                    @foreach ($portalDelegataires as $entry)
                        <option value="{{ $entry->id }}" @selected(old('portal_delegataire_id') == $entry->id)>{{ $entry->name }}{{ $entry->company_name && $entry->company_name !== $entry->name ? ' · '.$entry->company_name : '' }}</option>
                    @endforeach
                </select>
                <p class="mt-2 text-sm text-slate-600">Le délégataire sélectionné pourra suivre le dossier selon ses droits d’accès.</p>
            </section>
            @endunless
            @php
                $groups = [
                    'Bénéficiaire' => [
                        'company_name' => ['Raison sociale', 190], 'last_name' => ['Nom', 120],
                        'first_name' => ['Prénom', 120],
                    ],
                    'Lieu d’inspection' => [
                        'site_name' => ['Nom du site / bâtiment', 190], 'address' => ['Adresse *', 500],
                        'postal_code' => ['Code postal', 10], 'city' => ['Ville *', 190],
                    ],
                    'Coordonnées du bénéficiaire' => [
                        'email' => ['Email', 190], 'phone' => ['Téléphone', 500],
                    ],
                    'Adresse administrative du bénéficiaire' => [
                        'beneficiary_address' => ['Adresse', 500], 'beneficiary_postal_code' => ['Code postal', 10], 'beneficiary_city' => ['Ville', 190],
                    ],
                    'Installateur' => [
                        'installer_name' => ['Raison sociale du professionnel', 190], 'installer_siren' => ['SIREN (9 chiffres)', 9],
                    ],
                ];
            @endphp
            <div class="grid gap-6 xl:grid-cols-2">
                @foreach ($groups as $label => $fields)
                    <section class="gc-card p-5 {{ $label === 'Coordonnées du bénéficiaire' ? 'xl:col-span-2' : '' }}">
                        <h2 class="mb-4 text-lg font-semibold">{{ $label }}</h2>
                        @if ($label === 'Bénéficiaire')<p class="mb-4 text-sm text-slate-500">Renseigne au minimum la raison sociale ou le nom.</p>@endif
                        @if ($label === 'Lieu d’inspection')
                            @include('crm.dossiers.address-input', ['addressSuggestionsUrl' => $portalCreation ? route('client.dossiers.address.creation-suggestions') : route('v2.dossiers.address.creation-suggestions')])
                        @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach ($fields as $field => [$fieldLabel, $maxLength])
                                @php($portalPhone = $portalCreation && $field === 'phone')
                                <div class="{{ str_contains($field, 'address') || in_array($field, ['company_name', 'installer_name']) ? 'sm:col-span-2' : '' }}">
                                    <label for="{{ $field }}" class="gc-label">{{ $fieldLabel }}{{ $portalPhone ? ' *' : '' }}</label>
                                    @php($fieldValue = old($field, $dossier->$field ?: ($field === 'company_name' && blank($dossier->last_name) && blank($dossier->first_name) ? $dossier->legacy_label : null)))
                                    <input id="{{ $field }}" name="{{ $field }}" class="gc-input" value="{{ is_scalar($fieldValue) ? $fieldValue : '' }}" maxlength="{{ $maxLength }}" type="{{ $field === 'email' ? 'email' : ($field === 'phone' ? 'tel' : 'text') }}"
                                        @required($portalPhone || in_array($field, ['address', 'city'])) @if ($portalPhone) aria-describedby="dossier-phone-help{{ $errors->has('phone') ? ' dossier-phone-error' : '' }}" @endif
                                        @if ($portalPhone && $errors->has('phone')) aria-invalid="true" @endif
                                        @if ($field === 'installer_siren') inputmode="numeric" pattern="[0-9]{9}" @endif>
                                    @if ($portalPhone)
                                        <p id="dossier-phone-help" class="mt-1 text-xs text-slate-600">Sans numéro dédié au site, vous pouvez indiquer {{ \App\Services\Crm\DossierDuplicateCheck::PLACEHOLDER_PHONE }}.</p>
                                        @error('phone')<p id="dossier-phone-error" class="mt-1 text-sm text-rose-700">{{ $message }}</p>@enderror
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @endif
                    </section>
                @endforeach
            </div>
            @unless ($dossier->exists)
                <section class="gc-card p-4 sm:p-5" aria-labelledby="dossier-services-label">
                    <label id="dossier-services-label" for="dossier-service-ids" class="gc-label">Fiche technique *</label>
                    @php($selectedServices = is_array(old('service_ids')) ? old('service_ids') : [])
                    @php($selectedServiceId = is_scalar($selectedServices[0] ?? null) ? (string) $selectedServices[0] : '')
                    <select id="dossier-service-ids" name="service_ids[]" class="gc-input" required data-searchable
                        data-search-label="Rechercher par nom ou code…"
                        data-no-results-label="Aucune prestation ne correspond à la recherche."
                        aria-describedby="dossier-services-help" @disabled($services->isEmpty())>
                        <option value="">Choisir une fiche technique…</option>
                        @foreach ($services as $service)
                            <option value="{{ $service->id }}" @selected((string) $service->id === $selectedServiceId)>{{ $service->name }} · {{ $service->display_type }}</option>
                        @endforeach
                    </select>
                    <p id="dossier-services-help" class="mt-2 text-xs text-slate-500">Une fiche technique par dossier. Le rendez-vous sera organisé ensuite.</p>
                    <p class="mt-1 text-xs text-slate-500">Pour une même fiche CEE, une adresse ou un téléphone déjà utilisés empêchent la création d’un doublon. Le numéro de secours n’est pas pris en compte. Une fiche SAV reste distincte.</p>
                    @unless ($portalCreation)
                        @can('forceCreateDuplicate', \App\Models\Dossier::class)
                            <details class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950" @if (old('force_duplicate')) open @endif>
                                <summary class="cursor-pointer font-semibold">Dérogation admin : création malgré un doublon</summary>
                                <p class="my-2" id="duplicate-override-help">À utiliser uniquement pour deux interventions réellement distinctes avec la même fiche CEE et le même téléphone ou la même adresse. La dérogation sera enregistrée dans l’historique.</p>
                                <label class="flex items-start gap-2"><input type="checkbox" name="force_duplicate" value="1" class="mt-1" aria-describedby="duplicate-override-help" @checked(old('force_duplicate') == '1')>Autoriser exceptionnellement ce doublon. Une confirmation sera demandée avant la création.</label>
                            </details>
                        @endcan
                    @endunless
                    @if ($services->isEmpty())
                        <p class="mt-2 text-sm text-rose-800">{{ $portalCreation ? 'Aucune prestation disponible. Contactez notre équipe avant de créer un dossier.' : 'Ajoute d’abord une prestation dans le référentiel existant.' }}</p>
                    @endif
                </section>
            @endunless
            <div class="gc-dialog-actions flex flex-wrap items-center justify-between gap-4 border-t border-slate-200 pt-5">
                <p class="text-sm text-slate-500">{{ $portalCreation ? '* Champs obligatoires. Aucun rendez-vous n’est fixé à cette étape.' : '* Champs obligatoires. Aucun appel aux CRM externes.' }}</p>
                <button class="gc-btn-primary" type="submit" @disabled(! $dossier->exists && $services->isEmpty())>{{ $portalCreation ? 'Transmettre le dossier' : ($dossier->exists ? 'Enregistrer les modifications' : 'Créer le dossier local') }}</button>
            </div>
        </form>
