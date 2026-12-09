<x-layouts.app>
    @php($hybrid = \App\Models\Lot::TYPE_HYBRID_LOCATION_CONTACT)
    <div class="mx-auto max-w-6xl space-y-5">
        <a href="{{ route('manager.lots') }}" class="gc-link text-sm">← Retour aux lots</a>
        <x-workspace-heading title="Créer un lot depuis des dossiers" eyebrow="Campagnes de contrôle" icon="lots"
            description="Rassemble des dossiers déjà dans le CRM, sans importer de fichier ni recréer les rendez-vous." />

        <form method="POST" action="{{ route('manager.lots.from-dossiers.store') }}" class="space-y-5"
            data-lot-dossier-picker data-search-url="{{ route('manager.lots.from-dossiers.search') }}"
            data-max-selection="{{ $maxSelection }}">
            @csrf
            @if ($errors->any())
                <div class="gc-alert text-rose-800" role="alert">
                    <p class="font-semibold">Le lot n’a pas été créé.</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach (array_unique($errors->all()) as $message)<li>{{ $message }}</li>@endforeach
                    </ul>
                </div>
            @endif
            <section class="gc-card space-y-4 p-5 sm:p-6" aria-labelledby="membership-configuration">
                <h2 id="membership-configuration" class="text-lg font-semibold">1. Définir le lot</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block"><span class="gc-label">Nom du lot</span>
                        <input name="name" class="gc-input" value="{{ old('name') }}" maxlength="190" required>
                    </label>
                    <label class="block"><span class="gc-label">Date de réception</span>
                        <input type="date" name="received_at" class="gc-input" value="{{ old('received_at', now()->toDateString()) }}" required>
                    </label>
                    <div>
                        <label for="membership-delegate" class="gc-label">Délégataire</label>
                        <select id="membership-delegate" name="delegataire_id" class="gc-input" data-searchable data-membership-scope required>
                            <option value="">Choisir un délégataire</option>
                            @foreach ($delegataires as $delegataire)
                                <option value="{{ $delegataire->id }}" @selected($delegataireId == $delegataire->id)>{{ $delegataire->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="membership-service" class="gc-label">Prestation</label>
                        <select id="membership-service" name="service_id" class="gc-input" data-searchable data-membership-scope required>
                            <option value="">Choisir une prestation</option>
                            @foreach ($services as $service)
                                <option value="{{ $service->id }}" @selected($serviceId == $service->id)>{{ $service->type }} · {{ $service->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <label class="block"><span class="gc-label">Type de lot</span>
                        <select name="type" class="gc-input" data-membership-type required>
                            @foreach (\App\Models\Lot::types() as $value => $label)
                                <option value="{{ $value }}" @selected(old('type', \App\Models\Lot::TYPE_FULL_CONTROL) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block" data-membership-rate="{{ implode('|', \App\Models\Lot::samplingTypes()) }}">
                        <span class="gc-label">Objectif de contrôle (%)</span>
                        <input name="sampling_percentage" type="number" step="0.01" min="0.01" max="100" class="gc-input" value="{{ old('sampling_percentage') }}">
                    </label>
                    <label class="block" data-membership-rate="{{ $hybrid }}"><span class="gc-label">Objectif sur place (%)</span>
                        <input name="physical_sampling_percentage" type="number" step="0.01" min="0.01" max="100" class="gc-input" value="{{ old('physical_sampling_percentage') }}">
                    </label>
                    <label class="block" data-membership-rate="{{ $hybrid }}"><span class="gc-label">Objectif contact (%)</span>
                        <input name="contact_sampling_percentage" type="number" step="0.01" min="0.01" max="100" class="gc-input" value="{{ old('contact_sampling_percentage') }}">
                    </label>
                </div>
            </section>
            <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(16rem,1fr)]">
                <section class="gc-card space-y-4 p-5 sm:p-6" aria-labelledby="membership-search-title">
                    <h2 id="membership-search-title" class="text-lg font-semibold">2. Trouver les dossiers</h2>
                    <p class="text-sm text-slate-600">Seuls les dossiers non rattachés du délégataire avec la prestation choisie sont proposés. Changer de délégataire ou de prestation vide la sélection.</p>
                    <div class="flex flex-wrap items-end gap-2">
                        <label class="min-w-0 flex-1"><span class="gc-label">Nom, référence, commune ou code postal</span>
                            <input type="search" class="gc-input" maxlength="120" autocomplete="off" data-membership-query>
                        </label>
                        <button type="button" class="gc-btn-secondary" data-membership-search>Rechercher</button>
                    </div>
                    <p role="status" class="text-sm text-slate-600" data-membership-status>Choisis un délégataire et une prestation pour commencer.</p>
                    <ul class="divide-y divide-slate-200" aria-label="Résultats de recherche" data-membership-results></ul>
                    <noscript><p>Active JavaScript pour rechercher et sélectionner les dossiers.</p></noscript>
                </section>
                <section class="gc-card space-y-4 p-5 sm:p-6" aria-labelledby="membership-selected-title">
                    <h2 id="membership-selected-title" class="text-lg font-semibold">3. Vérifier la sélection</h2>
                    <p class="text-sm font-semibold" aria-live="polite" data-membership-count></p>
                    <ul class="max-h-80 divide-y divide-slate-200 overflow-auto" aria-label="Dossiers sélectionnés" data-membership-selected></ul>
                    <p class="text-sm text-slate-600">Les dossiers, leurs RDV et leurs rapports restent en place.</p>
                    <button class="gc-btn-primary w-full justify-center disabled:opacity-50" type="submit" data-membership-submit disabled>
                        <x-nav-icon name="plus" /> Créer le lot
                    </button>
                </section>
            </div>
            <script type="application/json" data-membership-initial>{!! json_encode($selected, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
        </form>
    </div>
</x-layouts.app>
