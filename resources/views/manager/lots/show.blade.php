<x-layouts.app>
    <div class="space-y-6" data-ajax-list="lot-dossiers">
        <a href="{{ route('manager.lots') }}" class="gc-link">← Retour à la gestion des lots</a>
        <x-workspace-heading :title="$lot['title']" :eyebrow="$lot['type_label']" :description="$lot['delegataire'] ? 'Client : '.$lot['delegataire'] : 'Suivi des dossiers et des objectifs du lot.'">
            <div class="flex flex-wrap items-center gap-2">
                @if ($lot['can_download_original_file'])
                    <a href="{{ $lot['download_url'] }}" class="gc-btn-soft inline-flex h-[42px] items-center justify-center px-4 leading-none">
                        <x-nav-icon name="document" /> Télécharger le fichier source
                    </a>
                @endif
                <button id="lot-detail-documents-open" type="button" class="gc-btn-soft inline-flex h-[42px] items-center justify-center px-4">
                    <x-nav-icon name="document" /> Gérer les documents
                </button>
                <button id="lot-detail-edit-open" type="button" class="gc-btn-primary inline-flex h-[42px] items-center justify-center px-4">
                    <x-nav-icon name="edit" /> Modifier / renommer le lot
                </button>
            </div>
        </x-workspace-heading>
        @if (session('status'))<p role="status" class="gc-alert">{{ session('status') }}</p>@endif
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <span class="rounded-full px-3 py-1 text-xs font-semibold" style="background:{{ $lot['status_background'] }};color:{{ $lot['status_color'] }};">{{ $lot['status_label'] }}</span>
            @if ($lot['imported_at'])<span class="text-slate-500">Importé le {{ $lot['imported_at']->format('d/m/Y H:i') }}</span>@endif
            @if (config('crm.v2_enabled'))<span class="font-semibold">Remise prévisionnelle : {{ $lot['expected_delivery_label'] ?? 'non renseignée' }}</span>@endif
        </div>
        @if ($lot['comment'])
            <p class="whitespace-pre-line rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm">{{ $lot['comment'] }}</p>
        @endif
        @if (config('crm.v2_enabled'))
            <section class="gc-card flex flex-wrap items-center justify-between gap-3 p-4" aria-labelledby="lot-synthesis-heading">
                <div class="min-w-0">
                    <h2 id="lot-synthesis-heading" class="font-semibold">Synthèse</h2>
                    <p class="break-all text-sm text-slate-600">{{ $lot['synthesis_name'] ?? 'Aucune synthèse jointe' }}</p>
                </div>
                <a class="gc-btn-secondary" data-lot-synthesis-link href="{{ route('manager.lots.synthesis.show', $lot['id']) }}">
                    <x-nav-icon name="eye" /> {{ $lot['synthesis_name'] ? 'Consulter la synthèse' : 'Ajouter une synthèse' }}
                </a>
            </section>
            @include('manager.lots.synthesis-dialog')
        @endif

        @php
            $lotDelegataireNames = $delegataires->pluck('name');
        @endphp

        <div id="lot-detail-edit-modal" class="gc-modal hidden">
            <div class="gc-modal-panel flex max-w-3xl flex-col overflow-hidden p-0">
                <div class="flex items-start justify-between gap-4 border-b p-5" style="border-color:var(--gc-border);">
                    <div>
                        <p class="text-sm" style="color:var(--gc-text-soft);">Lot</p>
                        <h2 class="text-xl font-semibold" style="color:var(--gc-text);">Modifier le lot {{ $lot['title'] }}</h2>
                        <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Ces informations pilotent les objectifs et le traitement des dossiers du lot.</p>
                    </div>
                    <button id="lot-detail-edit-close" type="button" class="gc-link">Fermer</button>
                </div>

                <form id="lot-detail-edit-form" method="POST" action="{{ $lot['update_url'] }}" class="space-y-4 overflow-y-auto p-5">
                    @csrf
                    @method('PATCH')

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label class="gc-label" for="lot_detail_edit_name">Nom du lot</label>
                            <input id="lot_detail_edit_name" name="name" type="text" value="{{ $lot['title'] }}" class="gc-input" maxlength="190" required>
                        </div>

                        <div class="md:col-span-2">
                            <label class="gc-label" for="lot_detail_edit_delegataire">Client (classique ou délégataire)</label>
                            <select id="lot_detail_edit_delegataire" name="{{ config('crm.v2_enabled') ? 'delegataire_id' : 'delegataire' }}" class="gc-input">
                                <option value="">Sélectionner</option>
                                @foreach ($delegataires as $delegataire)
                                    <option value="{{ config('crm.v2_enabled') ? $delegataire->id : $delegataire->name }}" @selected(config('crm.v2_enabled') ? $lot['delegataire_id'] == $delegataire->id : $lot['delegataire'] === $delegataire->name)>
                                        {{ $delegataire->name }}
                                        @if ($delegataire->company_name)
                                            · {{ $delegataire->company_name }}
                                        @endif
                                    </option>
                                @endforeach
                                @if (config('crm.v2_enabled') && $lot['delegataire_id'] && ! $delegataires->contains('id', $lot['delegataire_id']))
                                    <option value="{{ $lot['delegataire_id'] }}" selected>{{ $lot['delegataire'] }} · Désactivé</option>
                                @endif
                                @if (! config('crm.v2_enabled') && $lot['delegataire'] && ! $lotDelegataireNames->contains($lot['delegataire']))
                                    <option value="{{ $lot['delegataire'] }}" selected>{{ $lot['delegataire'] }}</option>
                                @endif
                            </select>
                        </div>

                        @if (config('crm.v2_enabled'))
                            <div class="md:col-span-2">@include('manager.lots.client-tracking')</div>
                        @endif
                        <div class="md:col-span-2">
                            <label class="gc-label" for="lot_detail_edit_comment">Commentaires du lot</label>
                            <textarea id="lot_detail_edit_comment" name="comment" class="gc-input min-h-28" maxlength="5000" placeholder="Note interne, consignes de traitement, contexte client...">{{ $lot['comment'] }}</textarea>
                        </div>

                        <div>
                            <label class="gc-label" for="lot_detail_edit_received_at">Date de réception du lot</label>
                            <input id="lot_detail_edit_received_at" name="received_at" type="date" value="{{ $lot['received_at_input'] }}" class="gc-input">
                        </div>
                        @if (config('crm.v2_enabled'))
                            <div>
                                <label class="gc-label" for="lot_detail_edit_expected_delivery">Date de remise prévisionnelle</label>
                                <input id="lot_detail_edit_expected_delivery" name="expected_delivery_on" type="date" value="{{ $lot['expected_delivery_on'] }}" class="gc-input">
                            </div>
                        @endif

                        <div>
                            <label class="gc-label" for="lot_detail_edit_type">Type de lot</label>
                            <select id="lot_detail_edit_type" name="type" class="gc-input" required>
                                @foreach ($lotTypes as $typeValue => $typeLabel)
                                    <option value="{{ $typeValue }}" @selected($lot['type'] === $typeValue)>{{ $typeLabel }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="gc-label" for="lot_detail_edit_service_id">Prestation</label>
                            <select id="lot_detail_edit_service_id" name="service_id" class="gc-input" required>
                                <option value="">Sélectionner</option>
                                @foreach ($services as $service)
                                    <option value="{{ $service->id }}" @selected((int) $lot['service_id'] === (int) $service->id)>
                                        {{ $service->display_type }} - {{ $service->name }} ({{ $service->average_duration_minutes }} min)
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        @unless(config('crm.v2_enabled'))
<div>
                            <label class="gc-label" for="lot_detail_edit_coffrac_service_alias_id">Alias Cofrac du lot</label>
                            <select id="lot_detail_edit_coffrac_service_alias_id" name="coffrac_service_alias_id" class="gc-input disabled:cursor-not-allowed disabled:opacity-50" disabled>
                                <option value="">Sélectionner une prestation</option>
                            </select>
                            <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Alias envoyé à Cofrac pour les RDV physiques issus de ce lot.</p>
                        </div>
@endunless

                        <div>
                            <span class="gc-label">Statut du lot</span>
                            <div class="rounded-xl border px-4 py-3 text-sm font-semibold" style="border-color:var(--gc-border);background:var(--gc-panel-muted);color:var(--gc-text);">
                                {{ $lot['status_label'] }}
                            </div>
                            <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Statut recalculé automatiquement selon les objectifs de satisfaction.</p>
                        </div>

                        @if ($lot['can_archive'])
                            <div class="rounded-xl border p-4 md:col-span-2" style="border-color:#bbf7d0;background:#f0fdf4;">
                                <label class="flex items-start gap-3 text-sm font-semibold" style="color:#166534;">
                                    <input name="archive_lot" type="checkbox" value="1" class="gc-check mt-1">
                                    <span>
                                        Passer le lot en « Complet archivé »
                                        <span class="mt-1 block text-xs font-normal" style="color:#15803d;">Disponible uniquement lorsque le lot est à facturer.</span>
                                    </span>
                                </label>
                            </div>
                        @endif

                        <div id="lot-detail-edit-single-sampling-wrap" class="hidden md:col-span-2">
                            <label class="gc-label" for="lot_detail_edit_sampling_percentage">% d'échantillonnage</label>
                            <input id="lot_detail_edit_sampling_percentage" name="sampling_percentage" type="number" min="0.01" max="100" step="0.01" value="{{ $lot['sampling_percentage'] }}" class="gc-input disabled:cursor-not-allowed disabled:opacity-50" placeholder="Uniquement pour les lots échantillonnés">
                        </div>

                        <div id="lot-detail-edit-physical-sampling-wrap" class="hidden">
                            <label class="gc-label" for="lot_detail_edit_physical_sampling_percentage">% physique</label>
                            <input id="lot_detail_edit_physical_sampling_percentage" name="physical_sampling_percentage" type="number" min="0.01" max="100" step="0.01" value="{{ $lot['physical_sampling_percentage'] }}" class="gc-input disabled:cursor-not-allowed disabled:opacity-50" placeholder="Hybride" disabled>
                        </div>

                        <div id="lot-detail-edit-contact-sampling-wrap" class="hidden">
                            <label class="gc-label" for="lot_detail_edit_contact_sampling_percentage">% contact</label>
                            <input id="lot_detail_edit_contact_sampling_percentage" name="contact_sampling_percentage" type="number" min="0.01" max="100" step="0.01" value="{{ $lot['contact_sampling_percentage'] }}" class="gc-input disabled:cursor-not-allowed disabled:opacity-50" placeholder="Hybride" disabled>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 border-t pt-4" style="border-color:var(--gc-border);">
                        <button id="lot-detail-edit-cancel" type="button" class="gc-btn-soft">Annuler</button>
                        <button type="submit" class="gc-btn-primary">Enregistrer</button>
                    </div>
                </form>
            </div>
        </div>

        <div id="lot-appointment-targets-modal" class="gc-modal hidden">
            <div class="gc-modal-panel flex max-w-2xl flex-col overflow-hidden p-0">
                <div class="flex items-start justify-between gap-4 border-b p-5" style="border-color:var(--gc-border);">
                    <div>
                        <p class="text-sm" style="color:var(--gc-text-soft);">Objectifs de RDV à prendre</p>
                        <h2 class="text-xl font-semibold" style="color:var(--gc-text);">Modifier les objectifs opérationnels</h2>
                        @if (config('crm.v2_enabled'))
                            <p class="mt-1 text-sm text-slate-600">Confirme un objectif plus élevé pour remettre un lot terminé dans « Prendre un RDV », s’il reste des dossiers à traiter. Pour déplacer un RDV déjà placé, ouvre sa fiche CRM.</p>
                        @endif
                        <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Ces valeurs modifient uniquement l’objectif de RDV à prendre. Elles ne changent pas les cibles de satisfaction du lot.</p>
                    </div>
                    <button id="lot-appointment-targets-close" type="button" class="gc-link">Fermer</button>
                </div>

                <form method="POST" action="{{ $lot['appointment_targets_update_url'] }}" class="space-y-4 overflow-y-auto p-5">
                    @csrf
                    @method('PATCH')

                    @if ($lot['supports_physical'])
                        <div class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                            <label class="gc-label" for="physical_appointment_target_count">Objectif RDV physiques</label>
                            <input
                                id="physical_appointment_target_count"
                                name="physical_appointment_target_count"
                                type="number"
                                min="0"
                                max="100000"
                                step="1"
                                value="{{ ($lot['appointment_targets']['physical']['is_manual'] ?? false) ? $lot['appointment_targets']['physical']['target_count'] : '' }}"
                                class="gc-input"
                                placeholder="{{ $lot['appointment_targets']['physical']['default_target_count'] ?? 0 }}"
                            >
                            <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">
                                Laisser vide pour revenir à l’objectif calculé automatiquement : {{ $lot['appointment_targets']['physical']['default_target_count'] ?? 0 }}.
                            </p>
                        </div>
                    @endif

                    @if ($lot['supports_contact'])
                        <div class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                            <label class="gc-label" for="contact_appointment_target_count">Objectif contacts téléphoniques</label>
                            <input
                                id="contact_appointment_target_count"
                                name="contact_appointment_target_count"
                                type="number"
                                min="0"
                                max="100000"
                                step="1"
                                value="{{ ($lot['appointment_targets']['contact']['is_manual'] ?? false) ? $lot['appointment_targets']['contact']['target_count'] : '' }}"
                                class="gc-input"
                                placeholder="{{ $lot['appointment_targets']['contact']['default_target_count'] ?? 0 }}"
                            >
                            <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">
                                Laisser vide pour revenir à l’objectif calculé automatiquement : {{ $lot['appointment_targets']['contact']['default_target_count'] ?? 0 }}.
                            </p>
                        </div>
                    @endif

                    <div class="flex justify-end gap-2 border-t pt-4" style="border-color:var(--gc-border);">
                        <button id="lot-appointment-targets-cancel" type="button" class="gc-btn-soft">Annuler</button>
                        <button type="submit" class="gc-btn-primary">Enregistrer</button>
                    </div>
                </form>
            </div>
        </div>

        <div id="lot-documents-modal" class="gc-modal hidden">
            <div class="gc-modal-panel gc-documents-modal-panel gc-lot-documents-wide">
                <div class="flex flex-col gap-4 border-b px-6 py-5 lg:flex-row lg:items-center lg:justify-between" style="border-color:var(--gc-border);">
                    <div class="max-w-3xl">
                        <p class="text-xs font-semibold uppercase tracking-[0.12em]" style="color:var(--gc-text-soft);">Documents du lot</p>
                        <h2 class="mt-1 text-2xl font-semibold" style="color:var(--gc-text);">Gérer les documents dossier par dossier</h2>
                        <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">{{ config('crm.v2_enabled') ? 'Ajoute les pièces au bon dossier. Elles restent accessibles depuis le dossier natif et le rendez-vous, sans duplication.' : 'Ajoute les pièces au bon dossier. Les documents suivront automatiquement le RDV physique vers Cofrac.' }}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-3">
                        <span id="lot-documents-counter" class="inline-flex h-10 items-center rounded-full px-4 text-sm font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">0 / 0</span>
                        <button id="lot-documents-close" type="button" class="gc-btn-soft inline-flex h-10 items-center justify-center px-4">Fermer</button>
                    </div>
                </div>

                <div class="grid min-h-0 flex-1 grid-cols-1 gap-0 overflow-hidden lg:grid-cols-[320px_minmax(0,1fr)]">
                    <aside class="flex min-h-0 flex-col border-b p-5 lg:border-b-0 lg:border-r" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                        <div class="space-y-4">
                            <div>
                                <label class="gc-label" for="lot_documents_search">Rechercher un dossier</label>
                                <input id="lot_documents_search" type="search" class="gc-input h-11" placeholder="Client, site, adresse, référence...">
                            </div>

                            <div class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                                <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Navigation</p>
                                <p id="lot-documents-status" class="mt-2 min-h-[40px] text-sm leading-5" style="color:var(--gc-text-soft);">Ouvre la modale pour charger les dossiers.</p>
                                <div class="mt-4 grid grid-cols-2 gap-2">
                                    <button id="lot-documents-prev" type="button" class="gc-btn-soft inline-flex h-11 items-center justify-center gap-2" disabled>
                                        <span aria-hidden="true">←</span>
                                        Précédent
                                    </button>
                                    <button id="lot-documents-next" type="button" class="gc-btn-primary inline-flex h-11 items-center justify-center gap-2" disabled>
                                        Suivant
                                        <span aria-hidden="true">→</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="mt-auto hidden rounded-2xl border p-4 text-sm lg:block" style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text-soft);">
                            <p class="font-semibold" style="color:var(--gc-text);">Flux rapide</p>
                            <p class="mt-1">Dépose les fichiers, ajuste le nom et la visibilité, puis passe au dossier suivant.</p>
                        </div>
                    </aside>

                    <section class="min-h-0 overflow-y-auto p-5 lg:p-6" style="background:var(--gc-panel-muted);">
                        <div id="lot-documents-empty" class="flex min-h-[540px] items-center justify-center text-center">
                            <div class="max-w-sm rounded-3xl border bg-white p-8 shadow-sm" style="border-color:var(--gc-border);">
                                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl" style="background:var(--gc-accent-soft);color:var(--gc-text);">
                                    <span class="text-2xl" aria-hidden="true">↑</span>
                                </div>
                                <p class="mt-4 text-lg font-semibold" style="color:var(--gc-text);">Aucun dossier chargé</p>
                                <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">Lance une recherche ou rouvre la modale pour charger les dossiers du lot.</p>
                            </div>
                        </div>

                        <div id="lot-documents-card" class="hidden">
                            <div class="overflow-hidden rounded-[1.5rem] border bg-white shadow-sm" style="border-color:var(--gc-border);">
                                <div class="border-b bg-white p-5" style="border-color:var(--gc-border);">
                                    <div class="flex flex-col gap-4 xl:flex-row xl:items-start xl:justify-between">
                                        <div class="min-w-0">
                                            <p id="lot-documents-card-reference" class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);"></p>
                                            <h3 id="lot-documents-card-title" class="mt-1 truncate text-2xl font-semibold" style="color:var(--gc-text);"></h3>
                                            <p id="lot-documents-card-subtitle" class="mt-2 text-sm" style="color:var(--gc-text-soft);"></p>
                                        </div>
                                        <span id="lot-documents-card-status" class="inline-flex w-fit shrink-0 items-center rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                                    </div>
                                    <dl id="lot-documents-card-infos" class="mt-5 grid grid-cols-1 gap-3 text-sm md:grid-cols-2 xl:grid-cols-4"></dl>
                                </div>

                                <div class="grid grid-cols-1 gap-0 xl:grid-cols-[minmax(0,1fr)_420px]">
                                    <section class="min-w-0 border-b p-5 xl:border-b-0 xl:border-r" style="border-color:var(--gc-border);">
                                        <div class="flex items-center justify-between gap-3">
                                            <div>
                                                <h4 class="text-lg font-semibold" style="color:var(--gc-text);">Documents du dossier</h4>
                                                <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Ce qui est déjà rattaché localement ou envoyé à Cofrac.</p>
                                            </div>
                                            <span id="lot-documents-card-doc-count" class="inline-flex h-8 min-w-8 items-center justify-center rounded-full px-3 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">0</span>
                                        </div>
                                        <div id="lot-documents-card-list" class="mt-4 space-y-3"></div>
                                    </section>

                                    <section class="p-5" style="background:var(--gc-panel-muted);">
                                        <h4 class="text-lg font-semibold" style="color:var(--gc-text);">Ajouter des documents</h4>
                                        <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Choisis le nom à appliquer aux fichiers de cet ajout.</p>
                                        <label class="mt-3 block"><span class="gc-label">Type de document</span>
                                            <select id="lot-documents-kind" class="gc-input" data-searchable>
                                                <option value="">Choisir un type</option>
                                                @foreach (['Devis', 'Facture', 'AH', 'CDC', 'Calepinage', 'Audit', 'NDD', 'Autre'] as $name)
                                                    <option>{{ $name }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label id="lot-documents-custom-wrap" class="mt-2 block" hidden><span class="gc-label">Nom du document</span><input id="lot-documents-custom-name" class="gc-input" maxlength="255"></label>
                                        <div id="lot-documents-dropzone" class="gc-document-dropzone mt-4 flex min-h-[170px] cursor-pointer flex-col items-center justify-center rounded-3xl border-2 border-dashed p-6 text-center transition">
                                            <div class="flex h-12 w-12 items-center justify-center rounded-2xl" style="background:var(--gc-accent-soft);color:var(--gc-text);">
                                                <span class="text-xl" aria-hidden="true">+</span>
                                            </div>
                                            <p class="mt-3 font-semibold" style="color:var(--gc-text);">Dépose les fichiers ici</p>
                                            <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">ou clique pour sélectionner plusieurs fichiers</p>
                                            <input id="lot_documents_file_input" type="file" class="hidden" multiple accept=".jpg,.jpeg,.png,.webp,.heic,.heif,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt">
                                        </div>
                                        <form id="lot-documents-upload-form" class="mt-4 hidden space-y-3">
                                            <div id="lot-documents-upload-list" class="space-y-3"></div>
                                            <x-document-upload-progress />
                                            <button id="lot-documents-upload-submit" type="submit" class="gc-btn-primary inline-flex h-11 w-full items-center justify-center">Ajouter au dossier</button>
                                        </form>
                                        <p id="lot-documents-upload-status" class="mt-3 hidden text-sm"></p>
                                    </section>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        @php
            $formatRate = fn ($value): string => number_format((float) $value, 2, ',', ' ');
            $satisfactionCharts = collect($lot['satisfaction_charts'] ?? [])->values();
            $dissatisfactionCharts = collect($lot['dissatisfaction_charts'] ?? [])->values();
            $summaryCharts = $satisfactionCharts->concat($dissatisfactionCharts)->values();
            $physicalAppointmentTarget = $lot['appointment_targets']['physical'] ?? [
                'enabled' => false,
                'completed_count' => 0,
                'target_count' => 0,
                'percentage' => 0,
                'is_manual' => false,
            ];
            $contactAppointmentTarget = $lot['appointment_targets']['contact'] ?? [
                'enabled' => false,
                'completed_count' => 0,
                'target_count' => 0,
                'percentage' => 0,
                'is_manual' => false,
            ];
        @endphp

        <section class="grid grid-cols-1 gap-3 md:grid-cols-2 {{ $lot['is_hybrid'] ? 'xl:grid-cols-4' : 'xl:grid-cols-3' }}">
            <article class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Dossiers</p>
                <p class="mt-2 text-2xl font-semibold" style="color:var(--gc-text);">{{ $lot['processed_count'] }} / {{ $lot['appointments_count'] }}</p>
                <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">traités / total</p>
                @if (($lot['stats_excluded_count'] ?? 0) > 0)
                    <p class="mt-1 text-xs" style="color:#991b1b;">{{ $lot['stats_excluded_count'] }} hors statistiques</p>
                @endif
            </article>
            <article class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Réception du lot</p>
                <p class="mt-2 text-2xl font-semibold" style="color:var(--gc-text);">{{ $lot['received_at_formatted'] ?: '-' }}</p>
                <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">date de réception</p>
            </article>
            <article class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                <div class="flex items-start justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">RDV physiques</p>
                    @if ($physicalAppointmentTarget['enabled'])
                        <button type="button" class="lot-appointment-targets-open inline-flex h-7 w-7 items-center justify-center rounded-full border text-sm font-semibold transition hover:shadow-sm" style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text);" aria-label="Modifier l’objectif de RDV physiques">+</button>
                    @endif
                </div>
                <p class="mt-2 text-2xl font-semibold" style="color:var(--gc-text);">{{ $physicalAppointmentTarget['completed_count'] }} / {{ $physicalAppointmentTarget['target_count'] }}</p>
                <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100">
                    <div class="h-full rounded-full" style="width:{{ $physicalAppointmentTarget['percentage'] }}%;background:#15803d;"></div>
                </div>
                @if ($physicalAppointmentTarget['is_manual'])
                    <p class="mt-1 text-xs" style="color:#15803d;">objectif manuel</p>
                @endif
            </article>
            <article class="rounded-2xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                <div class="flex items-start justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Contacts traités</p>
                    @if ($contactAppointmentTarget['enabled'])
                        <button type="button" class="lot-appointment-targets-open inline-flex h-7 w-7 items-center justify-center rounded-full border text-sm font-semibold transition hover:shadow-sm" style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text);" aria-label="Modifier l’objectif de contacts">+</button>
                    @endif
                </div>
                <p class="mt-2 text-2xl font-semibold" style="color:var(--gc-text);">{{ $contactAppointmentTarget['completed_count'] }} / {{ $contactAppointmentTarget['target_count'] }}</p>
                <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100">
                    <div class="h-full rounded-full" style="width:{{ $contactAppointmentTarget['percentage'] }}%;background:#0369a1;"></div>
                </div>
                @if ($contactAppointmentTarget['is_manual'])
                    <p class="mt-1 text-xs" style="color:#0369a1;">objectif manuel</p>
                @endif
            </article>
        @if ($lot['is_hybrid'])
        </section>

        <section class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
        @endif
            @foreach ($summaryCharts as $chart)
                @php
                    $isDissatisfactionChart = str_contains((string) ($chart['key'] ?? ''), 'dissatisfaction');
                @endphp
                <article
                    class="rounded-2xl border p-4"
                    style="{{ $isDissatisfactionChart ? 'border-color:#fecaca;background:#fff1f2;' : 'border-color:#bbf7d0;background:#f0fdf4;' }}"
                >
                    <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:{{ $isDissatisfactionChart ? '#991b1b' : '#166534' }};">{{ $chart['label'] }}</p>
                    <p class="mt-2 text-2xl font-semibold" style="color:{{ $isDissatisfactionChart ? '#991b1b' : '#166534' }};">{{ $chart['display'] }}</p>
                    @if ($isDissatisfactionChart)
                        <p class="mt-1 text-xs" style="color:#7f1d1d;">
                            {{ $chart['dissatisfied_count'] }} / {{ $chart['processed_count'] }} dossier(s) traité(s)
                        </p>
                    @else
                        <p class="mt-1 text-xs" style="color:#14532d;">
                            {{ $chart['satisfied_count'] }} / {{ $chart['target_count'] }} satisfaisant(s)
                        </p>
                        <p class="mt-1 text-xs font-semibold" style="color:#166534;">
                            Cible satisfaction : {{ $chart['target_percentage_display'] }}
                        </p>
                        @if (($chart['unsatisfied_count'] ?? 0) > 0)
                            <p class="mt-1 text-xs" style="color:#991b1b;">{{ $chart['unsatisfied_count'] }} non satisfaisant(s)</p>
                        @endif
                    @endif
                </article>
            @endforeach
        </section>

        @php
            $chartItems = $satisfactionCharts;
        @endphp

        <section class="grid grid-cols-1 gap-4 {{ $chartItems->count() > 1 ? 'xl:grid-cols-2' : '' }}">
            @foreach ($chartItems as $chart)
                @php
                    $targetCount = max(0, (int) ($chart['target_count'] ?? 0));
                    $satisfiedCount = max(0, (int) ($chart['satisfied_count'] ?? 0));
                    $unsatisfiedCount = max(0, (int) ($chart['unsatisfied_count'] ?? 0));
                    $satisfactionAnsweredCount = max(0, (int) ($chart['answered_count'] ?? min($targetCount, $satisfiedCount + $unsatisfiedCount)));
                    $usesManualTarget = (bool) ($chart['is_manual_target'] ?? false);
                    $satisfiedShare = (float) (
                        $usesManualTarget
                            ? ($chart['target_satisfied_share'] ?? $chart['satisfied_share'] ?? 0)
                            : ($chart['satisfied_share'] ?? ($targetCount > 0 ? min(100, round(($satisfiedCount / $targetCount) * 100, 2)) : 0))
                    );
                    $answeredShare = (float) (
                        $usesManualTarget
                            ? ($chart['target_answered_share'] ?? $chart['answered_share'] ?? 0)
                            : ($chart['answered_share'] ?? ($targetCount > 0 ? min(100, round(($satisfactionAnsweredCount / $targetCount) * 100, 2)) : 0))
                    );
                @endphp
                <article class="gc-card p-5">
                    <div class="flex flex-col gap-5 md:flex-row md:items-center">
                        <div
                            class="lot-chart-ring shrink-0"
                            style="--satisfied:{{ $satisfiedShare }};--answered:{{ $answeredShare }};"
                            aria-label="{{ $satisfiedCount }} satisfaisant(s), {{ $unsatisfiedCount }} non satisfaisant(s)"
                        >
                            <span>{{ $chart['display'] }}</span>
                        </div>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">{{ $chart['label'] ?? 'Lot' }}</p>
                            <h2 class="mt-1 text-lg font-semibold" style="color:var(--gc-text);">{{ $chart['detail'] ?? 'Suivi du lot' }}</h2>
                            <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">
                                {{ $satisfactionAnsweredCount }} réponse(s) de satisfaction sur {{ $chart['total_count'] ?? $lot['appointments_count'] }} dossier(s) du lot.
                            </p>
                            <p class="mt-1 text-sm font-semibold" style="color:#166534;">
                                Cible satisfaction : {{ $chart['target_percentage_display'] }} · objectif {{ $targetCount }} dossier(s)
                            </p>
                            @if ($chart['is_manual_target'] ?? false)
                                <p class="mt-1 text-xs font-semibold" style="color:#15803d;">objectif RDV manuel</p>
                            @endif
                            <div class="mt-3 flex flex-wrap gap-2 text-xs font-semibold">
                                <span class="inline-flex items-center gap-2 rounded-full px-3 py-1" style="background:#dcfce7;color:#166534;">
                                    <span class="h-2 w-2 rounded-full" style="background:#16a34a;"></span>
                                    {{ $satisfiedCount }} satisfaisant(s)
                                </span>
                                <span class="inline-flex items-center gap-2 rounded-full px-3 py-1" style="background:#fee2e2;color:#991b1b;">
                                    <span class="h-2 w-2 rounded-full" style="background:#dc2626;"></span>
                                    {{ $unsatisfiedCount }} non satisfaisant(s)
                                </span>
                                @if (($chart['remaining_count'] ?? 0) > 0)
                                    <span class="inline-flex items-center gap-2 rounded-full px-3 py-1" style="background:#f1f5f9;color:#475569;">
                                        <span class="h-2 w-2 rounded-full" style="background:#cbd5e1;"></span>
                                        {{ $chart['remaining_count'] }} en attente
                                    </span>
                                @endif
                            </div>
                        </div>
                    </div>
                </article>
            @endforeach
        </section>

        <section class="gc-card overflow-hidden">
            <div class="border-b p-5" style="border-color:var(--gc-border);">
                <div class="flex flex-col gap-2 md:flex-row md:items-start md:justify-between">
                    <div>
                        <p class="text-sm" style="color:var(--gc-text-soft);">Suivi du lot</p>
                        <h2 class="text-lg font-semibold" style="color:var(--gc-text);">Dossiers du fichier</h2>
                    </div>
                    <p data-ajax-results="count" class="text-sm" style="color:var(--gc-text-soft);">
                        {{ $appointments->total() }} dossier(s) affiché(s)
                        @if ($appointments->total() !== $lot['appointments_count'])
                            sur {{ $lot['appointments_count'] }}
                        @endif
                    </p>
                </div>
            </div>

            <form data-ajax-filters id="manager-lot-appointment-filters-form" method="GET" action="{{ route('manager.lots.show', $lot['id']) }}" class="border-b p-4 md:p-5" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                <div class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-6 xl:grid-cols-12 xl:items-end">
                    <label class="block md:col-span-2 lg:col-span-3 xl:col-span-3">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Recherche</span>
                        <input
                            id="appointment_q"
                            name="appointment_q"
                            type="search"
                            value="{{ $appointmentFilters['appointment_q'] }}"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                            placeholder="Client, site, téléphone, adresse, référence..."
                        >
                    </label>

                    <label class="block lg:col-span-1 xl:col-span-2">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">État du traitement</span>
                        <select
                            id="appointment_status" data-filter-options name="appointment_status"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                        >
                            <option value="">Tous les statuts</option>
                            @foreach ($lotAppointmentStatuses as $status => $label)
                                <option value="{{ $status }}" @selected($appointmentFilters['appointment_status'] === $status)>{{ $label }} ({{ $appointmentCounts['status'][$status] ?? 0 }})</option>
                            @endforeach
                        </select>
                    </label>

                    @if (config('crm.v2_enabled'))
                        <label class="block lg:col-span-1 xl:col-span-2">
                            <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Statut du dossier</span>
                            <select class="gc-input mt-2" id="appointment_dossier_status" data-filter-options name="appointment_dossier_status">
                                <option value="">Tous les statuts CRM</option>
                                @foreach ($lotDossierStatuses as $key => $state)
                                    <option value="{{ $key }}" @selected($appointmentFilters['appointment_dossier_status'] === $key)>{{ $state['label'] }} ({{ $appointmentCounts['dossier_status'][$key] ?? 0 }})</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="block lg:col-span-1 xl:col-span-2">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Traitement</span>
                        <select
                            id="appointment_processing" data-filter-options name="appointment_processing"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                        >
                            <option value="">Tous les traitements</option>
                            @foreach ($lotAppointmentProcessingFilters as $processing => $label)
                                <option value="{{ $processing }}" @selected($appointmentFilters['appointment_processing'] === $processing)>{{ $label }} ({{ $appointmentCounts['processing'][$processing] ?? 0 }})</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="block lg:col-span-1 xl:col-span-2">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Résultat</span>
                        <select
                            id="appointment_satisfaction" data-filter-options name="appointment_satisfaction"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                        >
                            <option value="">Tous les résultats</option>
                            @foreach ($lotAppointmentSatisfactionFilters as $satisfaction => $label)
                                <option value="{{ $satisfaction }}" @selected($appointmentFilters['appointment_satisfaction'] === $satisfaction)>{{ $label }} ({{ $appointmentCounts['satisfaction'][$satisfaction] ?? 0 }})</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="block lg:col-span-1 xl:col-span-1">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Global +</span>
                        <select
                            id="appointment_global_plus" data-filter-options name="appointment_global_plus"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                        >
                            <option value="">Tous</option>
                            @foreach ($lotAppointmentGlobalPlusFilters as $globalPlus => $label)
                                <option value="{{ $globalPlus }}" @selected($appointmentFilters['appointment_global_plus'] === $globalPlus)>{{ $label }} ({{ $appointmentCounts['global_plus'][$globalPlus] ?? 0 }})</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="block lg:col-span-1 xl:col-span-1">
                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Lignes</span>
                        <select
                            id="lot_appointment_per_page"
                            name="per_page"
                            class="mt-2 w-full rounded-2xl border px-4 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                            style="border-color:var(--gc-border);color:var(--gc-text);"
                        >
                            @foreach ($lotAppointmentPerPageOptions as $perPage => $label)
                                <option value="{{ $perPage }}" @selected((int) $appointmentFilters['per_page'] === (int) $perPage)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>

                    <a href="{{ route('manager.lots.show', $lot['id']) }}" class="gc-btn-soft min-h-[42px] justify-center self-end md:col-span-2 lg:col-span-2 xl:col-span-1">
                        Réinitialiser
                    </a>
                </div>
                <p class="mt-3 text-xs" style="color:var(--gc-text-soft);">Les filtres se mettent à jour automatiquement.</p>
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer font-semibold">Colonnes du fichier</summary>
                    <div class="mt-2 flex flex-wrap gap-3">
                        @foreach (['D', 'E', 'F', 'H', 'J', 'K', 'L', 'M'] as $column)
                            <label class="inline-flex items-center gap-1"><input type="checkbox" data-lot-toggle-column="{{ $column }}" checked>{{ $column }}</label>
                        @endforeach
                    </div>
                </details>
            </form>

            <div data-ajax-results="rows">
            @php
                $lotFileColumnFields = [
                    'internal_reference', 'customer_last_name', 'customer_first_name',
                    'address', 'postal_code', 'city', 'customer_phone', 'customer_email',
                    'company_name', 'beneficiary_address', 'beneficiary_postal_code',
                    'beneficiary_city', 'installer_siren', 'installer_name',
                ];
            @endphp
            <p id="lot-dossiers-table-help" class="px-5 pb-3 text-xs" style="color:var(--gc-text-soft);">
                Colonnes A à N dans le même ordre que le fichier Excel. Fais défiler horizontalement pour voir toutes les données et le suivi du dossier.
            </p>
            <div class="overflow-x-auto" role="region" aria-label="Dossiers du lot" tabindex="0">
                <table id="lot-dossiers-table" aria-describedby="lot-dossiers-table-help" class="min-w-full divide-y text-sm" style="border-color:var(--gc-border);">
                    <thead style="background:var(--gc-panel-muted);color:var(--gc-text-soft);">
                        <tr>
                            <th scope="col" class="sticky left-0 z-10 px-4 py-3 text-left font-semibold" style="background:var(--gc-panel-muted);">Action</th>
                            <th scope="col" class="px-4 py-3 text-left font-semibold">Ligne</th>
                            @foreach ($lotFileColumnFields as $columnIndex => $field)
                                <th scope="col" data-lot-file-column="{{ chr(65 + $columnIndex) }}" class="min-w-[180px] max-w-[260px] px-4 py-3 text-left align-top font-semibold">
                                    <span class="mb-1 block text-xs font-medium" style="color:var(--gc-text-soft);">{{ chr(65 + $columnIndex) }}</span>
                                    {{ preg_replace('/ 2$/', '', \App\Services\LotTemplateMapper::HEADERS[$columnIndex]) }}
                                </th>
                            @endforeach
                            <th scope="col" class="min-w-[200px] px-4 py-3 text-left font-semibold">Traitement</th>
                            <th scope="col" class="min-w-[175px] px-4 py-3 text-left font-semibold">Statut du dossier</th>
                            <th scope="col" class="px-4 py-3 text-left font-semibold">Résultat</th>
                            <th scope="col" class="px-4 py-3 text-center font-semibold">Global +</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y" style="border-color:var(--gc-border);">
                        @if ($lot['appointments']->isEmpty())
                            <tr>
                                <td colspan="{{ count($lotFileColumnFields) + 6 }}" class="px-4 py-10 text-center" style="color:var(--gc-text-soft);">
                                    Aucun dossier ne correspond aux filtres.
                                </td>
                            </tr>
                        @else
                            @foreach ($lot['appointments'] as $appointment)
                            @php
                                $resultLabel = match (true) {
                                    $appointment['excluded_from_lot_stats'] => 'Sorti des statistiques',
                                    $appointment['contact_satisfaction'] === true => 'Contact satisfaisant',
                                    $appointment['contact_satisfaction'] === false => 'Contact non satisfaisant',
                                    $appointment['physical_satisfaction'] === true => 'Physique satisfaisant',
                                    $appointment['physical_satisfaction'] === false => 'Physique non satisfaisant',
                                    $appointment['is_placed'] => 'RDV physique placé',
                                    $appointment['is_contact_processed'] => 'Contact traité',
                                    default => 'En attente',
                                };
                                $rowTone = match (true) {
                                    ($appointment['dossier_status']['key'] ?? null) === 'problem' => 'problem',
                                    $appointment['is_placed'] => 'placed',
                                    $appointment['contact_satisfaction'] === false || $appointment['physical_satisfaction'] === false => 'unsatisfied',
                                    $appointment['contact_satisfaction'] === true || $appointment['physical_satisfaction'] === true => 'satisfied',
                                    default => null,
                                };
                                $globalPlusMeta = match (true) {
                                    $appointment['global_plus_processing'] ?? false => ['background' => '#e0f2fe', 'color' => '#075985'],
                                    in_array($appointment['global_plus_status'] ?? null, ['appointment_failed', 'appointment_sent'], true) => ['background' => '#fef3c7', 'color' => '#92400e'],
                                    filled($appointment['global_plus_demand_id'] ?? null) => ['background' => '#dcfce7', 'color' => '#166534'],
                                    filled($appointment['global_plus_error_message'] ?? null) => ['background' => '#fee2e2', 'color' => '#991b1b'],
                                    $appointment['added_to_global_plus'] => ['background' => '#fef3c7', 'color' => '#92400e'],
                                    default => ['background' => 'var(--gc-accent-soft)', 'color' => 'var(--gc-text-soft)'],
                                };
                            @endphp
                            <tr
                                @class([
                                    'lot-appointment-row transition' => true,
                                    'hover:bg-[color:var(--gc-accent-soft)]' => $rowTone !== 'problem',
                                    'bg-emerald-50/70' => $rowTone === 'satisfied',
                                    'bg-rose-50/80' => $rowTone === 'unsatisfied',
                                    'bg-orange-200 hover:bg-orange-300' => $rowTone === 'problem',
                                    'bg-yellow-50' => $rowTone === 'placed',
                                    'opacity-60' => $appointment['excluded_from_lot_stats'],
                                ])
                                data-lot-appointment-row
                                data-lot-appointment-id="{{ $appointment['id'] }}"
                            >
                                <td class="sticky left-0 z-10 whitespace-nowrap bg-inherit px-4 py-3" style="background:{{ $rowTone === 'satisfied' ? '#ecfdf5' : ($rowTone === 'unsatisfied' ? '#fff1f2' : '#ffffff') }};">
                                    <button
                                        type="button"
                                        class="lot-appointment-detail-trigger inline-flex h-9 w-9 items-center justify-center rounded-xl border transition hover:shadow-sm"
                                        style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text);"
                                        data-lot-appointment-id="{{ $appointment['id'] }}"
                                        title="Voir le détail"
                                        aria-label="Voir le détail du dossier"
                                    >
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <path d="M2.75 12s3.25-6.25 9.25-6.25S21.25 12 21.25 12 18 18.25 12 18.25 2.75 12 2.75 12Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            <path d="M12 14.75A2.75 2.75 0 1 0 12 9.25a2.75 2.75 0 0 0 0 5.5Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </button>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3" style="color:var(--gc-text-soft);">{{ $appointment['row_number'] ?: '-' }}</td>
                                @foreach ($lotFileColumnFields as $columnIndex => $field)
                                    <td data-lot-file-column="{{ chr(65 + $columnIndex) }}" data-lot-file-field="{{ $field }}" class="min-w-[180px] max-w-[260px] break-words px-4 py-3" style="color:var(--gc-text);">{{ filled($appointment[$field] ?? null) ? $appointment[$field] : '-' }}</td>
                                @endforeach
                                <td class="min-w-[200px] px-4 py-3">
                                    @if ($appointment['engagement_date'])
                                        <p class="mb-1 text-xs">Devis : {{ date('d/m/Y', strtotime($appointment['engagement_date'])) }} · {{ $appointment['variant_name'] }}</p>
                                    @endif
                                    <span class="inline-flex whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">
                                        {{ $appointment['status_label'] }}
                                    </span>
                                    @if ($appointment['excluded_from_lot_stats'])
                                        <span class="mt-2 inline-flex rounded-full px-3 py-1 text-xs font-semibold" style="background:#fee2e2;color:#991b1b;">
                                            Hors stats
                                        </span>
                                    @endif
                                    @if ($appointment['placed_technician_name'])
                                        <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">{{ $appointment['placed_technician_name'] }}</p>
                                    @endif
                                    @if ($appointment['placed_at'])<p class="mt-1 whitespace-nowrap text-xs">{{ $appointment['placed_at']->format('d/m/Y à H:i') }}</p>@endif
                                </td>
                                <td class="px-4 py-3 font-semibold">{{ $appointment['dossier_status']['label'] ?? '—' }}</td>
                                <td class="min-w-[180px] px-4 py-3" style="color:var(--gc-text);">
                                    {{ $resultLabel }}
                                    @if ($appointment['inspected_on'])<p class="mt-1 text-xs">Visite : {{ $appointment['inspected_on'] }}</p>@endif
                                    @if ($appointment['post_visit_outcome'])
                                        <p class="mt-1 text-xs"><x-report-outcome :outcome="$appointment['post_visit_outcome']" /> ({{ $appointment['post_visit_validation'] }})</p>
                                    @endif
                                    @if ($appointment['report_url'])<a class="gc-link mt-1 inline-block" href="{{ $appointment['report_url'] }}" target="_blank" rel="noopener">Ouvrir le rapport</a>@endif
                                    @if ($appointment['can_update_visits'])
                                        <p class="mt-1 text-xs" style="color:var(--gc-text-soft);" data-lot-appointment-portes="{{ $appointment['id'] }}">
                                            Portes : {{ $appointment['unsuccessful_visits_count'] ?? 0 }}
                                        </p>
                                    @endif
                                    @if ($appointment['contact_processed_at'])
                                        <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">
                                            {{ $appointment['contact_processed_at']->format('d/m/Y H:i') }}
                                            @if ($appointment['contact_processed_by_name'])
                                                · {{ $appointment['contact_processed_by_name'] }}
                                            @endif
                                        </p>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-center">
                                    <span
                                        class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                        data-lot-appointment-global-plus-badge="{{ $appointment['id'] }}"
                                        style="background:{{ $globalPlusMeta['background'] }};color:{{ $globalPlusMeta['color'] }};"
                                    >
                                        {{ $appointment['global_plus_status_label'] }}
                                    </span>
                                    @if ($appointment['global_plus_demand_id'])
                                        <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Réf. {{ $appointment['global_plus_demand_id'] }}</p>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>

            @if ($appointments->hasPages())
                <div class="border-t px-5 py-4" style="border-color:var(--gc-border);">
                    {{ $appointments->links() }}
                </div>
            @endif
            </div>
        </section>

        <div data-ajax-results="row-data">
        @foreach ($lot['appointments'] as $appointment)
            <script type="application/json" data-lot-appointment-json="{{ $appointment['id'] }}">
                @json($appointment)
            </script>
        @endforeach
    </div>
    </div>

    <div id="lot-physical-detail-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p class="text-sm" style="color:var(--gc-text-soft);">Détail physique</p>
                    <h2 id="lot-physical-detail-title" class="text-xl font-semibold" style="color:var(--gc-text);"></h2>
                    <p id="lot-physical-detail-subtitle" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>
                    @if (config('crm.v2_enabled'))<a id="lot-physical-post-visit" class="mt-2 hidden text-sm font-semibold underline">Documents de visite et rapports</a>@endif
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <button id="lot-physical-detail-edit" type="button" class="gc-btn-soft">Modifier</button>
                    <button id="lot-physical-detail-close" type="button" class="gc-link">Fermer</button>
                </div>
            </div>
            <dl class="gc-appointment-info-grid border-b border-slate-200 px-5 py-3" data-lot-imported-fields></dl>

            <div class="gc-appointment-modal-body">
                <section class="gc-appointment-modal-map-pane space-y-4">
                    <section class="gc-appointment-section">
                        <div class="mb-3">
                            <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="location" />Localisation</h3>
                            <p id="lot-physical-detail-map-status" class="gc-appointment-section-subtitle">Chargement du point GPS...</p>
                        </div>
                        <div id="lot-physical-detail-map" class="gc-appointment-modal-map overflow-hidden rounded-2xl border bg-white" style="border-color:var(--gc-border);"></div>
                        <p class="gc-appointment-modal-map-note">Carte libre : zoom, déplacement et vérification du point Mapbox.</p>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="document" />Documents</h3>
                            <span id="lot-physical-documents-count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">0</span>
                        </div>
                        <div id="lot-physical-documents-list" class="mt-3 space-y-2"></div>
                        <div id="lot-physical-documents-dropzone" class="gc-document-dropzone mt-4 rounded-2xl border-2 border-dashed p-4 text-center transition">
                            <p class="text-sm font-semibold" style="color:var(--gc-text);">Déposer ou choisir des fichiers</p>
                            <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">{{ config('crm.v2_enabled') ? 'Stockage privé dans TechCalendar, sans envoi vers Cofrac.' : 'Ils partiront vers Cofrac dès que possible.' }}</p>
                            <input id="lot_physical_documents_file_input" type="file" class="hidden" multiple accept=".jpg,.jpeg,.png,.webp,.heic,.heif,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt">
                        </div>
                        <form id="lot-physical-documents-upload-form" class="mt-3 hidden space-y-3">
                            <div id="lot-physical-documents-upload-list" class="space-y-2"></div>
                            <x-document-upload-progress />
                            <button id="lot-physical-documents-upload-submit" type="submit" class="gc-btn-primary w-full justify-center">Ajouter les documents</button>
                        </form>
                        <p id="lot-physical-documents-upload-status" class="mt-3 hidden text-sm"></p>
                    </section>
                </section>

                <section class="gc-appointment-modal-info-pane space-y-4">
                    <section class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="appointments" />Informations du RDV</h3>
                        <dl id="lot-physical-detail-infos" class="gc-appointment-info-grid mt-4"></dl>
                    </section>
                    @if(config('crm.v2_enabled'))<section id="lot-physical-follow-up" class="gc-appointment-section"></section>@endif

                    <section class="gc-appointment-section gc-appointment-section-muted">
                        <form id="lot-physical-visits-form" class="space-y-3">
                            <div>
                                <label class="gc-label" for="lot_physical_unsuccessful_visits_count">Nombre de portes</label>
                                <input id="lot_physical_unsuccessful_visits_count" type="number" min="0" max="65535" step="1" class="gc-input" />
                                <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Nombre de déplacements effectués sans aboutir.</p>
                            </div>
                            <p id="lot-physical-visits-status" class="hidden text-sm"></p>
                            <button id="lot-physical-visits-submit" type="submit" class="gc-btn-primary w-full justify-center disabled:cursor-not-allowed disabled:opacity-50">
                                Enregistrer les portes
                            </button>
                        </form>

                        <div id="lot-physical-tracking-link-wrap" class="mt-4 hidden">
                            <a id="lot-physical-tracking-link" href="#" class="gc-btn-soft w-full justify-center">Voir dans la gestion des RDV</a>
                        </div>
                    </section>

                    <div id="lot-physical-global-host" class="contents"></div>
                    <section id="lot-physical-global-plus-card" class="gc-appointment-section">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="services" />Global+</h3>
                                <p id="lot-physical-global-plus-summary" class="gc-appointment-section-subtitle"></p>
                            </div>
                            <span id="lot-physical-global-plus-badge" class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold"></span>
                        </div>
                        <p id="lot-physical-global-plus-error" class="mt-2 hidden text-sm" style="color:#be123c;"></p>
                        <div class="mt-3 grid gap-2">
                            <button id="lot-physical-global-plus-open" type="button" class="gc-btn-primary w-full justify-center disabled:cursor-not-allowed disabled:opacity-50">
                                Ajouter à Global+
                            </button>
                            <button id="lot-physical-global-plus-sync-documents" type="button" class="gc-btn-soft hidden w-full justify-center disabled:cursor-not-allowed disabled:opacity-50">
                                Synchroniser les documents
                            </button>
                        </div>
                        <button id="lot-physical-global-plus-manual" type="button" class="gc-btn-secondary mt-2 hidden">Marquer comme ajouté à la main</button>
                        <form id="lot-physical-global-plus-form" class="mt-4 hidden space-y-3 rounded-2xl border bg-white p-3" style="border-color:var(--gc-border);">
                            <p id="lot-physical-global-plus-form-status" class="hidden text-sm"></p>
                            <div>
                                <label class="gc-label" for="lot_physical_global_plus_client">Délégataire / client Global+</label>
                                <select id="lot_physical_global_plus_client" class="gc-input" required>
                                    <option value="">Choisir le client Global+</option>
                                </select>
                                <p id="lot-physical-global-plus-delegataire" class="mt-1 text-sm font-semibold"></p>
                                <p id="lot-physical-global-plus-client-summary" class="mt-1 text-xs" style="color:var(--gc-text-soft);"></p>
                                <label id="lot-physical-global-plus-client-confirmation" class="mt-2 hidden items-start gap-2 text-sm">
                                    <input id="lot_physical_global_plus_client_confirmed" type="checkbox" class="mt-1" />
                                    <span>Je confirme que ce client Global+ correspond au délégataire du lot, et non au bénéficiaire ou à l’installateur.</span>
                                </label>
                            </div>
                            <div>
                                <label class="gc-label" for="lot_physical_global_plus_version">Prestation Global+</label>
                                <select id="lot_physical_global_plus_version" class="gc-input" required>
                                    <option value="">Chargement...</option>
                                </select>
                            </div>
                            <div class="rounded-2xl border px-3 py-2 text-sm" style="border-color:var(--gc-border);background:var(--gc-panel-muted);color:var(--gc-text-soft);">
                                <p class="font-semibold" style="color:var(--gc-text);">Technicien Global+ proposé</p>
                                <p id="lot-physical-global-plus-controller-summary" class="mt-1">Chargement...</p>
                                <label class="mt-3 block">
                                    <span class="gc-label">Technicien Global+</span>
                                    <select id="lot_physical_global_plus_controller_id" class="gc-input" required>
                                        <option value="">Chargement...</option>
                                    </select>
                                </label>
                            </div>
                            <div>
                                <label class="gc-label" for="lot_physical_global_plus_installer">Installateur Global+</label>
                                <select id="lot_physical_global_plus_installer" class="gc-input" data-global-plus-installer-select>
                                    <option value="">Chargement...</option>
                                </select>
                                <p id="lot-physical-global-plus-installer-hint" class="mt-1 text-xs" style="color:var(--gc-text-soft);">Si l’installateur n’est pas dans la liste, la saisie manuelle ci-dessous sera envoyée.</p>
                            </div>
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <label>
                                    <span class="gc-label">Installateur manuel</span>
                                    <input id="lot_physical_global_plus_installer_name" type="text" class="gc-input" data-global-plus-installer-field="name" />
                                </label>
                                <label>
                                    <span class="gc-label">SIREN</span>
                                    <input id="lot_physical_global_plus_installer_siren" type="text" class="gc-input" maxlength="20" inputmode="numeric" data-global-plus-installer-field="siren" />
                                </label>
                                <label>
                                    <span class="gc-label">Adresse installateur</span>
                                    <input id="lot_physical_global_plus_installer_address" type="text" class="gc-input" data-global-plus-installer-field="address" />
                                </label>
                                <label>
                                    <span class="gc-label">CP installateur</span>
                                    <input id="lot_physical_global_plus_installer_postal_code" type="text" class="gc-input" maxlength="20" data-global-plus-installer-field="postal_code" />
                                </label>
                                <label>
                                    <span class="gc-label">Ville installateur</span>
                                    <input id="lot_physical_global_plus_installer_city" type="text" class="gc-input" data-global-plus-installer-field="city" />
                                </label>
                                <label>
                                    <span class="gc-label">Téléphone installateur</span>
                                    <input id="lot_physical_global_plus_installer_phone" type="text" class="gc-input" data-global-plus-installer-field="phone" />
                                </label>
                            </div>
                            <x-global-plus-installer-lookup />
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <label>
                                    <span class="gc-label">Titre Global+</span>
                                    <input id="lot_physical_global_plus_title" type="text" class="gc-input" readonly />
                                </label>
                                <label>
                                    <span class="gc-label">Sous-titre Global+ (référence interne)</span>
                                    <input id="lot_physical_global_plus_sub_title" type="text" class="gc-input" placeholder="Référence non renseignée" readonly />
                                    <span id="lot_physical_global_plus_reference_hint" class="mt-1 block text-xs text-slate-600 empty:hidden"></span>
                                </label>
                            </div>
                            <label>
                                <span class="gc-label">Précarité</span>
                                <input id="lot_physical_global_plus_precariousness" type="number" min="0" max="10" step="1" class="gc-input" placeholder="Optionnel" />
                            </label>
                            <label class="inline-flex cursor-pointer items-center gap-2 rounded-2xl border px-3 py-2 text-sm font-semibold" style="border-color:var(--gc-border);color:var(--gc-text);">
                                <input id="lot_physical_global_plus_send_documents" type="checkbox" class="gc-check" checked>
                                Transmettre les documents du dossier
                            </label>
                            <p id="lot-physical-global-plus-submit-hint" class="text-sm text-slate-600" data-global-plus-submit-hint role="status" hidden></p>
                            <button id="lot-physical-global-plus-submit" type="submit" class="gc-btn-primary w-full justify-center disabled:cursor-not-allowed disabled:opacity-50" aria-describedby="lot-physical-global-plus-submit-hint" disabled>
                                Créer le dossier Global+
                            </button>
                        </form>
                    </section>

                    <section class="gc-appointment-section gc-appointment-section-muted">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="dashboard" />Statistiques du lot</h3>
                        <p id="lot-physical-stats-exclusion-status" class="mt-2 text-sm" style="color:var(--gc-text-soft);"></p>
                        <button id="lot-physical-stats-exclusion-toggle" type="button" class="gc-btn-soft mt-3 w-full justify-center">
                            Sortir des stats du lot
                        </button>
                    </section>

                    <section class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="tracking" />Remise à traiter</h3>
                        <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">
                            Remet le dossier en statut « ne pas placer » et supprime son état de traitement.
                        </p>
                        <p id="lot-physical-reset-processing-status" class="mt-2 text-sm" style="color:var(--gc-text-soft);"></p>
                        <button id="lot-physical-reset-processing" type="button" class="gc-btn-danger mt-3 w-full justify-center disabled:cursor-not-allowed disabled:opacity-50">
                            Remettre en non placé
                        </button>
                    </section>
                </section>
            </div>
        </div>
    </div>

    <div id="lot-contact-detail-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p class="text-sm" style="color:var(--gc-text-soft);">Détail contact</p>
                    <h2 id="lot-contact-detail-title" class="text-xl font-semibold" style="color:var(--gc-text);"></h2>
                    <p id="lot-contact-detail-subtitle" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <button id="lot-contact-detail-edit" type="button" class="gc-btn-soft">Modifier</button>
                    <button id="lot-contact-detail-close" type="button" class="gc-link">Fermer</button>
                </div>
            </div>

            <dl class="gc-appointment-info-grid border-b border-slate-200 px-5 py-3" data-lot-imported-fields></dl>
            <div class="gc-appointment-modal-body gc-appointment-modal-body-compact">
                <section class="gc-appointment-modal-map-pane space-y-4">
                    <section class="gc-appointment-section">
                        <div class="mb-3">
                            <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="location" />Localisation</h3>
                            <p id="lot-contact-detail-map-status" class="gc-appointment-section-subtitle">Chargement du point GPS...</p>
                        </div>
                        <div id="lot-contact-detail-map" class="gc-appointment-modal-map overflow-hidden rounded-2xl border bg-white" style="border-color:var(--gc-border);"></div>
                        <p class="gc-appointment-modal-map-note">Même en traitement contact, le point reste visible pour contrôler la donnée importée.</p>
                    </section>

                    <section class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="comment" />Commentaire</h3>
                        <p id="lot-contact-detail-comment" class="mt-2 whitespace-pre-line text-sm" style="color:var(--gc-text);"></p>
                    </section>
                </section>

                <section class="gc-appointment-modal-info-pane space-y-4">
                    <section class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="users" />Informations du contact</h3>
                        <dl id="lot-contact-detail-infos" class="gc-appointment-info-grid mt-4"></dl>
                    </section>
                    <div id="lot-contact-global-host" class="contents"></div>
                    @if(config('crm.v2_enabled'))<section id="lot-contact-follow-up" class="gc-appointment-section"></section>@endif

                    <section class="gc-appointment-section">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="document" />Documents</h3>
                        <span id="lot-contact-documents-count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">0</span>
                    </div>
                    <div id="lot-contact-documents-list" class="mt-3 space-y-2"></div>
                    <div id="lot-contact-documents-dropzone" class="gc-document-dropzone mt-4 rounded-2xl border-2 border-dashed p-4 text-center transition">
                        <p class="text-sm font-semibold" style="color:var(--gc-text);">Déposer ou choisir des fichiers</p>
                        <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Les documents seront conservés sur ce dossier.</p>
                        <input id="lot_contact_documents_file_input" type="file" class="hidden" multiple accept=".jpg,.jpeg,.png,.webp,.heic,.heif,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt">
                    </div>
                    <form id="lot-contact-documents-upload-form" class="mt-3 hidden space-y-3">
                        <div id="lot-contact-documents-upload-list" class="space-y-2"></div>
                        <x-document-upload-progress />
                        <button id="lot-contact-documents-upload-submit" type="submit" class="gc-btn-primary w-full justify-center">Ajouter les documents</button>
                    </form>
                    <p id="lot-contact-documents-upload-status" class="mt-3 hidden text-sm"></p>
                </section>

                <section class="gc-appointment-section gc-appointment-section-muted">
                    <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="dashboard" />Statistiques du lot</h3>
                    <p id="lot-contact-stats-exclusion-status" class="mt-2 text-sm" style="color:var(--gc-text-soft);"></p>
                    <button id="lot-contact-stats-exclusion-toggle" type="button" class="gc-btn-soft mt-3 justify-center">
                        Sortir des stats du lot
                    </button>
                </section>

                <section class="gc-appointment-section">
                    <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="tracking" />Remise à traiter</h3>
                    <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">
                        Remet le dossier en statut « ne pas placer » et supprime son état de satisfaction.
                    </p>
                    <p id="lot-contact-reset-processing-status" class="mt-2 text-sm" style="color:var(--gc-text-soft);"></p>
                    <button id="lot-contact-reset-processing" type="button" class="gc-btn-danger mt-3 justify-center disabled:cursor-not-allowed disabled:opacity-50">
                        Remettre en non placé
                    </button>
                </section>
                </section>
            </div>
        </div>
    </div>

    <link href="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.css" rel="stylesheet">
    <script src="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.js"></script>

    <script>
        const lotDetailCsrfToken = @json(csrf_token());
        const lotDetailMapboxToken = @json($mapboxToken ?? null);
        const lotAppointmentDetails = new Map();
        const lotDetailMaps = {};
        const lotDetailMapMarkers = {};
        let currentPhysicalLotAppointment = null;
        let currentContactLotAppointment = null;
        let globalPlusRow = null;
        const lotAppointmentFiltersForm = document.getElementById('manager-lot-appointment-filters-form');
        const lotAppointmentSearchInput = document.getElementById('appointment_q');
        const lotAppointmentPerPageSelect = document.getElementById('lot_appointment_per_page');
        const lotAppointmentPerPageStorageKey = 'manager_lot_detail_per_page';
        const lotAppointmentPerPageAllowedValues = @json(array_map('strval', array_keys($lotAppointmentPerPageOptions)));
        let lotAppointmentSearchTimer = null;
        const lotDetailEditOpen = document.getElementById('lot-detail-edit-open');
        const lotDetailEditModal = document.getElementById('lot-detail-edit-modal');
        const lotDetailEditClose = document.getElementById('lot-detail-edit-close');
        const lotDetailEditCancel = document.getElementById('lot-detail-edit-cancel');
        const lotDocumentsUrl = @json($lot['documents_url']);
        const lotDocumentsOpen = document.getElementById('lot-detail-documents-open');
        const lotDocumentsModal = document.getElementById('lot-documents-modal');
        const lotDocumentsClose = document.getElementById('lot-documents-close');
        const lotDocumentsSearch = document.getElementById('lot_documents_search');
        const lotDocumentsStatus = document.getElementById('lot-documents-status');
        const lotDocumentsCounter = document.getElementById('lot-documents-counter');
        const lotDocumentsPrev = document.getElementById('lot-documents-prev');
        const lotDocumentsNext = document.getElementById('lot-documents-next');
        const lotDocumentsEmpty = document.getElementById('lot-documents-empty');
        const lotDocumentsCard = document.getElementById('lot-documents-card');
        const lotDocumentsCardReference = document.getElementById('lot-documents-card-reference');
        const lotDocumentsCardTitle = document.getElementById('lot-documents-card-title');
        const lotDocumentsCardSubtitle = document.getElementById('lot-documents-card-subtitle');
        const lotDocumentsCardStatus = document.getElementById('lot-documents-card-status');
        const lotDocumentsCardInfos = document.getElementById('lot-documents-card-infos');
        const lotDocumentsCardDocCount = document.getElementById('lot-documents-card-doc-count');
        const lotDocumentsCardList = document.getElementById('lot-documents-card-list');
        const lotDocumentsDropzone = document.getElementById('lot-documents-dropzone');
        const lotDocumentsFileInput = document.getElementById('lot_documents_file_input');
        const lotDocumentsUploadForm = document.getElementById('lot-documents-upload-form');
        const lotDocumentsUploadList = document.getElementById('lot-documents-upload-list');
        const lotDocumentsUploadSubmit = document.getElementById('lot-documents-upload-submit');
        const lotDocumentsUploadStatus = document.getElementById('lot-documents-upload-status');
        const lotDocumentKind = document.getElementById('lot-documents-kind');
        const lotDocumentCustomName = document.getElementById('lot-documents-custom-name');
        lotDocumentKind?.addEventListener('change', () => {
            document.getElementById('lot-documents-custom-wrap').hidden = lotDocumentKind.value !== 'Autre';
        });
        const lotDetailEditType = document.getElementById('lot_detail_edit_type');
        const lotDetailEditServiceId = document.getElementById('lot_detail_edit_service_id');
        const lotDetailEditCoffracAliasId = document.getElementById('lot_detail_edit_coffrac_service_alias_id');
        const lotDetailEditSamplingPercentage = document.getElementById('lot_detail_edit_sampling_percentage');
        const lotDetailEditPhysicalSamplingPercentage = document.getElementById('lot_detail_edit_physical_sampling_percentage');
        const lotDetailEditContactSamplingPercentage = document.getElementById('lot_detail_edit_contact_sampling_percentage');
        const lotDetailEditSingleSamplingWrap = document.getElementById('lot-detail-edit-single-sampling-wrap');
        const lotDetailEditPhysicalSamplingWrap = document.getElementById('lot-detail-edit-physical-sampling-wrap');
        const lotDetailEditContactSamplingWrap = document.getElementById('lot-detail-edit-contact-sampling-wrap');
        const lotDetailSamplingTypes = @json(\App\Models\Lot::samplingTypes());
        const lotDetailHybridType = @json(\App\Models\Lot::TYPE_HYBRID_LOCATION_CONTACT);
        const lotDetailCurrentLot = @json([
            'service_id' => $lot['service_id'],
            'coffrac_service_alias_id' => $lot['coffrac_service_alias_id'],
        ]);
        const lotDetailServices = @json($serviceAliasOptions);
        const lotAppointmentTargetsModal = document.getElementById('lot-appointment-targets-modal');
        const lotAppointmentTargetsClose = document.getElementById('lot-appointment-targets-close');
        const lotAppointmentTargetsCancel = document.getElementById('lot-appointment-targets-cancel');

        function getStoredLotAppointmentPerPage() {
            try {
                return window.localStorage.getItem(lotAppointmentPerPageStorageKey);
            } catch (error) {
                return null;
            }
        }

        function storeLotAppointmentPerPage(value) {
            if (!lotAppointmentPerPageAllowedValues.includes(String(value))) {
                return;
            }

            try {
                window.localStorage.setItem(lotAppointmentPerPageStorageKey, String(value));
            } catch (error) {
                // Le stockage local est un confort UX, pas une dépendance fonctionnelle.
            }
        }

        function syncLotAppointmentPerPageFromStorage() {
            if (!lotAppointmentFiltersForm || !lotAppointmentPerPageSelect) {
                return;
            }

            const currentUrl = new URL(window.location.href);
            const urlPerPage = currentUrl.searchParams.get('per_page');

            if (lotAppointmentPerPageAllowedValues.includes(String(urlPerPage))) {
                storeLotAppointmentPerPage(urlPerPage);
                return;
            }

            const storedPerPage = getStoredLotAppointmentPerPage();

            if (!lotAppointmentPerPageAllowedValues.includes(String(storedPerPage))) {
                return;
            }

            if (lotAppointmentPerPageSelect.value !== String(storedPerPage)) {
                lotAppointmentPerPageSelect.value = String(storedPerPage);
                lotAppointmentFiltersForm.requestSubmit();
            }
        }

        syncLotAppointmentPerPageFromStorage();

        if (lotAppointmentFiltersForm && !lotAppointmentFiltersForm.hasAttribute('data-ajax-filters')) {
            lotAppointmentFiltersForm.querySelectorAll('select').forEach((select) => {
                select.addEventListener('change', () => {
                    if (select === lotAppointmentPerPageSelect) {
                        storeLotAppointmentPerPage(select.value);
                    }

                    lotAppointmentFiltersForm.requestSubmit();
                });
            });

            lotAppointmentSearchInput?.addEventListener('input', () => {
                window.clearTimeout(lotAppointmentSearchTimer);
                lotAppointmentSearchTimer = window.setTimeout(() => lotAppointmentFiltersForm.submit(), 450);
            });
        }

        const refreshLotAppointmentPayloads = () => {
            lotAppointmentDetails.clear();
            document.querySelectorAll('[data-lot-appointment-json]').forEach((script) => {
                try {
                    const appointment = JSON.parse(script.textContent || '{}');

                    if (appointment.id) {
                        lotAppointmentDetails.set(String(appointment.id), appointment);
                    }
                } catch (error) {
                    // Une ligne mal sérialisée ne doit pas bloquer le tableau complet.
                }
            });
        };
        refreshLotAppointmentPayloads();
        document.addEventListener('techcalendar:filters-updated', refreshLotAppointmentPayloads);
        lotAppointmentPerPageSelect?.addEventListener('change', () => storeLotAppointmentPerPage(lotAppointmentPerPageSelect.value));

        lotDetailEditOpen?.addEventListener('click', () => {
            populateLotDetailCoffracAliasSelect(
                lotDetailEditServiceId?.value || lotDetailCurrentLot.service_id || '',
                lotDetailCoffracAliasSelectedValue(),
            );
            updateLotDetailEditSamplingState();
            openModal(lotDetailEditModal);
        });
        lotDetailEditClose?.addEventListener('click', () => closeModal(lotDetailEditModal));
        if (new URLSearchParams(location.search).get('edit') === '1' || @json($errors->has('tracking'))) lotDetailEditOpen?.click();
        const clientTracking = document.querySelector('[data-lot-client-tracking]');
        clientTracking?.querySelectorAll('[data-tracking-professional]').forEach((group) => {
            group.addEventListener('toggle', () => {
                const fields = group.querySelector('[data-tracking-fields]');
                if (!group.open || fields.childElementCount) return;
                fields.append(clientTracking.querySelector('[data-tracking-template]').content.cloneNode(true));
                const client = fields.querySelector('[data-tracking-client]');
                const enabled = fields.querySelector('[data-tracking-enabled]');
                client.name = `tracking[${group.dataset.key}][client_id]`;
                enabled.name = `tracking[${group.dataset.key}][enabled]`;
                client.value = group.dataset.client;
                if (!client.value && group.dataset.client) client.add(new Option('Client inactif · retirer ou remplacer', group.dataset.client, true, true));
                enabled.checked = group.dataset.enabled === '1';
                client.addEventListener('change', () => { if (!client.value) enabled.checked = false; });
            });
        });
        lotDetailEditCancel?.addEventListener('click', () => closeModal(lotDetailEditModal));
        lotDetailEditModal?.addEventListener('click', (event) => {
            if (event.target === lotDetailEditModal) {
                closeModal(lotDetailEditModal);
            }
        });
        lotDocumentsOpen?.addEventListener('click', () => {
            openModal(lotDocumentsModal);
            loadLotDocuments();
        });
        lotDocumentsClose?.addEventListener('click', () => closeModal(lotDocumentsModal));
        lotDocumentsModal?.addEventListener('click', (event) => {
            if (event.target === lotDocumentsModal) {
                closeModal(lotDocumentsModal);
            }
        });
        lotDocumentsSearch?.addEventListener('input', () => {
            window.clearTimeout(lotDocumentsSearchTimer);
            lotDocumentsSearchTimer = window.setTimeout(loadLotDocuments, 350);
        });
        lotDocumentsPrev?.addEventListener('click', () => {
            lotDocumentsCurrentIndex = Math.max(0, lotDocumentsCurrentIndex - 1);
            stageDocumentFiles(lotDocumentsUploadContext, []);
            renderLotDocumentsCard();
        });
        lotDocumentsNext?.addEventListener('click', () => {
            lotDocumentsCurrentIndex = Math.min(lotDocumentsAppointments.length - 1, lotDocumentsCurrentIndex + 1);
            stageDocumentFiles(lotDocumentsUploadContext, []);
            renderLotDocumentsCard();
        });
        lotDetailEditType?.addEventListener('change', updateLotDetailEditSamplingState);
        lotDetailEditServiceId?.addEventListener('change', () => {
            populateLotDetailCoffracAliasSelect(lotDetailEditServiceId.value, '', { selectFirst: true });
        });
        populateLotDetailCoffracAliasSelect(
            lotDetailEditServiceId?.value || lotDetailCurrentLot.service_id || '',
            lotDetailCurrentLot.coffrac_service_alias_id || '',
        );
        updateLotDetailEditSamplingState();
        document.querySelectorAll('.lot-appointment-targets-open').forEach((button) => {
            button.addEventListener('click', () => openModal(lotAppointmentTargetsModal));
        });
        lotAppointmentTargetsClose?.addEventListener('click', () => closeModal(lotAppointmentTargetsModal));
        lotAppointmentTargetsCancel?.addEventListener('click', () => closeModal(lotAppointmentTargetsModal));
        lotAppointmentTargetsModal?.addEventListener('click', (event) => {
            if (event.target === lotAppointmentTargetsModal) {
                closeModal(lotAppointmentTargetsModal);
            }
        });

        const physicalModal = document.getElementById('lot-physical-detail-modal');
        const physicalClose = document.getElementById('lot-physical-detail-close');
        const physicalTitle = document.getElementById('lot-physical-detail-title');
        const physicalSubtitle = document.getElementById('lot-physical-detail-subtitle');
        const physicalInfos = document.getElementById('lot-physical-detail-infos');
        const physicalVisitsForm = document.getElementById('lot-physical-visits-form');
        const physicalVisitsInput = document.getElementById('lot_physical_unsuccessful_visits_count');
        const physicalVisitsSubmit = document.getElementById('lot-physical-visits-submit');
        const physicalVisitsStatus = document.getElementById('lot-physical-visits-status');
        const physicalTrackingWrap = document.getElementById('lot-physical-tracking-link-wrap');
        const physicalTrackingLink = document.getElementById('lot-physical-tracking-link');
        const physicalStatsExclusionStatus = document.getElementById('lot-physical-stats-exclusion-status');
        const physicalStatsExclusionToggle = document.getElementById('lot-physical-stats-exclusion-toggle');
        const physicalResetProcessingStatus = document.getElementById('lot-physical-reset-processing-status');
        const physicalResetProcessingButton = document.getElementById('lot-physical-reset-processing');
        const physicalDocumentsList = document.getElementById('lot-physical-documents-list');
        const physicalDocumentsCount = document.getElementById('lot-physical-documents-count');
        const physicalDocumentsDropzone = document.getElementById('lot-physical-documents-dropzone');
        const physicalDocumentsFileInput = document.getElementById('lot_physical_documents_file_input');
        const physicalDocumentsUploadForm = document.getElementById('lot-physical-documents-upload-form');
        const physicalDocumentsUploadList = document.getElementById('lot-physical-documents-upload-list');
        const physicalDocumentsUploadSubmit = document.getElementById('lot-physical-documents-upload-submit');
        const physicalDocumentsUploadStatus = document.getElementById('lot-physical-documents-upload-status');
        const physicalGlobalPlusSummary = document.getElementById('lot-physical-global-plus-summary');
        const physicalGlobalPlusBadge = document.getElementById('lot-physical-global-plus-badge');
        const physicalGlobalPlusError = document.getElementById('lot-physical-global-plus-error');
        const physicalGlobalPlusOpen = document.getElementById('lot-physical-global-plus-open');
        const physicalGlobalPlusSyncDocuments = document.getElementById('lot-physical-global-plus-sync-documents');
        const physicalGlobalPlusForm = document.getElementById('lot-physical-global-plus-form');
        const physicalGlobalPlusFormStatus = document.getElementById('lot-physical-global-plus-form-status');
        const physicalGlobalPlusVersion = document.getElementById('lot_physical_global_plus_version');
        const physicalGlobalPlusClient = document.getElementById('lot_physical_global_plus_client');
        const physicalGlobalPlusClientConfirmed = document.getElementById('lot_physical_global_plus_client_confirmed');
        const physicalGlobalPlusControllerSummary = document.getElementById('lot-physical-global-plus-controller-summary');
        const physicalGlobalPlusController = document.getElementById('lot_physical_global_plus_controller_id');
        const physicalGlobalPlusInstaller = document.getElementById('lot_physical_global_plus_installer');
        const physicalGlobalPlusInstallerName = document.getElementById('lot_physical_global_plus_installer_name');
        const physicalGlobalPlusInstallerSiren = document.getElementById('lot_physical_global_plus_installer_siren');
        const physicalGlobalPlusInstallerAddress = document.getElementById('lot_physical_global_plus_installer_address');
        const physicalGlobalPlusInstallerPostalCode = document.getElementById('lot_physical_global_plus_installer_postal_code');
        const physicalGlobalPlusInstallerCity = document.getElementById('lot_physical_global_plus_installer_city');
        const physicalGlobalPlusInstallerPhone = document.getElementById('lot_physical_global_plus_installer_phone');
        const physicalGlobalPlusTitle = document.getElementById('lot_physical_global_plus_title');
        const physicalGlobalPlusSubTitle = document.getElementById('lot_physical_global_plus_sub_title');
        const physicalGlobalPlusPrecariousness = document.getElementById('lot_physical_global_plus_precariousness');
        const physicalGlobalPlusSendDocuments = document.getElementById('lot_physical_global_plus_send_documents');
        const physicalGlobalPlusSubmit = document.getElementById('lot-physical-global-plus-submit');
        const globalPlusReferencesCache = new Map();

        const contactModal = document.getElementById('lot-contact-detail-modal');
        const contactClose = document.getElementById('lot-contact-detail-close');
        const contactTitle = document.getElementById('lot-contact-detail-title');
        const contactSubtitle = document.getElementById('lot-contact-detail-subtitle');
        const contactInfos = document.getElementById('lot-contact-detail-infos');
        const contactComment = document.getElementById('lot-contact-detail-comment');
        const contactStatsExclusionStatus = document.getElementById('lot-contact-stats-exclusion-status');
        const contactStatsExclusionToggle = document.getElementById('lot-contact-stats-exclusion-toggle');
        const contactResetProcessingStatus = document.getElementById('lot-contact-reset-processing-status');
        const contactResetProcessingButton = document.getElementById('lot-contact-reset-processing');
        const contactDocumentsList = document.getElementById('lot-contact-documents-list');
        const contactDocumentsCount = document.getElementById('lot-contact-documents-count');
        const contactDocumentsDropzone = document.getElementById('lot-contact-documents-dropzone');
        const contactDocumentsFileInput = document.getElementById('lot_contact_documents_file_input');
        const contactDocumentsUploadForm = document.getElementById('lot-contact-documents-upload-form');
        const contactDocumentsUploadList = document.getElementById('lot-contact-documents-upload-list');
        const contactDocumentsUploadSubmit = document.getElementById('lot-contact-documents-upload-submit');
        const contactDocumentsUploadStatus = document.getElementById('lot-contact-documents-upload-status');
        let lotAppointmentTooltip = null;
        let lotDocumentsAppointments = [];
        let lotDocumentsCurrentIndex = 0;
        let lotDocumentsSearchTimer = null;
        let currentGlobalPlusReferences = null;
        let globalPlusSending = false;

        function escapeHtml(value) {
            return String(value ?? '')
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        function displayValue(value, fallback = '-') {
            return value === null || value === undefined || value === '' ? fallback : value;
        }

        function formatDateTime(value) {
            if (!value) {
                return '-';
            }

            const date = new Date(value);

            if (Number.isNaN(date.getTime())) {
                return String(value);
            }

            return new Intl.DateTimeFormat('fr-FR', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            }).format(date);
        }

        function fullAddress(appointment) {
            const postalCity = [appointment.postal_code, appointment.city].filter(Boolean).join(' ');
            const address = String(appointment.address || '').trim();

            if (!postalCity) {
                return address || 'Adresse à qualifier';
            }

            return address.toLowerCase().includes(postalCity.toLowerCase())
                ? address
                : `${address}${address ? ', ' : ''}${postalCity}`;
        }

        function lotAppointmentCoordinates(appointment) {
            const latitude = Number(appointment?.latitude);
            const longitude = Number(appointment?.longitude);

            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                return null;
            }

            return { latitude, longitude };
        }

        function lotDetailMarkerElement(label = 'R') {
            const element = document.createElement('div');
            element.className = 'flex h-8 w-8 items-center justify-center rounded-full border-2 border-white text-xs font-bold shadow-lg';
            element.style.background = 'var(--gc-primary)';
            element.style.color = '#ffffff';
            element.textContent = label;

            return element;
        }

        function setLotDetailMapStatus(statusId, message, color = 'var(--gc-text-soft)') {
            const status = document.getElementById(statusId);

            if (!status) {
                return;
            }

            status.textContent = message;
            status.style.color = color;
        }

        function ensureLotDetailMap(containerId) {
            const container = document.getElementById(containerId);

            if (!container || !lotDetailMapboxToken || !window.mapboxgl) {
                return null;
            }

            if (lotDetailMaps[containerId]) {
                lotDetailMaps[containerId].resize();

                return lotDetailMaps[containerId];
            }

            window.mapboxgl.accessToken = lotDetailMapboxToken;
            lotDetailMaps[containerId] = new window.mapboxgl.Map({
                container: containerId,
                style: 'mapbox://styles/mapbox/light-v11',
                center: [2.2137, 46.2276],
                zoom: 4.2,
                dragPan: true,
                scrollZoom: true,
                doubleClickZoom: true,
                touchZoomRotate: true,
            });
            lotDetailMaps[containerId].addControl(new window.mapboxgl.NavigationControl({ showCompass: false }), 'top-right');

            return lotDetailMaps[containerId];
        }

        function renderLotDetailMap(containerId, statusId, appointment) {
            const map = ensureLotDetailMap(containerId);
            const coordinates = lotAppointmentCoordinates(appointment);

            if (!map) {
                setLotDetailMapStatus(statusId, 'Carte indisponible : token Mapbox absent ou librairie non chargée.', '#be123c');
                return;
            }

            const draw = () => {
                map.resize();

                if (lotDetailMapMarkers[containerId]) {
                    lotDetailMapMarkers[containerId].remove();
                    lotDetailMapMarkers[containerId] = null;
                }

                if (!coordinates) {
                    setLotDetailMapStatus(statusId, 'Coordonnées GPS indisponibles pour ce dossier.', '#92400e');
                    map.flyTo({ center: [2.2137, 46.2276], zoom: 4.2, essential: true });
                    return;
                }

                lotDetailMapMarkers[containerId] = new window.mapboxgl.Marker({
                    element: lotDetailMarkerElement(),
                    anchor: 'center',
                })
                    .setLngLat([coordinates.longitude, coordinates.latitude])
                    .setPopup(new window.mapboxgl.Popup().setHTML(`<strong>${escapeHtml(customerLabel(appointment))}</strong><br>${escapeHtml(fullAddress(appointment))}`))
                    .addTo(map);

                map.flyTo({
                    center: [coordinates.longitude, coordinates.latitude],
                    zoom: 13,
                    essential: true,
                });
                setLotDetailMapStatus(statusId, fullAddress(appointment));
            };

            if (map.loaded()) {
                draw();
                return;
            }

            map.once('load', draw);
        }

        function customerLabel(appointment) {
            return appointment.company_name || appointment.customer_name || 'Client à qualifier';
        }

        function limitTooltipText(value, maxLength = 260) {
            const text = String(window.TechCalendarComments?.text(value) ?? value ?? '').replace(/\s+/g, ' ').trim();

            return text.length > maxLength ? `${text.slice(0, maxLength - 1).trim()}…` : text;
        }

        function lotAppointmentCommentItems(appointment) {
            if (!appointment) return [];

            const items = [];
            const mainComment = limitTooltipText(appointment.comment || '');

            if (mainComment) {
                items.push({
                    title: 'Commentaire du dossier',
                    text: mainComment,
                });
            }

            const contactComment = limitTooltipText(appointment.contact_comment || '');

            if (contactComment && contactComment !== mainComment) {
                items.push({
                    title: 'Commentaire contact',
                    text: contactComment,
                });
            }

            return items;
        }

        function ensureLotAppointmentTooltip() {
            if (lotAppointmentTooltip) {
                return lotAppointmentTooltip;
            }

            lotAppointmentTooltip = document.createElement('div');
            lotAppointmentTooltip.style.cssText = [
                'position:fixed',
                'z-index:95',
                'display:none',
                'pointer-events:none',
                'max-width:420px',
                'border-radius:16px',
                'padding:12px 14px',
                'background:#31424c',
                'color:#ffffff',
                'box-shadow:0 18px 45px rgba(15,23,42,.28)',
                'font-size:12px',
                'line-height:1.45',
                'transform:translate(-50%, calc(-100% - 14px))',
            ].join(';');
            document.body.appendChild(lotAppointmentTooltip);

            return lotAppointmentTooltip;
        }

        function moveLotAppointmentTooltip(event) {
            const tooltip = ensureLotAppointmentTooltip();
            const safeLeft = Math.min(Math.max(event.clientX, 210), window.innerWidth - 210);
            const safeTop = Math.max(event.clientY, 130);

            tooltip.style.left = `${safeLeft}px`;
            tooltip.style.top = `${safeTop}px`;
        }

        function showLotAppointmentTooltip(event, appointment) {
            const comments = lotAppointmentCommentItems(appointment);

            if (comments.length === 0) {
                hideLotAppointmentTooltip();
                return;
            }

            const tooltip = ensureLotAppointmentTooltip();
            const commentsHtml = comments.map((comment, index) => `
                <div style="${index === 0 ? 'margin-top:10px;' : 'margin-top:10px;border-top:1px solid rgba(255,255,255,.18);padding-top:10px;'}">
                    <p style="font-weight:700;">${escapeHtml(comment.title)}</p>
                    <p style="margin-top:5px;color:rgba(255,255,255,.9);">${escapeHtml(comment.text)}</p>
                </div>
            `).join('');

            tooltip.innerHTML = `
                <div>
                    <p style="font-weight:800;letter-spacing:.02em;">Commentaires du dossier</p>
                    ${commentsHtml}
                </div>
            `;
            tooltip.style.display = 'block';
            moveLotAppointmentTooltip(event);
        }

        function hideLotAppointmentTooltip() {
            if (lotAppointmentTooltip) {
                lotAppointmentTooltip.style.display = 'none';
            }
        }

        function infoGrid(items) {
            return items.map(([label, value]) => `
                <div>
                    <dt style="color:var(--gc-text-soft);">${escapeHtml(label)}</dt>
                    <dd class="mt-1 font-medium" style="color:var(--gc-text);">${escapeHtml(displayValue(value))}</dd>
                </div>
            `).join('');
        }

        function lotDocumentsInfoGrid(items) {
            return items.map(([label, value]) => `
                <div class="rounded-2xl border p-3" style="border-color:var(--gc-border);background:#ffffff;">
                    <dt class="text-[11px] font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">${escapeHtml(label)}</dt>
                    <dd class="mt-1 line-clamp-2 font-semibold leading-5" style="color:var(--gc-text);">${escapeHtml(displayValue(value))}</dd>
                </div>
            `).join('');
        }

        function currentLotDocumentsAppointment() {
            return lotDocumentsAppointments[lotDocumentsCurrentIndex] || null;
        }

        function documentStatusMeta(status) {
            if (status === 'uploaded') {
                return { background: '#dcfce7', color: '#166534' };
            }

            if (status === 'failed') {
                return { background: '#fee2e2', color: '#991b1b' };
            }

            if (status === 'queued') {
                return { background: '#fef3c7', color: '#92400e' };
            }

            return { background: 'var(--gc-accent-soft)', color: 'var(--gc-text)' };
        }

        function globalPlusStatusMeta(appointment) {
            if (appointment?.global_plus_processing) {
                return { background: '#e0f2fe', color: '#075985' };
            }
            if (appointment?.global_plus_demand_id) {
                if (['documents_failed', 'appointment_failed', 'appointment_sent'].includes(appointment.global_plus_status)) {
                    return { background: '#fef3c7', color: '#92400e' };
                }

                return { background: '#dcfce7', color: '#166534' };
            }

            if (appointment?.global_plus_error_message || appointment?.global_plus_status === 'failed') {
                return { background: '#fee2e2', color: '#991b1b' };
            }

            if (appointment?.added_to_global_plus) {
                return { background: '#fef3c7', color: '#92400e' };
            }

            return { background: 'var(--gc-accent-soft)', color: 'var(--gc-text-soft)' };
        }

        function updateGlobalPlusBadges(appointment) {
            document.querySelectorAll(`[data-lot-appointment-global-plus-badge="${appointment.id}"]`).forEach((badge) => {
                const meta = globalPlusStatusMeta(appointment);

                badge.textContent = appointment.global_plus_status_label || 'Non créé';
                badge.style.background = meta.background;
                badge.style.color = meta.color;
            });
        }

        function updateLotAppointmentState(appointment) {
            if (!appointment?.id) {
                return;
            }

            lotAppointmentDetails.set(String(appointment.id), appointment);

            document.querySelectorAll('[data-lot-appointment-row]').forEach((row) => {
                if (row.dataset.lotAppointmentId !== String(appointment.id)) return;
                row.querySelectorAll('[data-lot-file-field]').forEach((cell) => {
                    const value = appointment[cell.dataset.lotFileField];
                    cell.textContent = value === null || value === undefined || String(value).trim() === '' ? '-' : String(value);
                });
            });

            const lotDocumentsIndex = lotDocumentsAppointments.findIndex((item) => String(item.id) === String(appointment.id));

            if (lotDocumentsIndex >= 0) {
                lotDocumentsAppointments[lotDocumentsIndex] = appointment;
            }

            if (globalPlusRow?.id === appointment.id) globalPlusRow = appointment;
            if (currentPhysicalLotAppointment?.id === appointment.id) {
                currentPhysicalLotAppointment = appointment;
            }

            if (currentContactLotAppointment?.id === appointment.id) {
                currentContactLotAppointment = appointment;
            }

            updateGlobalPlusBadges(appointment);
        }

        function renderLotDocumentsList(appointment, listElement, countElement) {
            if (!listElement || !countElement) {
                return;
            }

            const documents = Array.isArray(appointment?.documents) ? appointment.documents : [];
            countElement.textContent = String(documents.length);

            if (documents.length === 0) {
                listElement.innerHTML = `
                    <div class="flex min-h-[180px] items-center justify-center rounded-3xl border border-dashed p-6 text-center text-sm" style="border-color:var(--gc-border);background:var(--gc-panel-muted);color:var(--gc-text-soft);">
                        <div>
                            <p class="font-semibold" style="color:var(--gc-text);">Aucun document</p>
                            <p class="mt-1">Ajoute les fichiers depuis le panneau de droite.</p>
                        </div>
                    </div>
                `;
                return;
            }

            listElement.innerHTML = documents.map((document) => {
                const meta = documentStatusMeta(document.status);
                const remoteLink = document.remote_url
                    ? `<a href="${escapeHtml(document.remote_url)}" target="_blank" rel="noopener" class="gc-link text-xs">Ouvrir côté Cofrac</a>`
                    : '';
                const isInternal = document.audience ? document.audience === 'internal' : document.is_private;
                const visibilityBadge = `<span class="inline-flex rounded-full px-2.5 py-1 text-[11px] font-semibold" style="${isInternal ? 'background:#fee2e2;color:#991b1b;' : 'background:#dcfce7;color:#166534;'}">${escapeHtml(document.visibility_label)}</span>`;
                const actions = `
                    <div class="flex flex-wrap items-center gap-2">
                        ${document.can_update ? '<button type="button" class="gc-btn-soft px-3 py-1.5 text-xs" data-document-action="rename">Renommer</button>' : ''}
                        ${document.can_delete ? '<button type="button" class="gc-btn-danger px-3 py-1.5 text-xs" data-document-action="delete">Supprimer</button>' : ''}
                        ${remoteLink}
                    </div>
                `;

                return `
                    <article class="rounded-2xl border p-4 shadow-sm" data-lot-document-id="${document.id}" data-document-update-url="${escapeHtml(document.update_url || '')}" data-document-delete-url="${escapeHtml(document.delete_url || '')}" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                            <div class="min-w-0 flex-1">
                                <input type="text" class="gc-input h-11 text-sm font-semibold" value="${escapeHtml(document.name || document.original_name || 'Document')}" ${document.can_update ? '' : 'disabled'} data-document-name-input>
                                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs" style="color:var(--gc-text-soft);">
                                    <span>${escapeHtml(document.original_name || '')} · ${escapeHtml(document.size_label || '')}</span>
                                    ${visibilityBadge}
                                </div>
                                ${document.error_message ? `<p class="mt-1 text-xs" style="color:#be123c;">${escapeHtml(document.error_message)}</p>` : ''}
                            </div>
                            <div class="flex shrink-0 flex-col gap-2 lg:items-end">
                                <span class="inline-flex w-fit rounded-full px-3 py-1 text-xs font-semibold" style="background:${meta.background};color:${meta.color};">${escapeHtml(document.status_label || 'En attente')}</span>
                                ${actions}
                            </div>
                        </div>
                    </article>
                `;
            }).join('');
        }

        function renderStagedDocumentFiles(files, listElement, fixedName = false) {
            if (!listElement) {
                return;
            }

            listElement.innerHTML = files.map((file, index) => {
                const defaultName = (file.name || 'Document').replace(/\.[^.]+$/, '');

                return `
                    <div class="rounded-2xl border bg-white p-3" style="border-color:var(--gc-border);">
                        <div class="flex items-start gap-3">
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">${index + 1}</div>
                            <div class="min-w-0 flex-1">
                                ${fixedName ? `<p class="text-sm font-semibold">${escapeHtml(file.name)}</p>` : `<label class="gc-label">Nom du document</label><input type="text" class="gc-input h-10 text-sm" value="${escapeHtml(defaultName)}" data-staged-document-name="${index}">`}
                            </div>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3 pl-0 md:pl-[52px]">
                            <p class="truncate text-xs" style="color:var(--gc-text-soft);">${escapeHtml(file.name)} · ${Math.max(1, Math.round((file.size || 0) / 1024))} Ko</p>
                            @if (config('crm.v2_enabled'))
                            <label class="text-xs font-semibold">Qui peut consulter ?
                                <select class="gc-input mt-1 text-sm" data-staged-document-audience="${index}">
                                    <option value="internal">Privé · Interne uniquement</option>
                                    <option value="shared">Public · Client et délégataire</option>
                                    <option value="client" ${fixedName ? 'selected' : ''}>Client uniquement</option>
                                </select>
                            </label>
                            @else
                            <label class="inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-semibold" style="border-color:var(--gc-border);color:var(--gc-text);background:#ffffff;">
                                <input type="checkbox" class="rounded border-slate-300" data-staged-document-private="${index}">
                                Privé
                            </label>
                            @endif
                        </div>
                    </div>
                `;
            }).join('');
        }

        function setDocumentUploadStatus(statusElement, message, color = 'var(--gc-text-soft)') {
            if (!statusElement) {
                return;
            }

            statusElement.textContent = message;
            statusElement.style.color = color;
            statusElement.classList.remove('hidden');
        }

        function clearDocumentUploadStatus(statusElement) {
            statusElement?.classList.add('hidden');
            if (statusElement) {
                statusElement.textContent = '';
            }
        }

        function stageDocumentFiles(context, files) {
            if (context.submit?.disabled) return;
            context.uploadedCount = 0;
            context.stagedFiles = Array.from(files || []);
            const tooLarge = context.stagedFiles.some(file => file.size > {{ \App\Services\DocumentUpload::MAX_BYTES }});
            if (tooLarge) context.stagedFiles = [];
            context.form?.classList.toggle('hidden', context.stagedFiles.length === 0);
            renderStagedDocumentFiles(context.stagedFiles, context.uploadList, Boolean(context.documentName));
            clearDocumentUploadStatus(context.status);
            if (tooLarge) setDocumentUploadStatus(context.status, @json(\App\Services\DocumentUpload::TOO_LARGE), '#b91c1c');
            if (context.stagedFiles.length === 0 && context.fileInput) {
                context.fileInput.value = '';
            }
        }

        async function uploadStagedDocuments(context) {
            const appointment = context.getAppointment();

            if (!appointment?.documents_upload_url || context.stagedFiles.length === 0 || context.submit?.disabled) {
                return;
            }
            const fixedName = context.documentName?.().trim();
            if (context.documentName && !fixedName) {
                setDocumentUploadStatus(context.status, 'Choisis un type de document et renseigne son nom si nécessaire.', '#be123c');
                return;
            }

            const meter = context.form.querySelector('[data-upload-meter]');
            const controls = [context.dropzone, context.uploadList, ...context.lockedControls];
            const busy = active => {
                context.form.toggleAttribute('data-upload-busy', active);
                context.submit.disabled = active;
                controls.forEach(control => { control.inert = active; });
            };
            busy(true);
            clearDocumentUploadStatus(context.status);

            try {
                await window.TechCalendarHttp.uploadLotDocuments(context, appointment, fixedName, lotDetailCsrfToken);
                context.stagedFiles = [];
                context.form?.classList.add('hidden');
                context.fileInput.value = '';
                renderStagedDocumentFiles([], context.uploadList);
                setDocumentUploadStatus(context.status, 'Documents ajoutés.', '#15803d');
            } catch (error) {
                const count = context.uploadedCount;
                const prefix = count ? `${count}/${context.stagedFiles.length} déjà enregistrés. ` : '';
                setDocumentUploadStatus(context.status, prefix + error.message, '#be123c');
            } finally {
                meter.hidden = true;
                busy(false);
            }
        }

        function setupDocumentUploader(context) {
            const defaultBorderColor = context.defaultBorderColor || 'var(--gc-border)';
            const defaultBackground = context.defaultBackground || '#fbfaf6';

            context.dropzone?.addEventListener('click', () => context.fileInput?.click());
            context.fileInput?.addEventListener('change', () => stageDocumentFiles(context, context.fileInput.files));
            context.dropzone?.addEventListener('dragover', (event) => {
                event.preventDefault();
                context.dropzone.style.borderColor = 'var(--gc-accent)';
                context.dropzone.style.background = '#fff7d6';
            });
            context.dropzone?.addEventListener('dragleave', () => {
                context.dropzone.style.borderColor = defaultBorderColor;
                context.dropzone.style.background = defaultBackground;
            });
            context.dropzone?.addEventListener('drop', (event) => {
                event.preventDefault();
                context.dropzone.style.borderColor = defaultBorderColor;
                context.dropzone.style.background = defaultBackground;
                stageDocumentFiles(context, event.dataTransfer?.files || []);
            });
            context.form?.addEventListener('submit', (event) => {
                event.preventDefault();
                uploadStagedDocuments(context);
            });
        }

        async function handleDocumentListAction(event, getAppointment, onAppointmentUpdated) {
            const button = event.target.closest('[data-document-action]');

            if (!button) {
                return;
            }

            const item = button.closest('[data-lot-document-id]');
            const action = button.dataset.documentAction;
            const nameInput = item?.querySelector('[data-document-name-input]');

            if (!item || !action) {
                return;
            }

            button.disabled = true;

            try {
                const response = await fetch(action === 'rename' ? item.dataset.documentUpdateUrl : item.dataset.documentDeleteUrl, {
                    method: action === 'rename' ? 'PATCH' : 'DELETE',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                    body: action === 'rename'
                        ? JSON.stringify({ name: nameInput?.value || 'Document' })
                        : null,
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Action impossible.');
                }

                const appointment = payload.appointment || getAppointment();
                updateLotAppointmentState(appointment);
                onAppointmentUpdated?.(appointment);
            } catch (error) {
                window.alert(error.message || 'Action impossible.');
            } finally {
                button.disabled = false;
            }
        }

        function renderLotDocumentsCard() {
            const appointment = currentLotDocumentsAppointment();
            const total = lotDocumentsAppointments.length;

            lotDocumentsCounter.textContent = total > 0 ? `${lotDocumentsCurrentIndex + 1} / ${total}` : '0 / 0';
            lotDocumentsPrev.disabled = lotDocumentsCurrentIndex <= 0;
            lotDocumentsNext.disabled = lotDocumentsCurrentIndex >= total - 1;

            if (!appointment) {
                lotDocumentsEmpty.classList.remove('hidden');
                lotDocumentsCard.classList.add('hidden');
                return;
            }

            lotDocumentsEmpty.classList.add('hidden');
            lotDocumentsCard.classList.remove('hidden');
            lotDocumentsCardReference.textContent = appointment.row_number
                ? `Ligne ${appointment.row_number}${appointment.external_reference ? ` · Réf. ${appointment.external_reference}` : ''}`
                : (appointment.external_reference ? `Réf. ${appointment.external_reference}` : 'Dossier du lot');
            lotDocumentsCardTitle.textContent = customerLabel(appointment);
            lotDocumentsCardSubtitle.textContent = [appointment.site_name ? `Site : ${appointment.site_name}` : null, appointment.installer_name ? `Installateur : ${appointment.installer_name}` : null].filter(Boolean).join(' · ');
            lotDocumentsCardStatus.textContent = appointment.status_label || 'À traiter';
            lotDocumentsCardInfos.innerHTML = lotDocumentsInfoGrid([
                ['Téléphone', appointment.customer_phone],
                ['Adresse', fullAddress(appointment)],
                ['Prestation', appointment.service_label],
                ['Commentaire', window.TechCalendarComments?.text(appointment.comment) ?? appointment.comment],
            ]);
            renderLotDocumentsList(appointment, lotDocumentsCardList, lotDocumentsCardDocCount);
        }

        async function loadLotDocuments() {
            if (lotDocumentsUploadSubmit?.disabled) return;
            const url = new URL(lotDocumentsUrl, window.location.origin);
            const search = lotDocumentsSearch?.value?.trim();

            if (search) {
                url.searchParams.set('q', search);
            }

            lotDocumentsStatus.textContent = 'Chargement des dossiers...';
            lotDocumentsStatus.style.color = 'var(--gc-text-soft)';

            try {
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || 'Chargement impossible.');
                }

                if (lotDocumentsUploadSubmit?.disabled) return;
                stageDocumentFiles(lotDocumentsUploadContext, []);
                lotDocumentsAppointments = Array.isArray(payload.appointments) ? payload.appointments : [];
                lotDocumentsAppointments.forEach(updateLotAppointmentState);
                lotDocumentsCurrentIndex = 0;
                lotDocumentsStatus.textContent = lotDocumentsAppointments.length
                    ? `${lotDocumentsAppointments.length} dossier(s) trouvé(s).`
                    : 'Aucun dossier ne correspond à la recherche.';
                renderLotDocumentsCard();
            } catch (error) {
                if (lotDocumentsUploadSubmit?.disabled) return;
                lotDocumentsStatus.textContent = error.message || 'Chargement impossible.';
                lotDocumentsStatus.style.color = '#be123c';
                lotDocumentsAppointments = [];
                lotDocumentsCurrentIndex = 0;
                renderLotDocumentsCard();
            }
        }

        const lotDocumentsUploadContext = {
            documentName: () => lotDocumentKind.value === 'Autre' ? lotDocumentCustomName.value : lotDocumentKind.value,
            dropzone: lotDocumentsDropzone,
            fileInput: lotDocumentsFileInput,
            form: lotDocumentsUploadForm,
            uploadList: lotDocumentsUploadList,
            submit: lotDocumentsUploadSubmit,
            status: lotDocumentsUploadStatus,
            lockedControls: [lotDocumentsPrev, lotDocumentsNext, lotDocumentsSearch, lotDocumentsClose,
                lotDocumentKind?.closest('label'), lotDocumentCustomName?.closest('label')].filter(Boolean),
            stagedFiles: [],
            defaultBorderColor: '#d8c27a',
            defaultBackground: '#ffffff',
            getAppointment: currentLotDocumentsAppointment,
            onAppointmentUpdated: (appointment) => {
                updateLotAppointmentState(appointment);
                renderLotDocumentsCard();
            },
        };
        const physicalDocumentsUploadContext = {
            dropzone: physicalDocumentsDropzone,
            fileInput: physicalDocumentsFileInput,
            form: physicalDocumentsUploadForm,
            uploadList: physicalDocumentsUploadList,
            submit: physicalDocumentsUploadSubmit,
            status: physicalDocumentsUploadStatus,
            lockedControls: [physicalClose],
            stagedFiles: [],
            getAppointment: () => currentPhysicalLotAppointment,
            onAppointmentUpdated: (appointment) => {
                updateLotAppointmentState(appointment);
                renderLotDocumentsList(appointment, physicalDocumentsList, physicalDocumentsCount);
            },
        };
        const contactDocumentsUploadContext = {
            dropzone: contactDocumentsDropzone,
            fileInput: contactDocumentsFileInput,
            form: contactDocumentsUploadForm,
            uploadList: contactDocumentsUploadList,
            submit: contactDocumentsUploadSubmit,
            status: contactDocumentsUploadStatus,
            lockedControls: [contactClose],
            stagedFiles: [],
            getAppointment: () => currentContactLotAppointment,
            onAppointmentUpdated: (appointment) => {
                updateLotAppointmentState(appointment);
                renderLotDocumentsList(appointment, contactDocumentsList, contactDocumentsCount);
            },
        };

        setupDocumentUploader(lotDocumentsUploadContext);
        setupDocumentUploader(physicalDocumentsUploadContext);
        setupDocumentUploader(contactDocumentsUploadContext);
        lotDocumentsCardList?.addEventListener('click', (event) => handleDocumentListAction(event, currentLotDocumentsAppointment, renderLotDocumentsCard));
        physicalDocumentsList?.addEventListener('click', (event) => handleDocumentListAction(
            event,
            () => currentPhysicalLotAppointment,
            (appointment) => renderLotDocumentsList(appointment, physicalDocumentsList, physicalDocumentsCount),
        ));
        contactDocumentsList?.addEventListener('click', (event) => handleDocumentListAction(
            event,
            () => currentContactLotAppointment,
            (appointment) => renderLotDocumentsList(appointment, contactDocumentsList, contactDocumentsCount),
        ));

        function isLotDetailSamplingType(type) {
            return lotDetailSamplingTypes.includes(type);
        }

        function isLotDetailHybridType(type) {
            return type === lotDetailHybridType;
        }

        function lotDetailCoffracAliasesForService(serviceId) {
            const service = lotDetailServices.find((item) => String(item.id) === String(serviceId));

            return Array.isArray(service?.aliases) ? service.aliases : [];
        }

        function lotDetailCoffracAliasSelectedValue() {
            return lotDetailEditCoffracAliasId?.value || lotDetailCurrentLot.coffrac_service_alias_id || '';
        }

        function populateLotDetailCoffracAliasSelect(serviceId, selectedAliasId = '', options = {}) {
            if (!lotDetailEditCoffracAliasId) {
                return;
            }

            const aliases = lotDetailCoffracAliasesForService(serviceId);

            lotDetailEditCoffracAliasId.innerHTML = '';

            if (!serviceId) {
                lotDetailEditCoffracAliasId.add(new Option('Sélectionner une prestation', ''));
                lotDetailEditCoffracAliasId.disabled = true;
                return;
            }

            if (!aliases.length) {
                lotDetailEditCoffracAliasId.add(new Option('Aucun alias Cofrac pour cette prestation', ''));
                lotDetailEditCoffracAliasId.disabled = true;
                return;
            }

            lotDetailEditCoffracAliasId.add(new Option('Utiliser le fallback automatique', ''));
            aliases.forEach((alias) => {
                lotDetailEditCoffracAliasId.add(new Option(alias.label, alias.id));
            });

            const selectedValue = selectedAliasId
                ? String(selectedAliasId)
                : (options.selectFirst ? String(aliases[0]?.id || '') : '');

            lotDetailEditCoffracAliasId.value = aliases.some((alias) => String(alias.id) === selectedValue)
                ? selectedValue
                : '';
            lotDetailEditCoffracAliasId.disabled = false;
        }

        function updateLotDetailEditSamplingState() {
            if (!lotDetailEditType || !lotDetailEditSamplingPercentage) {
                return;
            }

            const currentType = lotDetailEditType.value;
            const needsSampling = isLotDetailSamplingType(currentType);
            const needsHybridSampling = isLotDetailHybridType(currentType);
            const needsSingleSampling = needsSampling && !needsHybridSampling;

            lotDetailEditSingleSamplingWrap?.classList.toggle('hidden', !needsSingleSampling);
            lotDetailEditPhysicalSamplingWrap?.classList.toggle('hidden', !needsHybridSampling);
            lotDetailEditContactSamplingWrap?.classList.toggle('hidden', !needsHybridSampling);

            lotDetailEditSamplingPercentage.disabled = !needsSingleSampling;
            lotDetailEditSamplingPercentage.required = needsSingleSampling;

            if (lotDetailEditPhysicalSamplingPercentage) {
                lotDetailEditPhysicalSamplingPercentage.disabled = !needsHybridSampling;
                lotDetailEditPhysicalSamplingPercentage.required = needsHybridSampling;
            }

            if (lotDetailEditContactSamplingPercentage) {
                lotDetailEditContactSamplingPercentage.disabled = !needsHybridSampling;
                lotDetailEditContactSamplingPercentage.required = needsHybridSampling;
            }

            if (!needsSingleSampling) {
                lotDetailEditSamplingPercentage.value = '';
            }

            if (!needsHybridSampling) {
                if (lotDetailEditPhysicalSamplingPercentage) lotDetailEditPhysicalSamplingPercentage.value = '';
                if (lotDetailEditContactSamplingPercentage) lotDetailEditContactSamplingPercentage.value = '';
            }
        }

        function openModal(modal) {
            modal?.classList.remove('hidden');
            modal?.classList.add('flex');
        }

        function closeModal(modal) {
            if (modal?.querySelector('[data-upload-busy]')) return;
            modal?.classList.add('hidden');
            modal?.classList.remove('flex');
        }

        function setPhysicalVisitsStatus(message, color = 'var(--gc-text-soft)') {
            if (!physicalVisitsStatus) return;

            physicalVisitsStatus.textContent = message;
            physicalVisitsStatus.style.color = color;
            physicalVisitsStatus.classList.remove('hidden');
        }

        function statsExclusionStatusText(appointment) {
            if (!appointment.excluded_from_lot_stats) {
                return 'Ce dossier compte actuellement dans les statistiques et objectifs du lot.';
            }

            const excludedAt = formatDateTime(appointment.excluded_from_lot_stats_at);
            const excludedBy = appointment.excluded_from_lot_stats_by_name
                ? ` par ${appointment.excluded_from_lot_stats_by_name}`
                : '';

            return `Ce dossier ne compte plus dans les statistiques du lot depuis le ${excludedAt}${excludedBy}.`;
        }

        function configureStatsExclusionControls(appointment, statusElement, toggleElement) {
            if (!statusElement || !toggleElement) {
                return;
            }

            statusElement.textContent = statsExclusionStatusText(appointment);
            statusElement.style.color = appointment.excluded_from_lot_stats ? '#991b1b' : 'var(--gc-text-soft)';
            toggleElement.textContent = appointment.excluded_from_lot_stats
                ? 'Réintégrer dans les stats du lot'
                : 'Sortir des stats du lot';
            toggleElement.disabled = !appointment.stats_exclusion_update_url;
        }

        async function toggleStatsExclusion(appointment, statusElement, toggleElement) {
            if (!appointment?.stats_exclusion_update_url || !toggleElement) {
                return;
            }

            toggleElement.disabled = true;
            toggleElement.textContent = 'Mise à jour...';

            try {
                const response = await fetch(appointment.stats_exclusion_update_url, {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                    body: JSON.stringify({
                        excluded_from_lot_stats: !appointment.excluded_from_lot_stats,
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Mise à jour impossible.');
                }

                statusElement.textContent = `${payload.message || 'Statut mis à jour.'} Rechargement des statistiques...`;
                statusElement.style.color = '#15803d';
                window.setTimeout(() => window.location.reload(), 650);
            } catch (error) {
                statusElement.textContent = error.message || 'Mise à jour impossible.';
                statusElement.style.color = '#be123c';
                toggleElement.disabled = false;
                toggleElement.textContent = appointment.excluded_from_lot_stats
                    ? 'Réintégrer dans les stats du lot'
                    : 'Sortir des stats du lot';
            }
        }

        function configureResetProcessingControls(appointment, statusElement, buttonElement) {
            if (!statusElement || !buttonElement) {
                return;
            }

            const canReset = Boolean(appointment?.can_reset_processing && appointment?.reset_processing_url);

            statusElement.textContent = canReset
                ? 'Le dossier peut être remis dans le flux de traitement du lot.'
                : 'Aucun traitement à annuler pour ce dossier.';
            statusElement.style.color = canReset ? 'var(--gc-text-soft)' : '#64748b';
            buttonElement.disabled = !canReset;
            buttonElement.textContent = 'Remettre en non placé';
        }

        async function resetLotAppointmentProcessing(appointment, statusElement, buttonElement) {
            if (!appointment?.reset_processing_url || !buttonElement || buttonElement.disabled) {
                return;
            }

            buttonElement.disabled = true;
            buttonElement.textContent = 'Remise à traiter...';
            statusElement.textContent = 'Suppression de l’état de traitement et recalcul des statistiques...';
            statusElement.style.color = 'var(--gc-text-soft)';

            try {
                const response = await fetch(appointment.reset_processing_url, {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Remise à traiter impossible.');
                }

                statusElement.textContent = `${payload.message || 'Dossier remis à traiter.'} Rechargement des statistiques...`;
                statusElement.style.color = '#15803d';
                window.setTimeout(() => window.location.reload(), 650);
            } catch (error) {
                statusElement.textContent = error.message || 'Remise à traiter impossible.';
                statusElement.style.color = '#be123c';
                buttonElement.disabled = false;
                buttonElement.textContent = 'Remettre en non placé';
            }
        }

        function setGlobalPlusFormStatus(message, color = 'var(--gc-text-soft)') {
            if (!physicalGlobalPlusFormStatus) return;

            physicalGlobalPlusFormStatus.textContent = message;
            physicalGlobalPlusFormStatus.style.color = color;
            physicalGlobalPlusFormStatus.classList.remove('hidden');
        }

        function clearGlobalPlusFormStatus() {
            physicalGlobalPlusFormStatus?.classList.add('hidden');
            if (physicalGlobalPlusFormStatus) {
                physicalGlobalPlusFormStatus.textContent = '';
            }
        }

        let globalPlusPollTimer;
        let globalPlusPollGeneration = 0;

        function watchGlobalPlusStatus(appointment, delay = 3000) {
            window.clearTimeout(globalPlusPollTimer);
            const generation = ++globalPlusPollGeneration;
            if (!appointment?.global_plus_processing || !appointment.global_plus_status_url) return;
            globalPlusPollTimer = window.setTimeout(async () => {
                if ((appointment.is_contact_processed ? contactModal : physicalModal)?.classList.contains('hidden') || globalPlusRow?.id !== appointment.id) return;
                try {
                    const response = await fetch(appointment.global_plus_status_url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) throw new Error('Suivi Global+ indisponible');
                    const payload = await response.json();
                    if (generation !== globalPlusPollGeneration || globalPlusRow?.id !== appointment.id) return;
                    globalPlusRow = payload.appointment;
                    updateLotAppointmentState(payload.appointment);
                    configureGlobalPlusStatus(payload.appointment);
                } catch (error) {
                    if (generation === globalPlusPollGeneration) watchGlobalPlusStatus(appointment, 10000);
                }
            }, delay);
        }

        function configureGlobalPlusStatus(appointment) {
            document.getElementById('lot-physical-global-plus-manual')?.classList.toggle('hidden', !appointment.can_mark_global_plus_manual);
            watchGlobalPlusStatus(appointment);
            const meta = globalPlusStatusMeta(appointment);
            const hasDemand = Boolean(appointment.global_plus_demand_id);
            const canCreate = Boolean(appointment.can_create_global_plus);
            const canSyncDocuments = Boolean(appointment.can_sync_global_plus_documents);
            if (physicalGlobalPlusClient) physicalGlobalPlusClient.disabled = hasDemand;
            if (physicalGlobalPlusVersion) physicalGlobalPlusVersion.disabled = hasDemand;
            if (hasDemand) document.getElementById('lot-physical-global-plus-client-confirmation').classList.add('hidden');
            updatePhysicalGlobalPlusSubmit();

            if (physicalGlobalPlusBadge) {
                physicalGlobalPlusBadge.textContent = appointment.global_plus_status_label || 'Non créé';
                physicalGlobalPlusBadge.style.background = meta.background;
                physicalGlobalPlusBadge.style.color = meta.color;
            }

            if (physicalGlobalPlusSummary) {
                physicalGlobalPlusSummary.textContent = appointment.global_plus_processing ? appointment.global_plus_status_label
                    : appointment.global_plus_status === 'creation_uncertain' ? 'Création à vérifier avec Global+ avant tout nouvel envoi.'
                    : appointment.global_plus_status === 'appointment_sent' ? `Dossier ${appointment.global_plus_demand_id} : Global+ a accepté l’affectation, mais ne renvoie pas les champs permettant de la vérifier. À contrôler dans Global+.` : hasDemand
                    ? `Référence Global+ ${appointment.global_plus_demand_id}.`
                    : (canCreate ? 'Prêt à créer dans Global+.' : 'Le dossier doit être placé physiquement avant l’envoi Global+.');
            }

            if (physicalGlobalPlusError) {
                physicalGlobalPlusError.textContent = appointment.global_plus_error_message || '';
                physicalGlobalPlusError.classList.toggle('hidden', !appointment.global_plus_error_message);
            }

            if (physicalGlobalPlusOpen) {
                physicalGlobalPlusOpen.disabled = !canCreate;
                physicalGlobalPlusOpen.textContent = appointment.global_plus_status === 'appointment_failed' ? 'Réessayer l’affectation du technicien' : (hasDemand ? 'Déjà ajouté à Global+' : 'Ajouter à Global+');
                if (appointment.global_plus_processing) {
                    physicalGlobalPlusOpen.innerHTML = '<span class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span> Traitement Global+ en cours';
                }
            }

            if (physicalGlobalPlusSyncDocuments) {
                physicalGlobalPlusSyncDocuments.classList.toggle('hidden', !canSyncDocuments);
                physicalGlobalPlusSyncDocuments.disabled = !canSyncDocuments;
            }

            if (!canCreate) {
                physicalGlobalPlusForm?.classList.add('hidden');
            }
        }

        document.getElementById('lot-physical-global-plus-manual')?.addEventListener('click', async (event) => {
            const appointment = globalPlusRow;
            if (!appointment?.can_mark_global_plus_manual || !window.confirm('Confirmer que le dossier a déjà été ajouté à la main dans Global+ ?')) return;
            const button = event.currentTarget;
            button.disabled = true;
            try {
                const response = await fetch(appointment.global_plus_update_url, {
                    method: 'PATCH', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': lotDetailCsrfToken },
                    body: JSON.stringify({ mark_added_manually: true }),
                });
                const payload = await response.json();
                if (!response.ok || !payload.appointment) throw new Error(payload.message || 'Impossible de confirmer.');
                updateLotAppointmentState(payload.appointment);
                if (globalPlusRow?.id === appointment.id) {
                    globalPlusRow = payload.appointment;
                    configureGlobalPlusStatus(payload.appointment);
                }
            } catch (error) {
                if (globalPlusRow?.id === appointment.id && physicalGlobalPlusError) {
                    physicalGlobalPlusError.classList.remove('hidden');
                    physicalGlobalPlusError.textContent = error.message || 'Impossible de confirmer.';
                }
            } finally { button.disabled = false; }
        });

        function option(label, value = '', selected = false, disabled = false) {
            return `<option value="${escapeHtml(value)}" ${selected ? 'selected' : ''} ${disabled ? 'disabled' : ''}>${escapeHtml(label)}</option>`;
        }

        function updateGlobalPlusClientSelection() {
            const client = (currentGlobalPlusReferences?.clients || []).find((item) => String(item.address_id) === physicalGlobalPlusClient.value);
            const matched = (currentGlobalPlusReferences?.matching_client_address_ids || []).map(String).includes(physicalGlobalPlusClient.value);
            const needsConfirmation = Boolean(client) && !matched && !physicalGlobalPlusClient.disabled;
            const confirmation = document.getElementById('lot-physical-global-plus-client-confirmation');
            physicalGlobalPlusClientConfirmed.checked = false;
            confirmation.classList.toggle('hidden', !needsConfirmation);
            confirmation.classList.toggle('flex', needsConfirmation);
            document.getElementById('lot-physical-global-plus-client-summary').textContent = client
                ? [client.label, client.address, [client.postal_code, client.city].filter(Boolean).join(' ')].filter(Boolean).join(' · ')
                : 'Choisis le délégataire dans Global+, pas le client bénéficiaire de l’inspection.';
        }

        physicalGlobalPlusClient?.addEventListener('change', updateGlobalPlusClientSelection);

        function updatePhysicalGlobalPlusSubmit() {
            return window.TechCalendarGlobalPlus?.updateSubmit(physicalGlobalPlusForm, physicalGlobalPlusSubmit, {
                available: Boolean(globalPlusRow?.can_create_global_plus && !globalPlusSending && !physicalGlobalPlusForm?.classList.contains('hidden')),
                references: currentGlobalPlusReferences,
                retry: Boolean(globalPlusRow?.global_plus_demand_id),
                client: physicalGlobalPlusClient, version: physicalGlobalPlusVersion, controller: physicalGlobalPlusController,
                clientConfirmed: physicalGlobalPlusClientConfirmed, installer: physicalGlobalPlusInstaller, installerName: physicalGlobalPlusInstallerName,
            });
        }

        function populateGlobalPlusReferences(appointment, references) {
            currentGlobalPlusReferences = references || {};
            const versions = Array.isArray(currentGlobalPlusReferences.intervention_versions)
                ? currentGlobalPlusReferences.intervention_versions
                : [];
            const installers = Array.isArray(currentGlobalPlusReferences.installers)
                ? currentGlobalPlusReferences.installers
                : [];
            const controllers = Array.isArray(currentGlobalPlusReferences.controllers)
                ? currentGlobalPlusReferences.controllers
                : [];
            const suggestedVersion = String(currentGlobalPlusReferences.suggested_version_formulaire_id || '');
            if (physicalGlobalPlusClient) {
                const selectedClient = String((appointment.global_plus_demand_id
                    ? currentGlobalPlusReferences.existing_client_address_id || currentGlobalPlusReferences.suggested_client_address_id
                    : currentGlobalPlusReferences.suggested_client_address_id) || '');
                physicalGlobalPlusClient.innerHTML = [
                    option('Choisir le client Global+', ''),
                    ...(currentGlobalPlusReferences.clients || []).map((client) => option(
                        client.label || `Client ${client.address_id}`, client.address_id, String(client.address_id) === selectedClient,
                        (currentGlobalPlusReferences.matching_client_address_ids || []).length > 0 && !currentGlobalPlusReferences.matching_client_address_ids.map(String).includes(String(client.address_id)),
                    )),
                ].join('');
                physicalGlobalPlusClient.disabled = Boolean(appointment.global_plus_demand_id);
            }
            document.getElementById('lot-physical-global-plus-delegataire').textContent = `Délégataire du lot : ${currentGlobalPlusReferences.delegataire || 'non renseigné'}`;
            updateGlobalPlusClientSelection();
            physicalGlobalPlusSubmit.textContent = appointment.global_plus_demand_id ? 'Réessayer l’affectation' : 'Créer le dossier Global+';
            const savedInstaller = currentGlobalPlusReferences.existing_installer;
            const suggestedInstaller = String((savedInstaller ? savedInstaller.address_id : currentGlobalPlusReferences.suggested_installer_address_id) || '');
            const suggestedController = String(currentGlobalPlusReferences.suggested_controller_id || '');
            document.getElementById('lot-physical-global-plus-installer-hint').textContent = appointment.global_plus_demand_id
                ? 'Installateur déjà transmis : conservé à l’identique. Cette reprise concerne uniquement le technicien et les horaires.'
                : 'Si l’installateur n’est pas dans la liste, la saisie manuelle ci-dessous sera envoyée.';

            if (physicalGlobalPlusVersion) {
                physicalGlobalPlusVersion.disabled = Boolean(appointment.global_plus_demand_id);
                physicalGlobalPlusVersion.innerHTML = [
                    option('Choisir une prestation Global+', ''),
                    ...versions.map((version) => option(
                        `${version.label || version.code} · ${version.code || version.version_formulaire_id}`,
                        version.version_formulaire_id,
                        String(version.version_formulaire_id) === suggestedVersion,
                    )),
                ].join('');
            }

            if (physicalGlobalPlusInstaller) {
                physicalGlobalPlusInstaller.disabled = Boolean(appointment.global_plus_demand_id);
                physicalGlobalPlusInstaller.innerHTML = [
                    option('Saisie manuelle / installateur du dossier', ''),
                    ...(suggestedInstaller && savedInstaller && !installers.some((item) => String(item.address_id) === suggestedInstaller)
                        ? [option(savedInstaller.name || 'Installateur enregistré', suggestedInstaller, true)] : []),
                    ...installers.map((installer) => option(
                        `${installer.label || installer.name}${installer.siren ? ` · ${installer.siren}` : ''}${installer.blocked ? ' · bloqué' : ''}`,
                        installer.address_id,
                        String(installer.address_id) === suggestedInstaller,
                        Boolean(installer.blocked),
                    )),
                ].join('');
            }

            if (physicalGlobalPlusController) {
                physicalGlobalPlusController.disabled = Boolean(appointment.is_contact_processed);
                physicalGlobalPlusController.innerHTML = [
                    option('Choisir un technicien Global+', ''),
                    ...controllers.map((controller) => option(
                        `${controller.name || 'Technicien'} · ${controller.email || 'email non renseigné'}${controller.active === false ? ' · inactif' : ''}`,
                        controller.id,
                        String(controller.id) === suggestedController,
                        controller.active === false,
                    )),
                ].join('');
            }

            if (physicalGlobalPlusControllerSummary) {
                const controller = controllers.find((item) => String(item.id) === suggestedController);

                physicalGlobalPlusControllerSummary.textContent = controller
                    ? `${controller.name || 'Technicien'} · ${controller.email || 'email non renseigné'}`
                    : 'Aucun technicien Global+ actif trouvé avec le même email. Sélectionne le technicien Global+ à utiliser.';
            }

            const installerFields = [
                [physicalGlobalPlusInstallerName, 'name', appointment.installer_name],
                [physicalGlobalPlusInstallerSiren, 'siren', appointment.installer_siren],
                [physicalGlobalPlusInstallerAddress, 'address'],
                [physicalGlobalPlusInstallerPostalCode, 'postal_code'],
                [physicalGlobalPlusInstallerCity, 'city'],
                [physicalGlobalPlusInstallerPhone, 'phone'],
            ];
            installerFields.forEach(([field, key, fallback]) => {
                if (!field) return;
                field.value = savedInstaller ? (savedInstaller[key] || '') : (fallback || '');
                field.readOnly = Boolean(appointment.global_plus_demand_id);
            });
            if (!savedInstaller) fillGlobalPlusInstallerFieldsFromSelection();

            if (physicalGlobalPlusTitle) {
                physicalGlobalPlusTitle.value = currentGlobalPlusReferences.default_title ?? '';
                physicalGlobalPlusTitle.closest('label').hidden = Boolean(appointment.global_plus_demand_id);
            }

            if (physicalGlobalPlusSubTitle) {
                physicalGlobalPlusSubTitle.value = currentGlobalPlusReferences.default_sub_title ?? '';
                document.getElementById('lot_physical_global_plus_reference_hint').textContent = currentGlobalPlusReferences.sub_title_hint ?? '';
                physicalGlobalPlusSubTitle.closest('label').hidden = Boolean(appointment.global_plus_demand_id);
            }

            if (physicalGlobalPlusPrecariousness) {
                physicalGlobalPlusPrecariousness.value = '';
                physicalGlobalPlusPrecariousness.disabled = Boolean(appointment.global_plus_demand_id);
            }

            if (physicalGlobalPlusSendDocuments) {
                physicalGlobalPlusSendDocuments.checked = true;
                physicalGlobalPlusSendDocuments.disabled = Boolean(appointment.global_plus_demand_id);
            }
            physicalGlobalPlusForm.dispatchEvent(new Event('global-plus:installer-reset'));
        }

        function selectedGlobalPlusInstaller() {
            const selectedAddressId = String(physicalGlobalPlusInstaller?.value || '');

            if (!selectedAddressId || !currentGlobalPlusReferences?.installers) {
                return null;
            }

            return currentGlobalPlusReferences.installers.find((installer) => String(installer.address_id) === selectedAddressId) || null;
        }

        function fillGlobalPlusInstallerFieldsFromSelection() {
            const installer = selectedGlobalPlusInstaller();

            if (!installer) {
                physicalGlobalPlusInstallerName.value = globalPlusRow?.installer_name || physicalGlobalPlusInstallerName.value || '';
                return;
            }

            physicalGlobalPlusInstallerName.value = installer.name || installer.label || '';
            physicalGlobalPlusInstallerSiren.value = installer.siren || '';
            physicalGlobalPlusInstallerAddress.value = installer.address || '';
            physicalGlobalPlusInstallerPostalCode.value = installer.postal_code || '';
            physicalGlobalPlusInstallerCity.value = installer.city || '';
            physicalGlobalPlusInstallerPhone.value = installer.phone || '';
        }

        async function loadGlobalPlusReferences(appointment) {
            if (!appointment?.global_plus_references_url) {
                throw new Error('Référentiel Global+ indisponible.');
            }

            if (globalPlusReferencesCache.has(String(appointment.id))) {
                return globalPlusReferencesCache.get(String(appointment.id));
            }

            setGlobalPlusFormStatus('Chargement des référentiels Global+...');

            const response = await fetch(appointment.global_plus_references_url, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();

            if (!response.ok || payload.configured === false) {
                throw new Error(payload.message || 'Référentiels Global+ indisponibles.');
            }

            globalPlusReferencesCache.set(String(appointment.id), payload);

            return payload;
        }

        async function openGlobalPlusCreateForm() {
            const appointment = globalPlusRow;

            if (!appointment?.can_create_global_plus) {
                return;
            }

            physicalGlobalPlusForm?.classList.toggle('hidden');
            currentGlobalPlusReferences = null;
            updatePhysicalGlobalPlusSubmit();

            if (physicalGlobalPlusForm?.classList.contains('hidden')) {
                return;
            }

            clearGlobalPlusFormStatus();

            try {
                const references = await loadGlobalPlusReferences(appointment);
                if (globalPlusRow !== appointment || physicalGlobalPlusForm.classList.contains('hidden')) return;
                populateGlobalPlusReferences(appointment, references);
                clearGlobalPlusFormStatus();
            } catch (error) {
                if (globalPlusRow !== appointment) return;
                setGlobalPlusFormStatus(error.message || 'Impossible de charger Global+.', '#be123c');
            } finally {
                updatePhysicalGlobalPlusSubmit();
            }
        }

        async function submitGlobalPlusCreate() {
            const appointment = globalPlusRow;

            if (!appointment?.global_plus_store_url || !updatePhysicalGlobalPlusSubmit()) {
                return;
            }

            globalPlusSending = true;
            updatePhysicalGlobalPlusSubmit();
            physicalGlobalPlusSubmit.textContent = 'Envoi et vérification en cours...';
            setGlobalPlusFormStatus(appointment.global_plus_demand_id ? 'Reprise de l’affectation du technicien, sans recréer le dossier ni modifier le client...' : 'Création du dossier dans Global+...');

            try {
                const response = await fetch(appointment.global_plus_store_url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                    body: JSON.stringify(appointment.global_plus_demand_id ? { controller_id: Number(physicalGlobalPlusController.value) } : {
                        version_formulaire_id: Number(physicalGlobalPlusVersion.value),
                        client_address_id: Number(physicalGlobalPlusClient.value),
                        client_delegataire_confirmed: physicalGlobalPlusClientConfirmed.checked,
                        controller_id: Number(physicalGlobalPlusController.value),
                        installer_address_id: physicalGlobalPlusInstaller?.value ? Number(physicalGlobalPlusInstaller.value) : null,
                        installer_name: physicalGlobalPlusInstallerName?.value || null,
                        installer_siren: physicalGlobalPlusInstallerSiren?.value || null,
                        installer_phone: physicalGlobalPlusInstallerPhone?.value || null,
                        installer_address: physicalGlobalPlusInstallerAddress?.value || null,
                        installer_postal_code: physicalGlobalPlusInstallerPostalCode?.value || null,
                        installer_city: physicalGlobalPlusInstallerCity?.value || null,
                        precariousness: physicalGlobalPlusPrecariousness?.value ? Number(physicalGlobalPlusPrecariousness.value) : null,
                        send_documents: Boolean(physicalGlobalPlusSendDocuments?.checked),
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Création Global+ impossible.');
                }

                const updatedAppointment = payload.appointment || appointment;
                globalPlusReferencesCache.delete(String(appointment.id));
                updateLotAppointmentState(updatedAppointment);
                if (globalPlusRow?.id !== appointment.id) return;
                globalPlusRow = updatedAppointment;
                configureGlobalPlusStatus(updatedAppointment);
                if (updatedAppointment.is_contact_processed) renderLotDocumentsList(updatedAppointment, contactDocumentsList, contactDocumentsCount);
                else renderLotDocumentsList(updatedAppointment, physicalDocumentsList, physicalDocumentsCount);
                physicalGlobalPlusForm?.classList.toggle('hidden', !payload.warning);
                setGlobalPlusFormStatus(payload.message || 'Dossier créé dans Global+.', payload.warning ? '#be123c' : '#15803d');
            } catch (error) {
                if (globalPlusRow?.id !== appointment.id) return;
                setGlobalPlusFormStatus(error.message || 'Création Global+ impossible.', '#be123c');
            } finally {
                globalPlusSending = false;
                updatePhysicalGlobalPlusSubmit();
                if (globalPlusRow?.id === appointment.id) {
                    physicalGlobalPlusSubmit.textContent = globalPlusRow.global_plus_demand_id ? 'Confirmer l’affectation' : 'Créer le dossier Global+';
                }
            }
        }

        async function syncGlobalPlusDocuments() {
            const appointment = globalPlusRow;

            if (!appointment?.global_plus_documents_sync_url || !physicalGlobalPlusSyncDocuments) {
                return;
            }

            physicalGlobalPlusSyncDocuments.disabled = true;
            physicalGlobalPlusSyncDocuments.textContent = 'Synchronisation...';

            try {
                const response = await fetch(appointment.global_plus_documents_sync_url, {
                    method: 'PUT',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Synchronisation Global+ impossible.');
                }

                const updatedAppointment = payload.appointment || appointment;
                updateLotAppointmentState(updatedAppointment);
                if (globalPlusRow?.id !== appointment.id) return;
                globalPlusRow = updatedAppointment;
                configureGlobalPlusStatus(updatedAppointment);
                if (updatedAppointment.is_contact_processed) renderLotDocumentsList(updatedAppointment, contactDocumentsList, contactDocumentsCount);
                else renderLotDocumentsList(updatedAppointment, physicalDocumentsList, physicalDocumentsCount);
                setGlobalPlusFormStatus(payload.message || 'Documents synchronisés avec Global+.', '#15803d');
            } catch (error) {
                setGlobalPlusFormStatus(error.message || 'Synchronisation Global+ impossible.', '#be123c');
            } finally {
                physicalGlobalPlusSyncDocuments.disabled = false;
                physicalGlobalPlusSyncDocuments.textContent = 'Synchroniser les documents';
            }
        }

        const importedHeaderFields = [
            ['Adresse de visite', 'address'], ['Code postal', 'postal_code'], ['Ville', 'city'], ['Email', 'customer_email'],
            ['Adresse du siège', 'beneficiary_address'], ['Code postal du siège', 'beneficiary_postal_code'],
            ['Ville du siège', 'beneficiary_city'], ['SIREN du professionnel', 'installer_siren'],
        ];
        function renderImportedHeader(modal, appointment) {
            modal.querySelector('[data-lot-imported-fields]').innerHTML = infoGrid(importedHeaderFields.map(([label, key]) => [label, appointment[key]]));
        }
        const columnToggles = [...document.querySelectorAll('[data-lot-toggle-column]')];
        const updateVisibleColumns = () => columnToggles.forEach(input => {
            document.querySelectorAll(`#lot-dossiers-table [data-lot-file-column="${input.dataset.lotToggleColumn}"]`).forEach(cell => { cell.hidden = !input.checked; });
        });
        columnToggles.forEach(input => input.addEventListener('change', updateVisibleColumns));
        document.addEventListener('techcalendar:filters-updated', updateVisibleColumns);

        function renderPhysicalInformation(appointment) {
            physicalInfos.innerHTML = infoGrid([
                ['Statut', appointment.status_label],
                ...(appointment.post_visit_status ? [['Traitement du dossier', appointment.post_visit_status]] : []),
                ...(appointment.post_visit_outcome ? [['Conclusion du contrôle', appointment.post_visit_outcome + ' (' + appointment.post_visit_validation + ')']] : []),
                ['Technicien', appointment.placed_technician_name],
                ['Date du RDV', formatDateTime(appointment.placed_at)],
                ['Prestation', appointment.placed_service_label],
                ['Raison sociale bénéficiaire', appointment.company_name],
                ['Nom du site', appointment.site_name],
                ['Installateur', appointment.installer_name],
                ['Téléphone', appointment.customer_phone],
                ['Adresse', fullAddress(appointment)],
                ['Référence', appointment.external_reference],
                ['Satisfaction physique', appointment.physical_satisfaction === null || appointment.physical_satisfaction === undefined ? '-' : (appointment.physical_satisfaction ? 'Satisfaisant' : 'Non satisfaisant')],
            ]);
        }

        function renderContactInformation(appointment) {
            contactInfos.innerHTML = infoGrid([
                ['Statut', appointment.status_label],
                ['Traité le', formatDateTime(appointment.contact_processed_at)],
                ['Traité par', appointment.contact_processed_by_name],
                ['Raison sociale bénéficiaire', appointment.company_name],
                ['Nom du site', appointment.site_name],
                ['Installateur', appointment.installer_name],
                ['Téléphone', appointment.customer_phone],
                ['Adresse', fullAddress(appointment)],
                ['Référence', appointment.external_reference],
            ]);
        }

        function showGlobalPlusFor(appointment, host) {
            globalPlusRow = appointment;
            document.getElementById(host).append(document.getElementById('lot-physical-global-plus-card'));
            physicalGlobalPlusForm?.classList.add('hidden');
            currentGlobalPlusReferences = null;
            configureGlobalPlusStatus(appointment);
            clearGlobalPlusFormStatus();
        }

        function openPhysicalDetail(appointment) {
            renderImportedHeader(physicalModal, appointment);
            window.TechCalendarLot?.open(document.getElementById('lot-physical-follow-up'), appointment);
            currentPhysicalLotAppointment = appointment;
            const postVisitLink = document.getElementById('lot-physical-post-visit');
            if (postVisitLink) {
                postVisitLink.classList.toggle('hidden', !appointment.post_visit_url);
                if (appointment.post_visit_url) postVisitLink.href = appointment.post_visit_url;
                else postVisitLink.removeAttribute('href');
            }
            physicalTitle.textContent = customerLabel(appointment);
            physicalSubtitle.textContent = appointment.is_placed
                ? 'RDV physique placé'
                : 'Dossier non encore placé physiquement';
            renderPhysicalInformation(appointment);

            physicalVisitsInput.value = appointment.unsuccessful_visits_count ?? 0;
            physicalVisitsInput.disabled = !appointment.can_update_visits;
            physicalVisitsSubmit.disabled = !appointment.can_update_visits;
            physicalVisitsStatus.classList.add('hidden');
            stageDocumentFiles(physicalDocumentsUploadContext, []);
            renderLotDocumentsList(appointment, physicalDocumentsList, physicalDocumentsCount);
            clearDocumentUploadStatus(physicalDocumentsUploadStatus);

            if (appointment.tracking_url) {
                physicalTrackingLink.href = appointment.tracking_url;
                physicalTrackingWrap.classList.remove('hidden');
            } else {
                physicalTrackingWrap.classList.add('hidden');
            }

            configureStatsExclusionControls(appointment, physicalStatsExclusionStatus, physicalStatsExclusionToggle);
            configureResetProcessingControls(appointment, physicalResetProcessingStatus, physicalResetProcessingButton);
            showGlobalPlusFor(appointment, 'lot-physical-global-host');
            openModal(physicalModal);
            window.setTimeout(() => {
                renderLotDetailMap('lot-physical-detail-map', 'lot-physical-detail-map-status', appointment);
            }, 80);
        }

        function openContactDetail(appointment) {
            renderImportedHeader(contactModal, appointment);
            window.TechCalendarLot?.open(document.getElementById('lot-contact-follow-up'), appointment);
            currentContactLotAppointment = appointment;
            contactTitle.textContent = customerLabel(appointment);
            contactSubtitle.textContent = appointment.contact_satisfaction === null || appointment.contact_satisfaction === undefined
                ? 'Contact non qualifié'
                : (appointment.contact_satisfaction ? 'Contact satisfaisant' : 'Contact non satisfaisant');
            renderContactInformation(appointment);
            contactComment.classList.add('gc-comment-body');
            const comment = appointment.contact_comment || appointment.comment || 'Aucun commentaire renseigné.';
            if (window.TechCalendarComments) contactComment.innerHTML = window.TechCalendarComments.html(comment);
            else contactComment.textContent = comment;
            stageDocumentFiles(contactDocumentsUploadContext, []);
            renderLotDocumentsList(appointment, contactDocumentsList, contactDocumentsCount);
            clearDocumentUploadStatus(contactDocumentsUploadStatus);

            configureStatsExclusionControls(appointment, contactStatsExclusionStatus, contactStatsExclusionToggle);
            configureResetProcessingControls(appointment, contactResetProcessingStatus, contactResetProcessingButton);
            showGlobalPlusFor(appointment, 'lot-contact-global-host');
            openModal(contactModal);
            window.setTimeout(() => {
                renderLotDetailMap('lot-contact-detail-map', 'lot-contact-detail-map-status', appointment);
            }, 80);
        }

        const focusedAppointment = @json($focusedAppointment);
        if (focusedAppointment) {
            if (focusedAppointment.is_contact_processed || focusedAppointment.processing_mode === 'contact') openContactDetail(focusedAppointment);
            else openPhysicalDetail(focusedAppointment);
        }

        document.addEventListener('click', event => {
            const button = event.target.closest('.lot-appointment-detail-trigger');
            if (!button) return;
            const appointment = lotAppointmentDetails.get(String(button.dataset.lotAppointmentId));

            if (!appointment) {
                return;
            }

            if (appointment.is_contact_processed || appointment.processing_mode === 'contact') {
                openContactDetail(appointment);
                return;
            }

            openPhysicalDetail(appointment);
        });

        const boundLotRows = new WeakSet();
        const bindLotRows = () => {
            document.querySelectorAll('[data-lot-appointment-row]').forEach((row) => {
                if (boundLotRows.has(row)) return;
                boundLotRows.add(row);
                row.addEventListener('mouseenter', (event) => {
                    const appointment = lotAppointmentDetails.get(String(row.dataset.lotAppointmentId));

                    showLotAppointmentTooltip(event, appointment);
                });
                row.addEventListener('mousemove', moveLotAppointmentTooltip);
                row.addEventListener('mouseleave', hideLotAppointmentTooltip);
            });
        };
        bindLotRows();
        document.addEventListener('techcalendar:filters-before-update', hideLotAppointmentTooltip);
        document.addEventListener('techcalendar:filters-updated', bindLotRows);

        document.getElementById('lot-physical-detail-edit')?.addEventListener('click', () => {
            if (currentPhysicalLotAppointment) window.TechCalendarLot?.edit(currentPhysicalLotAppointment);
        });
        document.getElementById('lot-contact-detail-edit')?.addEventListener('click', () => {
            if (currentContactLotAppointment) window.TechCalendarLot?.edit(currentContactLotAppointment);
        });
        document.addEventListener('techcalendar:lot-row-updated', event => {
            const row = event.detail;
            if (!row?.id) return;
            lotAppointmentDetails.set(String(row.id), row);
            if (currentContactLotAppointment?.id === row.id) { currentContactLotAppointment = row; contactTitle.textContent = customerLabel(row); renderContactInformation(row); }
            if (currentPhysicalLotAppointment?.id === row.id) { currentPhysicalLotAppointment = row; physicalTitle.textContent = customerLabel(row); renderPhysicalInformation(row); }
        });
        physicalClose?.addEventListener('click', () => closeModal(physicalModal));
        contactClose?.addEventListener('click', () => closeModal(contactModal));
        physicalStatsExclusionToggle?.addEventListener('click', () => {
            toggleStatsExclusion(currentPhysicalLotAppointment, physicalStatsExclusionStatus, physicalStatsExclusionToggle);
        });
        contactStatsExclusionToggle?.addEventListener('click', () => {
            toggleStatsExclusion(currentContactLotAppointment, contactStatsExclusionStatus, contactStatsExclusionToggle);
        });
        physicalResetProcessingButton?.addEventListener('click', () => {
            resetLotAppointmentProcessing(currentPhysicalLotAppointment, physicalResetProcessingStatus, physicalResetProcessingButton);
        });
        contactResetProcessingButton?.addEventListener('click', () => {
            resetLotAppointmentProcessing(currentContactLotAppointment, contactResetProcessingStatus, contactResetProcessingButton);
        });
        physicalGlobalPlusOpen?.addEventListener('click', openGlobalPlusCreateForm);
        physicalGlobalPlusForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            submitGlobalPlusCreate();
        });
        physicalGlobalPlusForm?.addEventListener('input', updatePhysicalGlobalPlusSubmit);
        physicalGlobalPlusForm?.addEventListener('change', updatePhysicalGlobalPlusSubmit);
        physicalGlobalPlusInstaller?.addEventListener('change', fillGlobalPlusInstallerFieldsFromSelection);
        physicalGlobalPlusSyncDocuments?.addEventListener('click', syncGlobalPlusDocuments);

        physicalVisitsForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (!currentPhysicalLotAppointment?.visits_update_url || physicalVisitsSubmit.disabled) {
                return;
            }

            physicalVisitsSubmit.disabled = true;
            physicalVisitsSubmit.textContent = 'Enregistrement...';
            setPhysicalVisitsStatus('Mise à jour du nombre de portes...');

            try {
                const response = await fetch(currentPhysicalLotAppointment.visits_update_url, {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': lotDetailCsrfToken,
                    },
                    body: JSON.stringify({
                        unsuccessful_visits_count: Number(physicalVisitsInput.value || 0),
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Mise à jour impossible.');
                }

                const updatedAppointment = payload.appointment;
                lotAppointmentDetails.set(String(updatedAppointment.id), updatedAppointment);
                currentPhysicalLotAppointment = updatedAppointment;

                document.querySelectorAll(`[data-lot-appointment-portes="${updatedAppointment.id}"]`).forEach((element) => {
                    element.textContent = `Portes : ${updatedAppointment.unsuccessful_visits_count ?? 0}`;
                });

                setPhysicalVisitsStatus(payload.message || 'Nombre de portes mis à jour.', '#15803d');
            } catch (error) {
                setPhysicalVisitsStatus(error.message || 'Mise à jour impossible.', '#be123c');
            } finally {
                physicalVisitsSubmit.disabled = !currentPhysicalLotAppointment?.can_update_visits;
                physicalVisitsSubmit.textContent = 'Enregistrer les portes';
            }
        });
    </script>

    <style>
        .lot-chart-ring {
            align-items: center;
            background:
                radial-gradient(circle at center, #ffffff 0 58%, transparent 59%),
                conic-gradient(
                    #16a34a 0 calc(var(--satisfied) * 1%),
                    #dc2626 calc(var(--satisfied) * 1%) calc(var(--answered) * 1%),
                    #e2e8f0 calc(var(--answered) * 1%) 100%
                );
            border-radius: 9999px;
            display: flex;
            height: 104px;
            justify-content: center;
            width: 104px;
        }

        .lot-chart-ring span {
            color: var(--gc-text);
            font-size: 1rem;
            font-weight: 800;
        }
    </style>
</x-layouts.app>
