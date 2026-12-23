<x-layouts.app>
    @php
        $bookingConnectorsEnabled = $bookingConnectorsEnabled ?? ! config('crm.v2_enabled');
        $coffracApiStatus = $coffracApiStatus ?? [
            'state' => 'unavailable',
            'label' => 'API Cofrac indisponible',
            'detail' => 'Statut API Cofrac inconnu.',
            'count' => $crmAppointments->count(),
        ];
        $externalAppointmentSources = $externalAppointmentSources ?? [
            [
                'key' => 'coffrac',
                'label' => 'Cofrac',
                'refresh_label' => 'Actualiser Cofrac',
                'enabled' => true,
                'status' => $coffracApiStatus,
            ],
            [
                'key' => 'external_app_2',
                'label' => 'Connecteur 2',
                'refresh_label' => 'Actualiser connecteur 2',
                'enabled' => false,
                'status' => [
                    'state' => 'not_configured',
                    'label' => 'Connecteur 2 à connecter',
                    'detail' => 'Emplacement préparé pour une future application externe.',
                    'count' => 0,
                ],
            ],
            [
                'key' => 'external_app_3',
                'label' => 'Connecteur 3',
                'refresh_label' => 'Actualiser connecteur 3',
                'enabled' => false,
                'status' => [
                    'state' => 'not_configured',
                    'label' => 'Connecteur 3 à connecter',
                    'detail' => 'Emplacement préparé pour une future application externe.',
                    'count' => 0,
                ],
            ],
        ];
        $bookingMode = $bookingMode ?? 'create';
        $isReplacementMode = $bookingMode === 'replace';
    @endphp

    <div class="space-y-6">
        <x-workspace-heading :title="$bookingTitle ?? 'Prise de RDV'" :eyebrow="$bookingSection ?? 'Planning'" :description="$bookingSubtitle ?? 'Sélectionnez un dossier à placer pour trouver le technicien et le créneau adaptés.'">
            @if (config('crm.v2_enabled') && ! $isReplacementMode)
                <a class="gc-btn-secondary self-start md:self-auto" href="{{ route('planner.lot-appointment-requests') }}">
                    Demandes RDV des lots
                    @if ($portalLotRequestsCount ?? 0)
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900" aria-label="{{ $portalLotRequestsCount }} demande(s) en attente">{{ $portalLotRequestsCount }}</span>
                    @endif
                </a>
            @endif
            <button id="manual-booking-toggle" type="button" class="gc-btn-secondary self-start md:self-auto {{ $isReplacementMode ? 'hidden' : '' }}">
                <x-nav-icon name="plus" /> RDV manuel
            </button>
        </x-workspace-heading>
        @include('planner.partials.absence-block-modal')
        <ol class="gc-workflow-guide" aria-label="Parcours de prise de rendez-vous">
            <li><span class="gc-workspace-step" aria-hidden="true">1</span><div><strong>Choisir un dossier</strong><p>Une demande à placer ou un dossier issu d’un lot.</p></div></li>
            <li><span class="gc-workspace-step" aria-hidden="true">2</span><div><strong>Trouver un créneau</strong><p>Comparez les techniciens, disponibilités et trajets.</p></div></li>
            <li><span class="gc-workspace-step" aria-hidden="true">3</span><div><strong>Confirmer le RDV</strong><p>Vérifiez les informations avant de valider. Pour un contact téléphonique, renseignez directement le résultat.</p></div></li>
        </ol>

        <section id="booking-placement-confirmation" class="gc-card hidden overflow-hidden p-0">
            <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div class="p-6">
                    <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold" style="background:#dcfce7;color:#15803d;">
                        Placement confirmé
                    </span>
                    <h2 class="mt-4 text-2xl font-semibold" style="color:var(--gc-text);">Le rendez-vous a bien été placé</h2>
                    <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">
                        La prise de RDV est verrouillée sur cette page pour éviter un double placement accidentel.
                    </p>

                    <dl class="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="rounded-xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                            <dt class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Référence</dt>
                            <dd id="booking_confirmation_reference" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                        </div>
                        <div class="rounded-xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                            <dt class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Date</dt>
                            <dd id="booking_confirmation_date" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                        </div>
                        <div class="rounded-xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                            <dt class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Client</dt>
                            <dd id="booking_confirmation_customer" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                        </div>
                        <div class="rounded-xl border p-4" style="border-color:var(--gc-border);background:#ffffff;">
                            <dt class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Technicien</dt>
                            <dd id="booking_confirmation_technician" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                        </div>
                        <div class="rounded-xl border p-4 md:col-span-2" style="border-color:var(--gc-border);background:#ffffff;">
                            <dt class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Adresse</dt>
                            <dd id="booking_confirmation_address" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                        </div>
                    </dl>
                </div>

                <aside class="flex flex-col justify-between gap-6 p-6" style="background:linear-gradient(145deg,#31424c 0%,#1f2d35 100%);">
                    <div>
                        <p class="text-sm font-semibold" style="color:#f5df9a;">Prochaine action</p>
                        <p class="mt-2 text-sm leading-6 text-white/80">
                            Tu peux maintenant vérifier le rendez-vous dans le suivi ou repartir sur une nouvelle prise de RDV propre.
                        </p>
                    </div>
                    <div class="flex flex-col gap-3">
                        <a id="booking-confirmation-track-link" href="{{ route('planner.tracking') }}" class="gc-btn-primary justify-center text-center">
                            Suivre le RDV
                        </a>
                        <button id="booking-confirmation-new" type="button" class="gc-btn-soft justify-center">
                            Placer un autre RDV
                        </button>
                    </div>
                </aside>
            </div>

            <div id="booking-confirmation-global-plus-card" class="hidden border-t p-6" style="border-color:var(--gc-border);background:#ffffff;">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <h3 class="text-lg font-semibold" style="color:var(--gc-text);">Lier à Global+</h3>
                            <span id="booking-confirmation-global-plus-badge" class="rounded-full px-3 py-1 text-xs font-semibold"></span>
                        </div>
                        <p id="booking-confirmation-global-plus-summary" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>
                        <p id="booking-confirmation-global-plus-error" class="mt-2 hidden text-sm" style="color:#be123c;"></p>
                    </div>
                    <div class="flex flex-col gap-2 sm:flex-row lg:flex-col">
                        <button id="booking-confirmation-global-plus-open" type="button" class="gc-btn-primary justify-center disabled:cursor-not-allowed disabled:opacity-50">
                            Préparer Global+
                        </button>
                        <button id="booking-confirmation-global-plus-sync-documents" type="button" class="gc-btn-soft hidden justify-center disabled:cursor-not-allowed disabled:opacity-50">
                            Synchroniser les documents
                        </button>
                    </div>
                </div>

                <p id="booking-confirmation-global-plus-form-status" class="mt-3 hidden text-sm"></p>

                <form id="booking-confirmation-global-plus-form" class="mt-5 hidden space-y-4 rounded-2xl border p-4" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                    <div class="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
                        <section class="space-y-3">
                            <div>
                                <label class="gc-label" for="booking_confirmation_global_plus_client">Délégataire / client Global+</label>
                                <select id="booking_confirmation_global_plus_client" class="gc-input" required>
                                    <option value="">Choisir le client Global+</option>
                                </select>
                                <p id="booking-confirmation-global-plus-delegataire" class="mt-1 text-sm font-semibold"></p>
                                <p id="booking-confirmation-global-plus-client-summary" class="mt-1 text-xs" style="color:var(--gc-text-soft);"></p>
                                <label id="booking-confirmation-global-plus-client-confirmation" class="mt-2 hidden items-start gap-2 text-sm">
                                    <input id="booking_confirmation_global_plus_client_confirmed" type="checkbox" class="mt-1" />
                                    <span>Je confirme que ce client Global+ correspond au délégataire du lot, et non au bénéficiaire ou à l’installateur.</span>
                                </label>
                            </div>
                            <div>
                                <label class="gc-label" for="booking_confirmation_global_plus_version">Prestation Global+</label>
                                <select id="booking_confirmation_global_plus_version" class="gc-input" required>
                                    <option value="">Chargement...</option>
                                </select>
                            </div>

                            <div class="rounded-2xl border bg-white px-3 py-3 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">
                                <p class="font-semibold" style="color:var(--gc-text);">Technicien Global+ proposé</p>
                                <p id="booking-confirmation-global-plus-controller-summary" class="mt-1">Chargement...</p>
                                <label class="mt-3 block">
                                    <span class="gc-label">Technicien Global+</span>
                                    <select id="booking_confirmation_global_plus_controller_id" class="gc-input" required>
                                        <option value="">Chargement...</option>
                                    </select>
                                </label>
                            </div>

                        </section>

                        <section class="space-y-3">
                            <div>
                                <label class="gc-label" for="booking_confirmation_global_plus_installer">Installateur Global+</label>
                                <select id="booking_confirmation_global_plus_installer" class="gc-input" data-global-plus-installer-select>
                                    <option value="">Chargement...</option>
                                </select>
                                <p id="booking-confirmation-global-plus-installer-hint" class="mt-1 text-xs" style="color:var(--gc-text-soft);">Si l’installateur n’est pas dans la liste, la saisie manuelle sera envoyée.</p>
                            </div>
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                <label>
                                    <span class="gc-label">Installateur manuel</span>
                                    <input id="booking_confirmation_global_plus_installer_name" type="text" class="gc-input" data-global-plus-installer-field="name" />
                                </label>
                                <label>
                                    <span class="gc-label">SIREN</span>
                                    <input id="booking_confirmation_global_plus_installer_siren" type="text" class="gc-input" maxlength="20" inputmode="numeric" data-global-plus-installer-field="siren" />
                                </label>
                                <label>
                                    <span class="gc-label">Adresse installateur</span>
                                    <input id="booking_confirmation_global_plus_installer_address" type="text" class="gc-input" data-global-plus-installer-field="address" />
                                </label>
                                <label>
                                    <span class="gc-label">CP installateur</span>
                                    <input id="booking_confirmation_global_plus_installer_postal_code" type="text" class="gc-input" maxlength="20" data-global-plus-installer-field="postal_code" />
                                </label>
                                <label>
                                    <span class="gc-label">Ville installateur</span>
                                    <input id="booking_confirmation_global_plus_installer_city" type="text" class="gc-input" data-global-plus-installer-field="city" />
                                </label>
                                <label>
                                    <span class="gc-label">Téléphone installateur</span>
                                    <input id="booking_confirmation_global_plus_installer_phone" type="text" class="gc-input" data-global-plus-installer-field="phone" />
                                </label>
                            </div>
                            <x-global-plus-installer-lookup />

                            <div class="grid grid-cols-1 gap-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_120px]">
                                <label>
                                    <span class="gc-label">Titre Global+</span>
                                    <input id="booking_confirmation_global_plus_title" type="text" class="gc-input" readonly />
                                </label>
                                <label>
                                    <span class="gc-label">Sous-titre Global+ (référence interne)</span>
                                    <input id="booking_confirmation_global_plus_sub_title" type="text" class="gc-input" placeholder="Référence non renseignée" readonly />
                                    <span id="booking_confirmation_global_plus_reference_hint" class="mt-1 block text-xs text-slate-600 empty:hidden"></span>
                                </label>
                                <label>
                                    <span class="gc-label">Précarité</span>
                                    <input id="booking_confirmation_global_plus_precariousness" type="number" min="0" max="10" step="1" class="gc-input" placeholder="-" />
                                </label>
                            </div>

                            <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                                <label class="inline-flex cursor-pointer items-center gap-2 rounded-2xl border bg-white px-3 py-2 text-sm font-semibold" style="border-color:var(--gc-border);color:var(--gc-text);">
                                    <input id="booking_confirmation_global_plus_send_documents" type="checkbox" class="gc-check" checked>
                                    Transmettre les documents
                                </label>
                                <button id="booking-confirmation-global-plus-submit" type="submit" class="gc-btn-primary justify-center disabled:cursor-not-allowed disabled:opacity-50" aria-describedby="booking-confirmation-global-plus-submit-hint" disabled>
                                    Créer dans Global+
                                </button>
                            </div>
                            <p id="booking-confirmation-global-plus-submit-hint" class="text-sm text-slate-600" data-global-plus-submit-hint role="status" hidden></p>
                        </section>
                    </div>
                </form>
            </div>

            <div class="border-t p-6" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div>
                        <h3 class="text-lg font-semibold" style="color:var(--gc-text);">Envoyer le mail</h3>
                        <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Choisis un template, ajuste cette copie si besoin, puis envoie le mail sans modifier le template d’origine.</p>
                    </div>
                    <button id="booking-confirmation-mail-toggle" type="button" class="gc-btn-soft self-start md:self-auto">
                        Préparer un mail
                    </button>
                </div>

                <div id="booking-confirmation-mail-panel" class="mt-5 hidden">
                    @if ($mailTemplates->isEmpty())
                        <div class="rounded-xl border p-4 text-sm" style="border-color:var(--gc-border);background:white;color:var(--gc-text-soft);">
                            Aucun template actif disponible. Ajoute un template depuis la gestion gérant avant d’envoyer un mail depuis cette confirmation.
                        </div>
                    @else
                        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(360px,0.9fr)_minmax(0,1.1fr)]">
                            <form id="booking-confirmation-mail-form" class="space-y-4 rounded-2xl border bg-white p-4" style="border-color:var(--gc-border);">
                                <div>
                                    <label class="gc-label" for="booking_confirmation_mail_template">Template</label>
                                    <select id="booking_confirmation_mail_template" class="gc-input" required>
                                        @foreach ($mailTemplates as $mailTemplate)
                                            <option value="{{ $mailTemplate->id }}">{{ $mailTemplate->name }} @if(!config('crm.v2_enabled') && $mailTemplate->sender) — {{ $mailTemplate->sender->name }} @endif</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div>
                                    <label class="gc-label" for="booking_confirmation_mail_recipient">Destinataire</label>
                                    <input id="booking_confirmation_mail_recipient" type="email" class="gc-input" required placeholder="client@example.com">
                                </div>

                                <div>
                                    <label class="gc-label" for="booking_confirmation_mail_subject">Sujet</label>
                                    <input id="booking_confirmation_mail_subject" type="text" maxlength="190" class="gc-input" required>
                                </div>

                                <div>
                                    <label class="gc-label" for="booking_confirmation_mail_body">Contenu Markdown</label>
                                    <textarea id="booking_confirmation_mail_body" rows="12" maxlength="60000" class="gc-input font-mono text-xs leading-relaxed" required></textarea>
                                    <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">Variables utilisables : <span class="font-mono">@{{ client_name }}</span>, <span class="font-mono">@{{ service_label }}</span>, <span class="font-mono">@{{ appointment_date }}</span>, <span class="font-mono">@{{ appointment_time }}</span>, <span class="font-mono">@{{ address }}</span>.</p>
                                </div>

                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <p id="booking_confirmation_mail_status" class="text-sm" style="color:var(--gc-text-soft);"></p>
                                    <button id="booking-confirmation-mail-send" type="submit" class="gc-btn-primary">
                                        Envoyer le mail
                                    </button>
                                </div>
                            </form>

                            <aside class="rounded-2xl border bg-white p-4" style="border-color:var(--gc-border);">
                                <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                    <div>
                                        <p class="text-xs uppercase tracking-[0.12em]" style="color:var(--gc-text-soft);">Preview réelle</p>
                                        <h4 id="booking_confirmation_mail_preview_subject" class="mt-1 text-base font-semibold" style="color:var(--gc-text);">Sujet du mail</h4>
                                    </div>
                                    <span id="booking_confirmation_mail_preview_status" class="text-xs" style="color:var(--gc-text-soft);">En attente</span>
                                </div>
                                <iframe id="booking_confirmation_mail_preview_frame" title="Preview du mail de confirmation" class="h-[560px] w-full rounded-xl border bg-white" style="border-color:var(--gc-border);"></iframe>
                            </aside>
                        </div>
                    @endif
                    @include('planner.partials.mail-delivery-status', ['mailStatusId' => 'booking-mail-delivery'])
                </div>
            </div>
        </section>

        @if ($isReplacementMode && empty($initialReplaceAppointmentId) && empty($initialCrmAppointmentId) && empty($initialMymarRdvId))
            <section id="booking-replacement-search-section" class="gc-card p-5">
                <div class="mb-4 flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
                    <div>
                        <h2 class="text-lg font-semibold" style="color:var(--gc-text);">Recherche de RDV à modifier</h2>
                        <p class="text-sm" style="color:var(--gc-text-soft);">Retrouve le RDV existant, consulte son détail ou relance un replacement complet.</p>
                    </div>
                    <p id="booking-replacement-search-summary" class="text-sm" style="color:var(--gc-text-soft);">Aucune recherche lancée.</p>
                </div>

                <form id="booking-replacement-search-form" class="grid grid-cols-1 gap-3 xl:grid-cols-[minmax(0,1fr)_180px_180px_220px_auto_auto]" data-validate-form>
                    <div>
                        <label class="gc-label" for="booking_replacement_search_query">Recherche</label>
                        <input id="booking_replacement_search_query" type="search" maxlength="160" class="gc-input" placeholder="Client, téléphone, adresse, référence, technicien..." autocomplete="off" />
                    </div>
                    <div>
                        <label class="gc-label" for="booking_replacement_search_date_from">Du</label>
                        <input id="booking_replacement_search_date_from" type="date" class="gc-input" />
                    </div>
                    <div>
                        <label class="gc-label" for="booking_replacement_search_date_to">Au</label>
                        <input id="booking_replacement_search_date_to" type="date" class="gc-input" />
                    </div>
                    <div>
                        <label class="gc-label" for="booking_replacement_search_status">État</label>
                        <select id="booking_replacement_search_status" class="gc-input">
                            <option value="all">Tous les RDV</option>
                            <option value="active">Planifiés uniquement</option>
                            <option value="problem">Problèmes uniquement</option>
                        </select>
                    </div>
                    <button id="booking-replacement-search-submit" type="submit" class="gc-btn-primary self-end">Rechercher</button>
                    <button id="booking-replacement-search-reset" type="button" class="gc-btn-soft self-end">Réinitialiser</button>
                </form>

                <div id="booking-replacement-search-status" class="mt-3 hidden rounded-lg px-3 py-2 text-sm"></div>

                <div class="mt-4 overflow-hidden rounded-xl border" style="border-color:var(--gc-border);">
                    <div class="hidden grid-cols-[1.2fr_1fr_1fr_1.4fr_170px] gap-3 border-b px-4 py-3 text-xs font-semibold uppercase tracking-[0.08em] lg:grid" style="border-color:var(--gc-border);color:var(--gc-text-soft);background:var(--gc-accent-soft);">
                        <span>Client</span>
                        <span>Technicien</span>
                        <span>Date</span>
                        <span>Prestation / adresse</span>
                        <span class="text-right">Actions</span>
                    </div>
                    <div id="booking-replacement-search-results" class="divide-y" style="border-color:var(--gc-border);">
                        <div class="px-4 py-5 text-sm" style="color:var(--gc-text-soft);">Lance une recherche pour afficher les RDV ici.</div>
                    </div>
                </div>
            </section>
        @endif

        <section id="crm-booking-section" class="gc-card p-5 {{ $isReplacementMode ? 'hidden' : '' }}">
            <div class="mb-4 space-y-3">
                @if ($bookingConnectorsEnabled)
                <div id="booking-external-controls" class="flex flex-col gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        @foreach ($externalAppointmentSources as $source)
                            @php
                                $sourceStatus = $source['status'] ?? ['state' => 'unavailable', 'label' => 'Indisponible', 'detail' => ''];
                                $sourceButtonStyle = match ($sourceStatus['state'] ?? 'unavailable') {
                                    'available' => 'background:#dcfce7;color:#15803d;border-color:#86efac;',
                                    'syncing' => 'background:#fef3c7;color:#b45309;border-color:#fcd34d;',
                                    default => 'background:#fee2e2;color:#be123c;border-color:#fecdd3;',
                                };
                            @endphp
                            <button
                                @if ($source['key'] === 'coffrac') id="booking-crm-refresh" @endif
                                type="button"
                                class="gc-btn-soft relative overflow-hidden px-3 py-2 text-sm disabled:cursor-not-allowed disabled:opacity-50"
                                style="{{ $sourceButtonStyle }}"
                                data-external-refresh-source="{{ $source['key'] }}"
                                data-refresh-label="{{ $source['refresh_label'] }}"
                                data-api-state="{{ $sourceStatus['state'] ?? 'unavailable' }}"
                                data-api-label="{{ $sourceStatus['label'] ?? '' }}"
                                data-api-detail="{{ $sourceStatus['detail'] ?? '' }}"
                                data-api-progress="{{ $sourceStatus['progress'] ?? (($sourceStatus['state'] ?? '') === 'syncing' ? 5 : 100) }}"
                                data-api-stage="{{ $sourceStatus['stage'] ?? '' }}"
                                title="{{ $sourceStatus['detail'] ?? $source['refresh_label'] }}"
                                @disabled(! $source['enabled'])
                            >
                                <span class="relative z-10 inline-flex items-center gap-2">
                                    <span data-external-refresh-label>{{ $source['refresh_label'] }}</span>
                                    <span data-external-refresh-progress-label class="{{ ($sourceStatus['state'] ?? '') === 'syncing' ? '' : 'hidden' }} rounded-full px-2 py-0.5 text-xs font-semibold" style="background:rgba(255,255,255,.72);">
                                        {{ $sourceStatus['progress'] ?? 5 }}%
                                    </span>
                                </span>
                                <span data-external-refresh-progress-bar class="{{ ($sourceStatus['state'] ?? '') === 'syncing' ? '' : 'hidden' }} absolute bottom-0 left-0 h-1 rounded-r-full transition-all duration-300" style="width:{{ $sourceStatus['progress'] ?? 5 }}%;background:rgba(180,83,9,.38);"></span>
                            </button>
                        @endforeach
                    </div>
                    <span id="booking-crm-refresh-status" class="hidden text-sm" style="color:var(--gc-text-soft);"></span>
                </div>
                @endif

                <div>
                    <div class="flex flex-wrap items-center gap-3">
                        <h2 class="text-lg font-semibold" style="color:var(--gc-text);">{{ $bookingConnectorsEnabled ? 'RDV externes à placer' : 'RDV à placer' }}</h2>
                        <div id="booking-source-tabs" class="inline-flex flex-wrap gap-1 rounded-xl border p-1" style="border-color:var(--gc-border);" role="tablist" aria-label="Origine des rendez-vous">
                            @foreach (['crm' => 'RDV Cofrac', 'lot' => 'RDV lots', ... (config('crm.v2_enabled') ? ['mymar' => 'RDV MAR'] : [])] as $sourceMode => $sourceLabel)
                                <button id="booking-source-tab-{{ $sourceMode }}" type="button" role="tab" data-booking-source="{{ $sourceMode }}" aria-selected="{{ $sourceMode === 'crm' ? 'true' : 'false' }}" aria-controls="booking-{{ $sourceMode }}-source" tabindex="{{ $sourceMode === 'crm' ? '0' : '-1' }}" class="rounded-lg px-3 py-2 text-sm font-semibold transition" style="background:{{ $sourceMode === 'crm' ? 'var(--gc-primary)' : 'transparent' }};color:{{ $sourceMode === 'crm' ? '#fff' : 'var(--gc-text)' }};">
                                    {{ $sourceLabel }}
                                    @if (config('crm.v2_enabled'))
                                        <span data-booking-source-count="{{ ['crm' => 'cofrac', 'lot' => 'lots', 'mymar' => 'mar'][$sourceMode] }}" class="ml-1 hidden rounded-full bg-red-700 px-2 py-0.5 text-xs font-bold text-white"></span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                    <p id="booking-source-description" class="text-sm" style="color:var(--gc-text-soft);" data-crm-description="{{ $bookingConnectorsEnabled ? "Le service est optionnel: s'il est absent, seuls les départements couverts filtrent les techniciens." : 'Dossiers en « Prise de RDV » : une ligne par prestation, à placer ou à replacer.' }}">{{ $bookingConnectorsEnabled ? "Le service est optionnel: s'il est absent, seuls les départements couverts filtrent les techniciens." : 'Dossiers en « Prise de RDV » : une ligne par prestation, à placer ou à replacer.' }}</p>
                    @if (! $bookingConnectorsEnabled)
                        <p id="booking-pending-summary" class="mt-1 text-sm font-semibold" role="status">{{ $crmAppointments->pluck('dossier_id')->unique()->count() }} dossier(s) · {{ $crmAppointments->count() }} prestation(s)</p>
                    @endif
                </div>
            </div>

            <div id="booking-crm-search-wrap" class="mb-4 grid gap-3 md:grid-cols-3">
                <div>
                <label class="gc-label" for="booking_crm_search">Recherche client</label>
                <input id="booking_crm_search" type="search" class="gc-input" placeholder="Nom ou prénom du client" autocomplete="off" />
                </div>
                <div><label class="gc-label" for="booking_crm_company">Société</label><select id="booking_crm_company" class="gc-input" title="Société affichée sur la ligne : client, sinon délégataire"><option value="">Toutes les sociétés</option></select></div>
                <div><label class="gc-label" for="booking_crm_sort">Trier par</label><select id="booking_crm_sort" class="gc-input"><option value="recent">Ordre d’arrivée</option><option value="company_asc">Société : A à Z</option><option value="company_desc">Société : Z à A</option></select></div>
                <div class="flex flex-wrap items-center justify-between gap-2 md:col-span-3"><p id="booking-filter-summary" class="text-sm" role="status" aria-live="polite"></p><button id="booking-filters-reset" type="button" class="gc-btn-secondary">Réinitialiser les filtres</button></div>
            </div>

            <div id="booking-crm-empty" class="hidden rounded-xl border p-4 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">
                Aucun RDV ne correspond à cette recherche.
            </div>

            <div id="booking-crm-source" role="tabpanel" aria-labelledby="booking-source-tab-crm">
                <div id="booking-crm-grid" class="gc-booking-request-list">
                    @foreach ($crmAppointments as $appointment)
                        @php
                            $companyName = trim((string) ($appointment['company_name'] ?? ''));
                            $serviceDisplayType = \App\Support\CofracText::normalize(trim((string) ($appointment['service']['type'] ?? $appointment['service_type'] ?? '')));
                            $serviceDisplayName = trim((string) ($appointment['service']['name'] ?? $appointment['service_display_name'] ?? $appointment['service_name'] ?? ''));
                            $serviceBadgeLabel = trim(implode(' - ', array_filter([$serviceDisplayType, $serviceDisplayName])));
                            $postalCode = trim((string) ($appointment['postal_code'] ?? ''));
                            $locationBadgeLabel = $postalCode !== '' ? 'CP '.$postalCode : (filled($appointment['department_code'] ?? null) ? 'Dép. '.$appointment['department_code'] : 'CP non renseigné');
                            $createdAtValue = $appointment['created_at'] ?? $appointment['external_payload']['created_at'] ?? $appointment['fetched_at'] ?? null;
                            $createdAtLabel = '-';

                            if ($createdAtValue) {
                                try {
                                    $createdAtLabel = \Illuminate\Support\Carbon::parse($createdAtValue)
                                        ->timezone(config('app.timezone'))
                                        ->format('d/m/Y H:i');
                                } catch (\Throwable) {
                                    $createdAtLabel = (string) $createdAtValue;
                                }
                            }

                            $searchHaystack = trim(($appointment['last_name'] ?? '').' '.($appointment['first_name'] ?? '').' '.$companyName.' '.$serviceDisplayType.' '.$serviceDisplayName);
                        @endphp
                        <div
                            role="button"
                            tabindex="0"
                            class="crm-appointment-card gc-booking-request-row"
                            data-crm-id="{{ $appointment['id'] }}"
                            data-client="{{ str($searchHaystack)->lower() }}"
                            data-has-coordinates="{{ is_numeric($appointment['latitude'] ?? null) && is_numeric($appointment['longitude'] ?? null) ? '1' : '0' }}"
                        >
                            <div class="gc-booking-request-client">
                                <p data-crm-comments-trigger tabindex="0" class="gc-booking-request-name" title="{{ $appointment['last_name'] }} {{ $appointment['first_name'] }}">{{ $appointment['last_name'] }} {{ $appointment['first_name'] }}</p>
                                <p class="gc-booking-request-meta">{{ $companyName !== '' ? $companyName : \App\Support\CofracText::normalize($appointment['source']) }}</p>
                                <p class="gc-booking-request-created">Créé le {{ $createdAtLabel }}</p>
                            </div>
                            <p class="gc-booking-request-phone text-sm font-bold tabular-nums" style="color:var(--gc-text);" title="{{ $appointment['phone'] }}">{{ $appointment['phone'] ?: 'Téléphone non renseigné' }}</p>
                            <div class="gc-booking-request-location">
                                <p class="gc-booking-request-address">{{ $appointment['address'] }}</p>
                                <span class="gc-booking-request-postal">{{ $locationBadgeLabel }}</span>
                            </div>
                            <div class="gc-booking-request-service">
                                @if ($serviceBadgeLabel !== '')
                                    <span title="{{ $serviceBadgeLabel }}">
                                        @if ($serviceDisplayType !== '')<span class="gc-booking-request-service-type">{{ $serviceDisplayType }}</span>@endif
                                        @if ($serviceDisplayName !== '')<span class="gc-booking-request-service-name">{{ $serviceDisplayName }}</span>@endif
                                    </span>
                                @else
                                    <span class="gc-booking-request-service-name text-rose-700" title="Service non renseigné">Service non renseigné</span>
                                @endif
                                @if ($bookingConnectorsEnabled && (! is_numeric($appointment['latitude'] ?? null) || ! is_numeric($appointment['longitude'] ?? null)))
                                    <span class="gc-booking-request-gps" title="GPS à recalculer">GPS à recalculer</span>
                                @endif
                            </div>
                            <div class="gc-booking-request-actions">
                                @if ($appointment['replace_appointment_id'] ?? null)
                                    <a class="crm-appointment-replace-link gc-booking-request-action gc-booking-request-action-warning" href="{{ route(request()->routeIs('manager.*') ? 'manager.appointments.modify' : 'planner.appointments.modify', ['replace_appointment_id' => $appointment['replace_appointment_id']]) }}" aria-label="Replacer le RDV ou modifier l’horaire" title="Replacer le RDV ou modifier l’horaire · RDV actuel : {{ \Illuminate\Support\Carbon::parse($appointment['existing_appointment_at'])->format('d/m/Y H:i') }}">Replacer / horaire</a>
                                @else
                                    <span class="gc-booking-request-action gc-booking-request-action-primary" aria-hidden="true">Placer le RDV</span>
                                @endif
                                @if ($appointment['dossier_summary']['dossier_url'] ?? null)
                                    <a class="crm-appointment-dossier-link gc-booking-request-action gc-booking-request-action-icon" href="{{ $appointment['dossier_summary']['dossier_url'] }}" title="Voir le dossier" aria-label="Voir le dossier">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <path d="M2.75 12s3.25-6.25 9.25-6.25S21.25 12 21.25 12 18 18.25 12 18.25 2.75 12 2.75 12Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            <path d="M12 14.75A2.75 2.75 0 1 0 12 9.25a2.75 2.75 0 0 0 0 5.5Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </a>
                                @else
                                    <button type="button" class="crm-appointment-detail-button gc-booking-request-action gc-booking-request-action-icon" data-crm-detail-id="{{ $appointment['id'] }}" title="Voir le détail du RDV" aria-label="Voir le détail du RDV">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <path d="M2.75 12s3.25-6.25 9.25-6.25S21.25 12 21.25 12 18 18.25 12 18.25 2.75 12 2.75 12Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            <path d="M12 14.75A2.75 2.75 0 1 0 12 9.25a2.75 2.75 0 0 0 0 5.5Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                <nav id="booking-crm-pagination" class="gc-pagination mt-4 hidden" aria-label="{{ __('pagination.navigation') }}"></nav>
            </div>

            <div id="booking-lot-source" class="hidden space-y-3" role="tabpanel" aria-labelledby="booking-source-tab-lot" hidden>
                <form action="{{ route('planner.book') }}" method="GET" class="flex flex-wrap items-end gap-2">
                    <label class="min-w-0 flex-1"><span class="gc-label">Rechercher un lot à planifier</span><input type="search" class="gc-input" name="lot_q" maxlength="120" value="{{ request('lot_q') }}" placeholder="Nom du lot"></label>
                    <button class="gc-btn-secondary">Rechercher</button>
                    @if (filled(request('lot_q')))<a class="gc-link" href="{{ route('planner.book', ['lot_page' => 1]) }}">Effacer</a>@endif
                </form>
                @if (config('crm.v2_enabled'))
                    <p class="text-sm text-slate-600">Les lots dont les objectifs sont atteints et les dossiers en Problème RDV ne sont plus dans la file rapide. Retrouve-les dans les lots pour ajuster les objectifs ou replanifier depuis la fiche CRM.</p>
                @endif
                @forelse ($lotRequests as $lot)
                    @php
                        $lotAutoCompletion = $lot['auto_completion'] ?? [];
                        $lotProgressItems = [];
                        $lotProgressBuilder = function (string $channel, string $label, string $color, int $fallbackCompleted) use ($lot, $lotAutoCompletion): array {
                            $channelCompletion = $lotAutoCompletion[$channel] ?? [];
                            $channelCompletion = is_array($channelCompletion) ? $channelCompletion : [];
                            $appointmentTarget = $lot['appointment_targets'][$channel] ?? [];
                            $appointmentTarget = is_array($appointmentTarget) ? $appointmentTarget : [];
                            $targetCount = (int) ($appointmentTarget['target_count'] ?? $channelCompletion['target_count'] ?? $lot['target_count'] ?? 0);
                            $completedCount = (int) ($appointmentTarget['completed_count'] ?? $channelCompletion['completed_count'] ?? $fallbackCompleted);
                            $percentage = (int) ($appointmentTarget['percentage'] ?? $channelCompletion['percentage'] ?? ($targetCount > 0 ? round(($completedCount / $targetCount) * 100) : 0));

                            return [
                                'label' => $label,
                                'color' => $color,
                                'completed_count' => max(0, $completedCount),
                                'target_count' => max(0, $targetCount),
                                'percentage' => max(0, min(100, $percentage)),
                            ];
                        };

                        if ($lot['supports_physical']) {
                            $lotProgressItems[] = $lotProgressBuilder('physical', 'RDV physiques', '#15803d', (int) $lot['placed_count']);
                        }

                        if ($lot['supports_contact']) {
                            $lotProgressItems[] = $lotProgressBuilder('contact', 'RDV téléphoniques', '#0369a1', (int) $lot['contact_processed_count']);
                        }
                        $lotTargetCount = array_sum(array_column($lotProgressItems, 'target_count'));
                        $lotCompletedCount = array_sum(array_map(fn ($item) => min($item['target_count'], $item['completed_count']), $lotProgressItems));
                        $lotGeneralCompletionPercentage = $lotTargetCount > 0 ? (int) round($lotCompletedCount * 100 / $lotTargetCount) : 0;

                        $lotFilterDepartments = collect($lot['appointments'])
                            ->pluck('department_code')
                            ->filter()
                            ->unique()
                            ->sort()
                            ->values();
                    @endphp
                    <details class="booking-lot-details group overflow-hidden rounded-2xl border bg-white shadow-sm" style="border-color:var(--gc-border);" data-booking-lot-id="{{ $lot['id'] }}">
                        <summary class="grid cursor-pointer list-none gap-4 p-4 transition hover:bg-[color:var(--gc-accent-soft)] xl:grid-cols-[minmax(0,1fr)_minmax(430px,560px)_44px] xl:items-center">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="min-w-0 flex-1 truncate text-lg font-semibold" style="color:var(--gc-text);">{{ $lot['title'] }}</h3>
                                    <span class="shrink-0 text-xs font-semibold" style="color:{{ $lot['status_color'] }};">{{ $lot['status_label'] }}</span>
                                </div>
                                <p class="mt-1 truncate text-sm" style="color:var(--gc-text-soft);">
                                    {{ $lot['type_label'] ?: 'Type non renseigné' }}
                                    @if ($lot['service_label'])
                                        · {{ $lot['service_label'] }}
                                    @endif
                                </p>
                                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs" style="color:var(--gc-text-soft);">
                                    <span>{{ $lot['appointments_count'] }} dossier(s)</span>
                                    <span>{{ $lotCompletedCount }} / {{ $lotTargetCount }} objectif</span>
                                    <span>{{ $lot['placeable_count'] }} à traiter</span>
                                    @if ($lot['problem_count'])
                                        <span class="rounded-md bg-orange-200 px-2 py-1 font-semibold text-orange-950">{{ $lot['problem_count'] }} en problème RDV</span>
                                    @endif
                                </div>
                            </div>

                            <div class="rounded-2xl border p-3" style="border-color:var(--gc-border);background:linear-gradient(135deg,#ffffff 0%,#f8fafc 100%);">
                                <div class="flex items-center justify-between gap-3">
                                    <div>
                                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Avancement</span>
                                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-200">
                                            <div class="h-full rounded-full transition-all" style="width:{{ $lotGeneralCompletionPercentage }}%;background:var(--gc-primary);"></div>
                                        </div>
                                    </div>
                                    <span class="shrink-0 rounded-xl px-3 py-2 text-xl font-bold tabular-nums" style="background:var(--gc-accent-soft);color:var(--gc-text);">{{ $lotGeneralCompletionPercentage }}%</span>
                                </div>

                                @if (count($lotProgressItems) > 0)
                                    <div class="mt-3 grid gap-2 {{ count($lotProgressItems) > 1 ? 'sm:grid-cols-2' : '' }}">
                                        @foreach ($lotProgressItems as $progressItem)
                                            <div class="rounded-xl border bg-white px-3 py-2" style="border-color:var(--gc-border);">
                                                <div class="flex items-center justify-between gap-3">
                                                    <span class="inline-flex min-w-0 items-center gap-2 text-xs font-semibold" style="color:var(--gc-text);">
                                                        <span class="h-2.5 w-2.5 shrink-0 rounded-full" style="background:{{ $progressItem['color'] }};"></span>
                                                        <span class="truncate">{{ $progressItem['label'] }}</span>
                                                    </span>
                                                    <span class="shrink-0 text-xs font-semibold tabular-nums" style="color:var(--gc-text-soft);">{{ $progressItem['completed_count'] }}/{{ $progressItem['target_count'] }}</span>
                                                </div>
                                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100">
                                                    <div class="h-full rounded-full transition-all" style="width:{{ $progressItem['percentage'] }}%;background:{{ $progressItem['color'] }};"></div>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            <div class="flex justify-end xl:justify-center">
                                <span class="inline-flex h-10 w-10 items-center justify-center rounded-full border bg-white transition group-open:bg-slate-50" style="border-color:var(--gc-border);">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="booking-lot-chevron h-5 w-5 transition-transform" style="color:var(--gc-text-soft);">
                                        <path d="m6 9 6 6 6-6" />
                                    </svg>
                                </span>
                            </div>
                        </summary>

                        <div class="border-t" style="border-color:var(--gc-border);">
                            @if ((auth()->user()->admin || auth()->user()->role === 0) && count($lotProgressItems))
                                <details class="mx-4 mt-4 max-w-xl rounded-lg border border-slate-200 p-3">
                                    <summary class="cursor-pointer text-sm font-semibold">Modifier les objectifs du lot</summary>
                                    <form method="POST" action="{{ route('manager.lots.appointment-targets.update', $lot['id']) }}" class="mt-3 flex flex-wrap items-end gap-3">
                                        @csrf @method('PATCH')
                                        @foreach (['physical' => 'RDV physiques', 'contact' => 'Contacts'] as $channel => $label)
                                            @php
                                                $target = $lot['appointment_targets'][$channel];
                                            @endphp
                                            @if ($target['enabled'])
                                                <label class="flex-1"><span class="gc-label">{{ $label }}</span><input type="number" class="gc-input" min="0" max="100000" name="{{ $channel }}_appointment_target_count"
                                                    value="{{ $target['is_manual'] ? $target['target_count'] : '' }}" placeholder="{{ $target['default_target_count'] }}"></label>
                                            @endif
                                        @endforeach
                                        <button class="gc-btn-secondary">Enregistrer</button>
                                    </form>
                                </details>
                            @endif
                            <div class="border-b p-4" style="border-color:var(--gc-border);background:var(--gc-panel-muted);">
                                <div class="grid grid-cols-1 gap-3 xl:grid-cols-[minmax(0,1fr)_160px_190px_190px_auto] xl:items-end">
                                    <label class="block">
                                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Recherche</span>
                                        <input
                                            type="search"
                                            class="booking-lot-filter-search mt-2 w-full rounded-2xl border px-4 py-3 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                                            style="border-color:var(--gc-border);color:var(--gc-text);"
                                            placeholder="Client, site, téléphone, adresse, référence..."
                                            data-lot-filter="search"
                                        >
                                    </label>

                                    <label class="block">
                                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Département</span>
                                        <select
                                            class="booking-lot-filter-select mt-2 w-full rounded-2xl border px-4 py-3 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                                            style="border-color:var(--gc-border);color:var(--gc-text);"
                                            data-lot-filter="department"
                                        >
                                            <option value="">Tous</option>
                                            @foreach ($lotFilterDepartments as $departmentCode)
                                                <option value="{{ $departmentCode }}">{{ $departmentCode }}</option>
                                            @endforeach
                                        </select>
                                    </label>

                                    <label class="block">
                                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">État</span>
                                        <select
                                            class="booking-lot-filter-select mt-2 w-full rounded-2xl border px-4 py-3 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                                            style="border-color:var(--gc-border);color:var(--gc-text);"
                                            data-lot-filter="status"
                                        >
                                            <option value="pending">{{ config('crm.v2_enabled') ? 'À placer et problèmes RDV' : 'À placer' }}</option>
                                            @if (config('crm.v2_enabled'))
                                                <option value="pending_only">À placer uniquement</option>
                                                <option value="problem">Problème RDV</option>
                                                <option value="cancelled">Dossier annulé</option>
                                                @foreach (['visited', 'rt_control', 'non_compliant', 'recontrol', 'report'] as $state)
                                                    <option value="{{ $state }}">{{ \App\Services\Crm\DossierStatusCatalog::STATUSES[$state]['label'] }}</option>
                                                @endforeach
                                            @endif
                                            <option value="all">Tous les traitements</option>
                                            <option value="placed">RDV placé</option>
                                            <option value="contact_processed">Contact traité</option>
                                        </select>
                                    </label>

                                    <label class="block">
                                        <span class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Traitement</span>
                                        <select
                                            class="booking-lot-filter-select mt-2 w-full rounded-2xl border px-4 py-3 text-sm outline-none transition focus:ring-2 focus:ring-slate-900/10"
                                            style="border-color:var(--gc-border);color:var(--gc-text);"
                                            data-lot-filter="processing"
                                        >
                                            <option value="">Tous</option>
                                            <option value="physical">Sur place</option>
                                            <option value="contact">Téléphonique</option>
                                        </select>
                                    </label>

                                    <button type="button" class="booking-lot-filter-reset gc-btn-soft justify-center">
                                        Réinitialiser
                                    </button>
                                </div>
                                <p class="booking-lot-filter-summary mt-3 text-xs" style="color:var(--gc-text-soft);"></p>
                            </div>

                            <div class="booking-lot-appointments-grid gc-booking-request-list p-3">
                            @foreach ($lot['appointments'] as $appointment)
                                @php
                                    $isProblem = ($appointment['dossier_status']['key'] ?? null) === 'problem';
                                    $isCancelled = ($appointment['dossier_status']['key'] ?? null) === 'cancelled'
                                        || ($appointment['appointment_status'] ?? null) === \App\Models\Appointment::STATUS_CANCELLED;
                                    $isPlaced = (bool) $appointment['is_placed'];
                                    $isContactProcessed = (bool) ($appointment['is_contact_processed'] ?? false);
                                    $canContact = (bool) ($appointment['can_contact'] ?? false);
                                    $canSearch = (bool) ($appointment['can_search'] ?? false);
                                    $defaultProcessingMode = $canSearch ? 'physical' : ($canContact ? 'contact' : null);
                                    $appointmentPostalCity = trim(implode(' ', array_filter([
                                        $appointment['postal_code'] ?? null,
                                        $appointment['city'] ?? null,
                                    ])));
                                    $appointmentAddress = trim((string) ($appointment['address'] ?? ''));
                                    $appointmentFullAddress = $appointmentAddress !== ''
                                        ? $appointmentAddress
                                        : 'Adresse à qualifier';

                                    if ($appointmentPostalCity !== '' && ! str_contains(mb_strtolower($appointmentFullAddress), mb_strtolower($appointmentPostalCity))) {
                                        $appointmentFullAddress .= ', '.$appointmentPostalCity;
                                    }

                                    $lotAppointmentSearchText = trim(implode(' ', array_filter([
                                        $appointment['customer_name'] ?? null,
                                        $appointment['company_name'] ?? null,
                                        $appointment['site_name'] ?? null,
                                        $appointment['installer_name'] ?? null,
                                        $appointment['customer_phone'] ?? null,
                                        $appointmentFullAddress,
                                        $appointment['department_code'] ?? null,
                                        $appointment['external_reference'] ?? null,
                                        $appointment['row_number'] ?? null,
                                        $appointment['service_label'] ?? null,
                                    ])));
                                    $lotAppointmentFilterStatus = $appointment['filter_status'];
                                    $lotAppointmentFilterProcessing = $appointment['processing_mode'] ?: match (true) {
                                        $isPlaced => 'physical',
                                        $isContactProcessed => 'contact',
                                        default => trim(implode(' ', array_filter([
                                            $lot['supports_physical'] ? 'physical' : null,
                                            $lot['supports_contact'] ? 'contact' : null,
                                        ]))),
                                    };
                                @endphp
                                <article
                                    class="lot-appointment-row gc-booking-request-row {{ config('crm.v2_enabled') ? 'gc-booking-lot-row' : '' }}"
                                    style="border-color:{{ $isProblem ? '#fdba74' : ($isPlaced ? '#fde68a' : ($isContactProcessed ? '#bae6fd' : 'var(--gc-border)')) }};background:{{ $isProblem ? '#ffedd5' : ($isPlaced ? '#fefce8' : ($isContactProcessed ? '#f0f9ff' : '#ffffff')) }};"
                                    data-lot-appointment-row="{{ $appointment['id'] }}"
                                    data-lot-filter-search="{{ str($lotAppointmentSearchText)->lower() }}"
                                    data-lot-filter-department="{{ $appointment['department_code'] }}"
                                    data-lot-filter-status="{{ $lotAppointmentFilterStatus }}"
                                    data-lot-dossier-status="{{ $appointment['dossier_status']['key'] ?? '' }}"
                                    data-lot-filter-processing="{{ $lotAppointmentFilterProcessing }}"
                                    data-default-processing-mode="{{ $lot['supports_physical'] ? 'physical' : 'contact' }}"
                                >
                                    <div class="gc-booking-request-client">
                                        @php
                                            $lotAppointmentBusiness = trim(implode(' · ', array_filter([
                                                ! empty($appointment['company_name']) && $appointment['customer_name'] !== $appointment['company_name'] ? $appointment['customer_name'] : null,
                                                ! empty($appointment['site_name']) ? 'Site : '.$appointment['site_name'] : null,
                                                ! empty($appointment['installer_name']) ? 'Installateur : '.$appointment['installer_name'] : null,
                                            ])));
                                        @endphp
                                        <h4 class="gc-booking-request-name" @if (config('crm.v2_enabled')) tabindex="0" data-lot-follow-up-preview="{{ route('planner.book.lots.appointments.follow-up-preview', $appointment['id'], absolute: false) }}" @endif>{{ $appointment['company_name'] ?: $appointment['customer_name'] }}</h4>
                                        @if ($lotAppointmentBusiness !== '')
                                            <p class="gc-booking-request-meta">{{ $lotAppointmentBusiness }}</p>
                                        @endif
                                        <p class="gc-booking-request-created">
                                            @if ($appointment['external_reference'])
                                                Réf. {{ $appointment['external_reference'] }}
                                            @elseif ($appointment['row_number'])
                                                Ligne fichier {{ $appointment['row_number'] }}
                                            @else
                                                RDV lot #{{ $appointment['id'] }}
                                            @endif
                                        </p>
                                        @if (! $isProblem && ! $isCancelled && ($isPlaced || $isContactProcessed))
                                            <span class="gc-booking-request-postal">{{ $isPlaced ? 'RDV placé' : 'Contact traité' }}</span>
                                        @endif
                                    </div>
                                    <p class="gc-booking-request-phone">{{ $appointment['customer_phone'] ?: 'Téléphone non renseigné' }}</p>

                                    <div class="gc-booking-request-location">
                                        <p class="gc-booking-request-address">{{ $appointmentFullAddress }}</p>
                                        <span class="gc-booking-request-postal">{{ filled($appointment['postal_code']) ? 'CP '.$appointment['postal_code'] : 'Dép. '.($appointment['department_code'] ?: '--') }}</span>
                                        @if ($isPlaced)
                                            <p class="mt-2 text-xs" style="color:#15803d;">
                                                {{ $appointment['placed_at']?->format('d/m/Y H:i') ?? 'Date non renseignée' }}
                                                @if ($appointment['placed_technician_name'])
                                                    · {{ $appointment['placed_technician_name'] }}
                                                @endif
                                                @if ($appointment['placed_service_label'])
                                                    · {{ $appointment['placed_service_label'] }}
                                                @endif
                                            </p>
                                        @endif
                                    </div>

                                    <div class="gc-booking-request-service">
                                        <span class="gc-booking-request-service-type">LOT</span>
                                        <span class="gc-booking-request-service-name">{{ $appointment['service_label'] ?: 'Prestation non renseignée' }}</span>
                                        @unless ($isProblem || $isCancelled || $isPlaced || $isContactProcessed)
                                            @if ($canSearch && $canContact)
                                                <label class="sr-only" for="lot_appointment_processing_{{ $appointment['id'] }}">Mode de traitement</label>
                                                <select
                                                    id="lot_appointment_processing_{{ $appointment['id'] }}"
                                                    class="gc-input lot-processing-mode-select"
                                                    data-lot-appointment-id="{{ $appointment['id'] }}"
                                                >
                                                    <option value="physical">RDV sur place</option>
                                                    <option value="contact">RDV téléphonique</option>
                                                </select>
                                            @elseif ($canSearch)
                                                <p class="gc-booking-request-meta">RDV sur place</p>
                                            @elseif ($defaultProcessingMode === null && $lot['supports_physical'])
                                                <p class="mt-1 text-rose-700">{{ ! $lot['physical_open'] ? 'Objectif de RDV physiques atteint.' : 'Adresse/GPS ou prestation incomplet : corrige le dossier avant placement sur place.' }}</p>
                                            @endif
                                            @if ($canContact)
                                                <p class="lot-processing-help lot-processing-contact-help {{ $defaultProcessingMode === 'contact' ? '' : 'hidden' }} mt-1" data-lot-appointment-id="{{ $appointment['id'] }}" style="color:var(--gc-text-soft);">Téléphonique : commentaire et résultat uniquement, sans création Cofrac.</p>
                                            @endif
                                        @endunless
                                    </div>
                                    @if (config('crm.v2_enabled'))
                                        <div class="gc-booking-lot-state"><span class="text-xs font-semibold">{{ $appointment['dossier_status']['label'] ?? $appointment['status_label'] }}</span>
                                            <a class="gc-booking-request-action" data-booking-dossier-link href="{{ route('planner.book.lots.appointments.dossier', $appointment['id']) }}">Voir</a>
                                        </div>
                                    @endif

                                    @if ($isProblem || $isCancelled || ! in_array($lotAppointmentFilterStatus, ['pending', 'placed', 'contact_processed'], true))
                                        <div class="gc-booking-request-actions text-xs font-medium text-orange-900">À suivre depuis la fiche CRM.</div>
                                    @elseif ($isPlaced)
                                        <div class="gc-booking-request-actions">
                                            @if ($appointment['tracking_url'])
                                                <a href="{{ $appointment['tracking_url'] }}" class="gc-booking-request-action">
                                                    Voir le RDV
                                                </a>
                                            @else
                                                <span class="rounded-lg border px-3 py-2 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">
                                                    RDV indisponible
                                                </span>
                                            @endif
                                        </div>
                                    @elseif ($isContactProcessed)
                                        <div class="gc-booking-request-actions text-sm">
                                            <p class="font-semibold">
                                                {{ $appointment['contact_satisfaction'] ? 'Satisfaisant' : 'Non satisfaisant' }}
                                            </p>
                                            @if (! empty($appointment['contact_comment']))
                                                <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">{{ $appointment['contact_comment'] }}</p>
                                            @endif
                                        </div>
                                    @else
                                        <div class="gc-booking-request-actions">
                                            <button
                                                type="button"
                                                class="lot-appointment-book-button gc-booking-request-action gc-booking-request-action-primary"
                                                data-lot-appointment-id="{{ $appointment['id'] }}"
                                                data-processing-mode="{{ $defaultProcessingMode }}"
                                                data-can-search="{{ $canSearch ? '1' : '0' }}"
                                                data-can-contact="{{ $canContact ? '1' : '0' }}"
                                                data-contact-url="{{ $appointment['contact_url'] }}"
                                                data-customer-name="{{ $appointment['company_name'] ?: $appointment['customer_name'] }}"
                                                @disabled($defaultProcessingMode === null)
                                            >
                                                {{ $defaultProcessingMode === 'contact' ? 'Traiter le RDV téléphonique' : 'Placer le RDV' }}
                                            </button>
                                        </div>
                                    @endif
                                </article>
                            @endforeach
                            </div>
                            <div class="booking-lot-filter-empty hidden p-6 text-center text-sm" style="color:var(--gc-text-soft);">
                                Aucun dossier du lot ne correspond aux filtres.
                            </div>
                        </div>
                    </details>
                @empty
                    <div class="rounded-2xl border border-dashed p-8 text-center" style="border-color:var(--gc-border);color:var(--gc-text-soft);">
                        Aucun RDV de lot à placer pour le moment.
                        @foreach ($lotQueueExplanations as $lotExplanation)
                            <p class="mt-2 text-sm"><a class="gc-link font-semibold" href="{{ route(auth()->user()->admin || auth()->user()->role === 0 ? 'manager.lots.show' : 'planner.book.lots.show', $lotExplanation['id']) }}">{{ $lotExplanation['name'] }}</a> : {{ $lotExplanation['reason'] }}.</p>
                        @endforeach
                    </div>
                @endforelse
                @if ($lotRequests instanceof \Illuminate\Pagination\LengthAwarePaginator){{ $lotRequests->links() }}@endif
            </div>
            @if (config('crm.v2_enabled'))
                <dialog id="lot-booking-dossier-dialog" class="gc-dossier-dialog gc-booking-dossier-dialog" aria-label="Fiche du dossier du lot">
                    <header>
                        <h2 class="font-semibold">Dossier du lot</h2>
                        <div class="flex flex-wrap gap-2"><a class="gc-btn-secondary" data-dialog-full-page>Ouvrir en pleine page</a><button type="button" class="gc-btn-secondary" data-dialog-close>Fermer</button></div>
                    </header>
                    <iframe title="Fiche du dossier"></iframe>
                </dialog>
            @endif
            @if (config('crm.v2_enabled'))
                <div id="booking-mymar-source" class="hidden space-y-3" role="tabpanel" aria-labelledby="booking-source-tab-mymar" data-mymar-pending data-url="{{ route('planner.book.mar.index', [], false) }}"
                    data-place-url="{{ route('planner.book.mar.place', [], false) }}" data-problem-url="{{ route('planner.book.mar.problem', [], false) }}"
                    data-reschedule-url="{{ route('planner.book.mar.reschedule', [], false) }}" data-scheduled-url="{{ route('planner.book.mar.scheduled', ['rdv' => '__RDV__'], false) }}"
                    data-quick-url="{{ route('planner.book.mar.quick', ['dossier' => '__DOSSIER__'], false) }}" data-follow-up-url="{{ route('planner.book.mar.follow-up', ['dossier' => '__DOSSIER__'], false) }}"
                    data-mail-url="{{ route('planner.book.mar.confirmation-mail', ['rdv' => '__RDV__'], false) }}"
                    data-status-url="{{ route('planner.book.mar.status', ['id' => '__REQUEST__'], false) }}" data-user-id="{{ auth()->id() }}" data-csrf="{{ csrf_token() }}" hidden>
                    <header class="flex items-center justify-between gap-3"><h3 class="text-sm font-semibold" style="color:var(--gc-text);">Demandes MAR à placer <span class="font-normal" style="color:var(--gc-text-soft);">· Après travaux uniquement</span></h3><button class="gc-booking-request-action" type="button" data-mymar-refresh>Actualiser</button></header>
                    <p class="mt-2 text-sm" style="color:var(--gc-text-soft);" data-mymar-readonly-note hidden>Le placement et le signalement d'un problème depuis cet espace ne sont pas encore activés. Continuez à les effectuer dans MYMAR pour le moment.</p>
                    <button type="button" class="gc-btn-secondary" data-mymar-resume style="display:none">Confirmation MAR à vérifier</button>
                    <p class="text-xs" style="color:var(--gc-text-soft);">Les RDV MAR sont gérés dans MYMAR et affichés au planning pour les techniciens du pilote, sans copie du dossier.</p>
                    <p class="text-sm" role="status" aria-live="polite" data-mymar-status>La liste se charge à l’ouverture de cet onglet.</p>
                    <p class="text-sm" role="status" aria-live="polite" data-mymar-reschedule-feedback hidden></p>
                    <div class="gc-booking-request-list" role="list" data-mymar-list></div>
                    <footer data-mymar-pagination hidden><div class="flex items-center justify-between gap-3"><button type="button" class="gc-btn-secondary" data-mymar-previous>Précédent</button><span class="text-sm" data-mymar-page>Page 1</span><button type="button" class="gc-btn-secondary" data-mymar-next>Suivant</button></div></footer>
                </div>
            @endif
        </section>

        <section id="manual-booking-section" class="gc-card hidden p-5">
            <div class="mb-4">
                <h2 class="text-lg font-semibold" style="color:var(--gc-text);">RDV manuel</h2>
                <p class="text-sm" style="color:var(--gc-text-soft);">Saisie rapide d'un client hors application externe. L'adresse doit être sélectionnée via Mapbox pour récupérer le département et les coordonnées.</p>
            </div>

            <form id="manual-booking-form" class="grid grid-cols-1 gap-4 xl:grid-cols-12" data-validate-form>
                <div class="xl:col-span-3">
                    <label class="gc-label" for="manual_last_name">Nom client</label>
                    <input id="manual_last_name" type="text" class="gc-input" maxlength="120" required />
                </div>
                <div class="xl:col-span-3">
                    <label class="gc-label" for="manual_first_name">Prénom client</label>
                    <input id="manual_first_name" type="text" class="gc-input" maxlength="120" required />
                </div>
                <div class="relative xl:col-span-12">
                    <label class="gc-label" for="manual_address">Adresse du RDV</label>
                    <input id="manual_address" type="text" class="gc-input" maxlength="255" autocomplete="off" required />
                    <input id="manual_department_code" type="hidden" />
                    <input id="manual_latitude" type="hidden" />
                    <input id="manual_longitude" type="hidden" />
                </div>

                <div class="xl:col-span-3">
                    <label class="gc-label" for="manual_phone">Téléphone</label>
                    <input id="manual_phone" type="tel" class="gc-input" maxlength="255" required />
                </div>
                <div class="xl:col-span-3">
                    <label class="gc-label" for="manual_service_id">Prestation</label>
                    <select id="manual_service_id" class="gc-input" required>
                        <option value="">Sélectionner</option>
                        @foreach ($services as $service)
                            <option value="{{ $service->id }}">
                                {{ $service->display_type }} - {{ $service->name }} ({{ $service->average_duration_minutes }} min)
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="xl:col-span-12">
                    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                        <p id="manual-booking-status" class="hidden text-sm"></p>
                        <button id="manual-booking-submit" type="submit" class="gc-btn-primary self-start md:self-auto">
                            Trouver un technicien
                        </button>
                    </div>
                </div>
            </form>
        </section>

        <section id="booking-analysis-section" class="hidden space-y-6">
            <div id="booking-feedback" class="hidden rounded-xl border px-4 py-3 text-sm"></div>

            <div id="booking-analysis-loader" class="hidden rounded-2xl border bg-white p-4 shadow-sm" style="border-color:var(--gc-border);">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <p id="booking-analysis-loader-title" class="text-sm font-semibold" style="color:var(--gc-text);">Analyse en cours</p>
                        <p id="booking-analysis-loader-detail" class="mt-1 text-xs" style="color:var(--gc-text-soft);">Préparation de la recherche...</p>
                    </div>
                    <span id="booking-analysis-loader-label" class="shrink-0 text-sm font-semibold" style="color:var(--gc-text);">0%</span>
                </div>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100">
                    <div id="booking-analysis-loader-bar" class="h-full rounded-full transition-all duration-200" style="width:0%;background:var(--gc-primary);"></div>
                </div>
            </div>

            <div id="booking-results-anchor" class="space-y-5">
                @include('planner.booking-dossier-summary')
                <div class="grid grid-cols-1 gap-6 xl:grid-cols-[420px_minmax(0,1fr)]">
                <section class="gc-card flex h-[560px] flex-col p-5 xl:h-[640px]">
                    <div class="mb-4 shrink-0 space-y-4">
                        <p class="text-sm" style="color:var(--gc-text-soft);">Techniciens éligibles</p>
                        <h2 id="analysis-title" class="text-lg font-semibold" style="color:var(--gc-text);"></h2>
                        <p id="analysis-subtitle" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>

                        <div class="rounded-xl border p-3" style="border-color:var(--gc-border);background:#ffffff;">
                            <label class="gc-label" for="eligible-technician-search">Ajouter un technicien manuellement</label>
                            <input id="eligible-technician-search" type="search" class="gc-input" placeholder="Nom, prénom, téléphone, département..." autocomplete="off" />
                            <p id="eligible-technician-search-status" class="mt-2 hidden text-xs"></p>
                            <div id="eligible-technician-search-results" class="mt-3 hidden space-y-2"></div>
                        </div>

                        <div class="flex items-center justify-between gap-3 text-xs">
                            <span id="eligible-technician-selection-count" style="color:var(--gc-text-soft);"></span>
                            <button id="eligible-technician-select-all" type="button" class="gc-link">Tout cocher</button>
                        </div>
                    </div>
                    <div id="eligible-technicians-list" class="min-h-0 flex-1 space-y-3 overflow-y-auto pr-1"></div>
                </section>

                <section class="gc-card flex h-[560px] flex-col overflow-hidden p-5 xl:h-[640px]">
                    <div class="mb-4 flex shrink-0 items-center justify-between gap-3">
                        <div>
                            <p class="text-sm" style="color:var(--gc-text-soft);">Carte</p>
                            <h2 class="text-lg font-semibold" style="color:var(--gc-text);">Trajets domicile vers RDV</h2>
                        </div>
                    </div>
                    <p id="booking-location-warning" class="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950" role="status" hidden></p>
                    <div id="booking-map" class="min-h-0 flex-1 overflow-hidden rounded-2xl border" style="border-color:var(--gc-border);"></div>
                </section>
                </div>
            </div>

            <section class="gc-card p-5">
                <div class="mb-4">
                    <p class="text-sm" style="color:var(--gc-text-soft);">Disponibilites visuelles</p>
                    <h2 class="text-lg font-semibold" style="color:var(--gc-text);">RDV existants des techniciens retournés</h2>
                </div>
                <div id="booking-calendar-loader" class="mb-4 hidden rounded-xl border px-4 py-3 text-sm" style="border-color:var(--gc-border);background:var(--gc-accent-soft);color:var(--gc-text);">
                    <div class="flex items-center justify-between gap-3">
                        <span id="booking-calendar-loader-detail">Calcul des propositions pour la semaine affichée...</span>
                        <span id="booking-calendar-loader-label" class="font-semibold">0%</span>
                    </div>
                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-white/70">
                        <div id="booking-calendar-loader-bar" class="h-full rounded-full transition-all duration-200" style="width:0%;background:var(--gc-primary);"></div>
                    </div>
                </div>
                @include('planner.partials.mymar-observation', ['mymarBannerId' => 'booking-mymar-status'])
                <div id="booking-calendar"></div>
            </section>
        </section>
    </div>

    <div id="booking-crm-detail-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p class="text-sm" style="color:var(--gc-text-soft);">{{ $bookingConnectorsEnabled ? 'Demande externe' : 'Dossier à placer' }}</p>
                    <h2 id="booking_crm_detail_title" class="text-xl font-semibold" style="color:var(--gc-text);"></h2>
                    <p id="booking_crm_detail_subtitle" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>
                </div>
                <button type="button" id="booking-crm-detail-close" class="gc-link">Fermer</button>
            </div>

            <div class="gc-appointment-modal-body">
                <section class="gc-appointment-modal-map-pane">
                    <div id="booking-crm-detail-map" class="gc-appointment-modal-map overflow-hidden rounded-2xl border bg-white" style="border-color:var(--gc-border);"></div>
                    <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">Carte libre: tu peux zoomer, dézoomer et te déplacer pour vérifier le point.</p>
                </section>

                <section class="gc-appointment-modal-info-pane space-y-4">
                    <div class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="dossiers" />Informations du dossier</h3>
                        <dl id="booking_crm_detail_infos" class="gc-appointment-info-grid mt-4"></dl>
                    </div>
                    <form id="booking-crm-detail-form" class="gc-appointment-section">
                        <h3 class="gc-appointment-section-title mb-4"><x-nav-icon name="edit" />Modifier les informations</h3>
                        <div class="grid grid-cols-1 gap-3">
                            <div>
                                <label class="gc-label" for="booking_crm_detail_service_id">Prestation</label>
                                <select id="booking_crm_detail_service_id" class="gc-input">
                                    <option value="">Prestation non renseignée</option>
                                    @foreach ($services as $service)
                                        <option value="{{ $service->id }}">{{ $service->display_type }} - {{ $service->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="relative">
                                <label class="gc-label" for="booking_crm_detail_address_input">Adresse</label>
                                <input id="booking_crm_detail_address_input" type="text" class="gc-input" autocomplete="off" placeholder="Adresse complète du RDV" />
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <button id="booking-crm-detail-save" type="submit" class="gc-btn-primary">Enregistrer</button>
                                    <span class="gc-help-tooltip">
                                        <button type="button" class="gc-help-tooltip-button" aria-label="Aide sur l’enregistrement de l’adresse">?</button>
                                        <span class="gc-help-tooltip-content" role="tooltip">{{ $bookingConnectorsEnabled ? 'Sauvegarde l’adresse corrigée, relance le géocodage Mapbox, met à jour le point GPS et pousse la correction côté Cofrac quand le RDV vient de Cofrac.' : 'Enregistre l’adresse dans le dossier et recalcule sa position avec Mapbox pour préparer le placement.' }}</span>
                                    </span>
                                </div>
                            </div>
                            <div>
                                <label class="gc-label" for="booking_crm_detail_comment">Commentaires</label>
                                <x-comment-editor id="booking_crm_detail_comment" placeholder="Commentaires du dossier ou notes internes" name="comment" />
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <button id="booking-crm-detail-save-comment" type="button" class="gc-btn-soft hidden">Enregistrer mon commentaire</button>
                                </div>
                            </div>
                            <details id="booking-crm-problem-section" class="gc-appointment-action-details" data-action-tone="danger">
                                <summary>Problème RDV</summary>
                                <div class="gc-appointment-action-details-body grid grid-cols-1 gap-3">
                                    <div>
                                        <label class="gc-label" for="booking_crm_problem_comment">Commentaire du problème</label>
                                        <x-comment-editor id="booking_crm_problem_comment" placeholder="Explique le problème rencontré" name="comment" />
                                    </div>
                                    <div>
                                        <label class="gc-label" for="booking_crm_problem_type">Type de problème</label>
                                        <select id="booking_crm_problem_type" class="gc-input">
                                            <option value="">Sélectionner un type</option>
                                            @foreach (($coffracProblemTypes ?? []) as $problemType)
                                                <option value="{{ $problemType['value'] }}" data-requires-recall="{{ ! empty($problemType['requires_recall']) ? '1' : '0' }}">
                                                    {{ $problemType['label'] ?? $problemType['value'] }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    @if (config('crm.v2_enabled'))
                                        <x-problem-comment-audience id="booking_crm_problem_audience" />
                                    @endif
                                    <div id="booking_crm_problem_recall_fields" class="{{ config('crm.v2_enabled') ? '' : 'hidden' }} grid grid-cols-1 gap-3 md:grid-cols-2">
                                        <div>
                                            <label class="gc-label" for="booking_crm_problem_recall_date">Date de rappel</label>
                                            <input id="booking_crm_problem_recall_date" type="date" class="gc-input" />
                                        </div>
                                        <div>
                                            <label class="gc-label" for="booking_crm_problem_recall_time">Heure de rappel</label>
                                            <input id="booking_crm_problem_recall_time" type="time" class="gc-input" />
                                        </div>
                                    </div>
                                    <div class="flex justify-end">
                                        <button id="booking-crm-detail-problem" type="button" class="gc-btn-danger">Déclarer le problème RDV</button>
                                    </div>
                                </div>
                            </details>
                        </div>

                        <div class="mt-4">
                            <p id="booking_crm_detail_status" class="hidden text-sm"></p>
                        </div>
                    </form>

                    <div class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title font-semibold" style="color:var(--gc-text);"><x-nav-icon name="comment" />Commentaires existants</h3>
                            <span id="booking_crm_detail_comments_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                        </div>
                        <div id="booking_crm_detail_comments" class="mt-3 space-y-2"></div>
                    </div>

                    <div class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title font-semibold" style="color:var(--gc-text);"><x-nav-icon name="document" />Documents</h3>
                            <div class="flex items-center gap-2">
                                <button id="booking-crm-detail-refresh-documents" type="button" class="gc-btn-soft px-3 py-1.5 text-xs">Mettre à jour</button>
                                <span id="booking_crm_detail_documents_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                            </div>
                        </div>
                        <p id="booking_crm_detail_documents_status" class="mt-2 hidden text-xs"></p>
                        <div id="booking_crm_detail_documents" class="mt-3 space-y-2"></div>
                    </div>
                </section>
            </div>
        </div>
    </div>

    <div id="booking-appointment-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p id="booking_modal_kind" class="text-sm" style="color:var(--gc-text-soft);">Rendez-vous</p>
                    <h2 id="booking_modal_title" class="text-xl font-semibold" style="color:var(--gc-text);"></h2>
                    <p id="booking_modal_subtitle" class="mt-1 text-sm" style="color:var(--gc-text-soft);"></p>
                </div>
                <button type="button" id="booking-modal-close" class="gc-link">Fermer</button>
            </div>

            <div class="gc-appointment-modal-body">
                <section class="gc-appointment-modal-map-pane">
                    <div id="booking-detail-map" class="gc-appointment-modal-map overflow-hidden rounded-2xl border bg-white" style="border-color:var(--gc-border);"></div>
                    <div id="booking_route_summary" class="mt-3 rounded-xl border p-4 text-sm" style="border-color:var(--gc-border);background:var(--gc-accent-soft);color:var(--gc-text);"></div>
                    <div id="booking_day_route_summary" class="mt-3 rounded-xl border p-4 text-sm" style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text);"></div>
                </section>

                <section class="gc-appointment-modal-info-pane space-y-4">
                    <div class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="appointments" />Informations du RDV</h3>
                        <dl class="gc-appointment-info-grid mt-4">
                            <div>
                                <dt style="color:var(--gc-text-soft);">Technicien</dt>
                                <dd id="booking_detail_technician" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                            <div>
                                <dt style="color:var(--gc-text-soft);">Client</dt>
                                <dd id="booking_detail_customer" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                            <div>
                                <dt style="color:var(--gc-text-soft);">Téléphone</dt>
                                <dd id="booking_detail_phone" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                            <div>
                                <dt style="color:var(--gc-text-soft);">Prestation</dt>
                                <dd id="booking_detail_service" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                            <div id="booking_detail_service_select_wrap" class="hidden">
                                <dt style="color:var(--gc-text-soft);">Prestation à définir</dt>
                                <dd class="mt-2">
                                    <select id="booking_detail_service_select" class="gc-input">
                                        <option value="">Sélectionner une prestation</option>
                                        @foreach ($services as $service)
                                            <option value="{{ $service->id }}" data-duration="{{ $service->average_duration_minutes }}">
                                                {{ $service->display_type }} - {{ $service->name }} ({{ $service->average_duration_minutes }} min)
                                            </option>
                                        @endforeach
                                    </select>
                                </dd>
                            </div>
                            <div id="booking_detail_lot_alias_select_wrap" class="hidden">
                                <dt style="color:var(--gc-text-soft);">Alias Cofrac</dt>
                                <dd class="mt-2">
                                    <select id="booking_detail_lot_alias_select" class="gc-input"></select>
                                    <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Override uniquement pour ce RDV, sans modifier l’alias global du lot.</p>
                                </dd>
                            </div>
                            <div>
                                <dt style="color:var(--gc-text-soft);">Adresse</dt>
                                <dd id="booking_detail_address" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                            <div>
                                <dt style="color:var(--gc-text-soft);">Origine trajet</dt>
                                <dd id="booking_detail_origin" class="font-medium" style="color:var(--gc-text);"></dd>
                            </div>
                        </dl>
                    </div>

                    <section class="gc-appointment-section">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="services" />Connecteurs</h3>
                                <p id="booking_detail_connector_summary" class="gc-appointment-section-subtitle"></p>
                            </div>
                            <span id="booking_detail_connector_badge" class="gc-status-pill gc-status-pill-neutral shrink-0">Local</span>
                        </div>
                        <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                            <div class="rounded-xl border bg-white px-3 py-2" style="border-color:var(--gc-border);">
                                <dt class="text-xs" style="color:var(--gc-text-soft);">Origine</dt>
                                <dd id="booking_detail_connector_origin" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                            </div>
                            <div class="rounded-xl border bg-white px-3 py-2" style="border-color:var(--gc-border);">
                                <dt class="text-xs" style="color:var(--gc-text-soft);">Référence</dt>
                                <dd id="booking_detail_connector_reference" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                            </div>
                            <div class="rounded-xl border bg-white px-3 py-2 sm:col-span-2" style="border-color:var(--gc-border);">
                                <dt class="text-xs" style="color:var(--gc-text-soft);">Global+</dt>
                                <dd id="booking_detail_connector_global_plus" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                            </div>
                        </dl>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title text-sm font-semibold" style="color:var(--gc-text);"><x-nav-icon name="comment" />Commentaires existants</h3>
                            <span id="booking_detail_comments_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                        </div>
                        <div id="booking_detail_comments" class="mt-3 space-y-2"></div>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title text-sm font-semibold" style="color:var(--gc-text);"><x-nav-icon name="document" />Documents</h3>
                            <div class="flex items-center gap-2">
                                @unless(config('crm.v2_enabled'))
                                    <button id="booking-detail-refresh-documents" type="button" class="gc-btn-soft px-3 py-1.5 text-xs">Mettre à jour</button>
                                @endunless
                                <span id="booking_detail_documents_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                            </div>
                        </div>
                        <p id="booking_detail_documents_status" class="mt-2 hidden text-xs"></p>
                        <div id="booking_detail_documents" class="mt-3 space-y-2"></div>
                    </section>

                    <form id="booking-detail-form" class="gc-appointment-section">
                        <input id="booking_detail_appointment_id" type="hidden" />
                        <input id="booking_detail_crm_id" type="hidden" />
                        <input id="booking_detail_technician_id" type="hidden" />

                        <div id="booking_detail_technician_select_wrap" class="mb-4 hidden">
                            <label class="gc-label" for="booking_detail_technician_select">Technicien</label>
                            <select id="booking_detail_technician_select" class="gc-input"></select>
                        </div>

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="gc-label" for="booking_detail_starts_at">Date et heure (heure de Paris)</label>
                                <input id="booking_detail_starts_at" type="datetime-local" class="gc-input" />
                            </div>
                            <div>
                                <label class="gc-label" for="booking_detail_duration">Durée prestation</label>
                                <input id="booking_detail_duration" type="number" min="30" max="480" step="5" class="gc-input" />
                            </div>
                        </div>

                        <div class="mt-4">
                            <label class="gc-label" for="booking_detail_comment">Commentaire</label>
                            <x-comment-editor id="booking_detail_comment" rows="5" name="comment" />
                            <div class="mt-2 flex flex-wrap items-center justify-end gap-2">
                                <button id="booking-save-comment-btn" type="button" class="gc-btn-soft hidden">Enregistrer mon commentaire</button>
                            </div>
                        </div>

                        <details id="booking-problem-section" class="gc-appointment-action-details mt-4" data-action-tone="danger">
                            <summary>Problème RDV</summary>
                            <div class="gc-appointment-action-details-body grid grid-cols-1 gap-3">
                                <div>
                                    <label class="gc-label" for="booking_problem_comment">Commentaire du problème</label>
                                    <x-comment-editor id="booking_problem_comment" placeholder="Explique le problème rencontré" name="comment" />
                                </div>
                                <div>
                                    <label class="gc-label" for="booking_problem_type">Type de problème</label>
                                    <select id="booking_problem_type" class="gc-input">
                                        <option value="">Sélectionner un type</option>
                                        @foreach (($coffracProblemTypes ?? []) as $problemType)
                                            <option value="{{ $problemType['value'] }}" data-requires-recall="{{ ! empty($problemType['requires_recall']) ? '1' : '0' }}">
                                                {{ $problemType['label'] ?? $problemType['value'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                @if (config('crm.v2_enabled'))
                                    <x-problem-comment-audience id="booking_problem_audience" />
                                @endif
                                <div id="booking_problem_recall_fields" class="{{ config('crm.v2_enabled') ? '' : 'hidden' }} grid grid-cols-1 gap-3 md:grid-cols-2">
                                    <div>
                                        <label class="gc-label" for="booking_problem_recall_date">Date de rappel</label>
                                        <input id="booking_problem_recall_date" type="date" class="gc-input" />
                                    </div>
                                    <div>
                                        <label class="gc-label" for="booking_problem_recall_time">Heure de rappel</label>
                                        <input id="booking_problem_recall_time" type="time" class="gc-input" />
                                    </div>
                                </div>
                                <div class="flex justify-end">
                                    <button id="booking-problem-appointment-btn" type="button" class="gc-btn-danger">Déclarer le problème RDV</button>
                                </div>
                            </div>
                        </details>

                        <div id="booking_detail_status" class="mt-3 hidden text-sm"></div>

                        <div class="mt-4 flex flex-wrap justify-end gap-2">
                            @if (config('crm.v2_enabled'))
                                <button id="booking-place-alongside-btn" type="button" class="gc-btn-secondary hidden">Placer le dossier ici</button>
                                <button id="booking-force-placement-btn" type="button" class="gc-btn-danger hidden">Forcer le placement</button>
                            @endif
                            <button id="booking-confirm-suggestion-btn" type="button" class="gc-btn-primary">Valider la prise du RDV</button>
                        </div>
                        @if (config('crm.v2_enabled'))
                            <p class="mt-3 text-xs" style="color:var(--gc-text-soft);">Chevauchement autorisé à la même adresse ou à moins de 1 km à vol d’oiseau. Le placement forcé demande une confirmation et reste tracé.</p>
                        @endif
                    </form>
                </section>
            </div>
        </div>
    </div>

    @if (config('crm.v2_enabled'))
        <dialog id="booking-force-confirmation" class="gc-booking-force-dialog gc-card m-auto p-5" aria-labelledby="booking-force-title">
            <form method="dialog" class="space-y-4">
                <h2 id="booking-force-title" class="text-lg font-semibold" style="color:#9f1239;">Forcer ce placement ?</h2>
                <dl class="space-y-2 text-sm">
                    <div><dt class="gc-label">Technicien</dt><dd data-force-technician></dd></div>
                    <div><dt class="gc-label">Date et heure</dt><dd data-force-date></dd></div>
                    <div><dt class="gc-label">Client et adresse</dt><dd data-force-customer></dd><dd data-force-address></dd></div>
                </dl>
                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm" style="color:#92400e;">Ce RDV sera placé malgré les chevauchements, absences ou contraintes de trajet et d’horaires. Vérifie l’organisation avec le technicien. Cette action sera enregistrée dans l’historique interne.</p>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" required data-force-accepted class="mt-1"><span>Je confirme ce placement forcé.</span></label>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="submit" value="cancel" formnovalidate class="gc-btn-secondary">Annuler</button>
                    <button type="submit" value="confirm" class="gc-btn-danger">Confirmer le placement forcé</button>
                </div>
            </form>
        </dialog>
    @endif

    <div id="booking-lot-contact-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p class="text-sm" style="color:var(--gc-text-soft);">Traitement téléphonique</p>
                    <h2 id="booking_lot_contact_title" class="text-xl font-semibold" style="color:var(--gc-text);">Dossier du lot</h2>
                    <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">Le contact sera enregistré sans ajouter de visite au planning.</p>
                </div>
                <button type="button" id="booking-lot-contact-close" class="gc-link">Fermer</button>
            </div>

            <div class="overflow-y-auto p-4">
                <section id="lot-contact-global">
                    <div class="gc-appointment-section gc-appointment-section-muted" id="lot-contact-global-intro">
                        <h3 class="gc-appointment-section-title">Global+ · Samuel</h3>
                        <p class="mt-1 text-sm">Après enregistrement, vérifiez la fiche et confirmez la création dans Global+. L’heure de l’appel sera celle de l’enregistrement.</p>
                    </div>
                </section>
                <section class="mt-4">
                    <form id="booking-lot-contact-form" class="gc-appointment-section space-y-4">
                        <div>
                            <label class="gc-label" for="booking_lot_contact_satisfaction">Résultat du contact</label>
                            <select id="booking_lot_contact_satisfaction" class="gc-input" required>
                                <option value="">Sélectionner</option>
                                <option value="1">Satisfaisant</option>
                                <option value="0">Non satisfaisant</option>
                            </select>
                        </div>

                        <div>
                            <label class="gc-label" for="booking_lot_contact_comment">Commentaire</label>
                            <x-comment-editor id="booking_lot_contact_comment" maxlength="2000" required placeholder="Résumé de l’appel, éléments constatés, suite à donner..." name="comment" />
                        </div>

                        <p id="booking_lot_contact_status" class="hidden text-sm"></p>

                        <div class="flex justify-end gap-2 border-t pt-4" style="border-color:var(--gc-border);">
                            <button id="booking-lot-contact-cancel" type="button" class="gc-btn-soft">Annuler</button>
                            <button id="booking-lot-contact-submit" type="submit" class="gc-btn-primary disabled:cursor-not-allowed disabled:opacity-50" disabled>
                                Enregistrer le contact
                            </button>
                        </div>
                    </form>
                </section>
            </div>
        </div>
    </div>

    @include('planner.partials.calendar-engine', ['calendarLocales' => true])
    <link href="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.css" rel="stylesheet">
    <script src="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.js"></script>

    <style>
        .gc-booking-force-dialog { width: min(32rem, calc(100% - 2rem)); max-height: calc(100dvh - 2rem); overflow-y: auto; }
        .gc-booking-force-dialog::backdrop { background: #0f172a99; }
        .booking-lot-details > summary::-webkit-details-marker {
            display: none;
        }

        .booking-lot-details[open] .booking-lot-chevron {
            transform: rotate(180deg);
        }

        #booking-calendar .fc-timegrid-event,
        #booking-calendar .fc-v-event .fc-event-main {
            overflow: visible;
        }

        #booking-calendar .booking-calendar-event-content {
            position: relative;
            min-height: 100%;
            padding: 3px 5px;
            overflow: hidden;
        }

        #booking-calendar .appointment-suggestion { border-width: 1px !important; box-shadow: none; }
        #booking-calendar .booking-calendar-suggestion { display: flex; align-items: center; flex-wrap: wrap; gap: 3px 7px; padding: 3px 5px; font-size: 11px; line-height: 1.35; font-weight: 500; }
        #booking-calendar .booking-calendar-suggestion-label { display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; font-weight: 650; }
        #booking-calendar .booking-calendar-suggestion-label svg { width: 13px; height: 13px; flex: none; }
        #booking-calendar .booking-calendar-suggestion-time { white-space: nowrap; font-variant-numeric: tabular-nums; }
        #booking-calendar .booking-calendar-suggestion-technician { flex-basis: 100%; font-size: 10px; overflow-wrap: anywhere; }

        #booking-calendar .booking-calendar-event-content.has-travel-badges {
            padding-top: 3px;
        }

        #booking-calendar .booking-calendar-event-header {
            display: flex;
            min-width: 0;
            align-items: center;
            gap: 4px;
            line-height: 1;
        }

        #booking-calendar .booking-calendar-event-main {
            display: flex;
            min-width: 0;
            flex-direction: column;
            gap: 1px;
        }

        #booking-calendar .booking-calendar-event-time,
        #booking-calendar .booking-calendar-event-title {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        #booking-calendar .booking-calendar-event-time {
            flex: 0 0 auto;
            font-size: 10px;
            font-weight: 800;
            line-height: 1.1;
            opacity: .92;
        }

        #booking-calendar .booking-calendar-event-title {
            font-size: 11px;
            font-weight: 700;
            line-height: 1.2;
            margin-top: 2px;
        }

        #booking-calendar .booking-calendar-event-badges {
            position: static;
            z-index: 4;
            display: flex;
            min-width: 0;
            flex: 1 1 auto;
            flex-wrap: nowrap;
            justify-content: flex-end;
            gap: 2px;
            pointer-events: none;
        }

        #booking-calendar .appointment-has-travel-badges {
            z-index: 5;
        }

        #booking-calendar .appointment-has-travel-badges:hover {
            z-index: 20;
        }

        #booking-calendar .booking-calendar-travel-badge {
            max-width: 62px;
            overflow: hidden;
            border: 1px solid rgba(15, 23, 42, .14);
            border-radius: 999px;
            background: rgba(255, 255, 255, .94);
            box-shadow: 0 4px 12px rgba(15, 23, 42, .16);
            color: #1f2937;
            font-size: 9px;
            font-weight: 900;
            line-height: 1.1;
            padding: 2px 5px;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        #booking-calendar .booking-calendar-travel-badge.is-before {
            background: #ecfeff;
            color: #155e75;
        }

        #booking-calendar .booking-calendar-travel-badge.is-after {
            background: #fef3c7;
            color: #92400e;
        }

        #booking-calendar .appointment-replacement-target {
            border-color: #faff00 !important;
            box-shadow: 0 0 0 3px #faff00, 0 0 18px rgba(250, 255, 0, .75) !important;
            opacity: .92;
        }
    </style>

    <script>
        const bookingMode = @json($bookingMode ?? 'create');
        const bookingIsReplacementMode = bookingMode === 'replace';
        const bookingAnalyzeUrl = @json(route('planner.book.analyze', [], false));
        const bookingCrmIndexUrl = @json(route('planner.book.crm-appointments.index'));
        const bookingConnectorsEnabled = @json($bookingConnectorsEnabled);
        const bookingForcePlacementEnabled = @json((bool) config('crm.v2_enabled'));
        const bookingPaginationLabels = @json(__('pagination'));
        const bookingCrmRefreshUrl = @json(route('planner.book.crm-appointments.refresh'));
        const bookingCrmRefreshOneUrlTemplate = @json(route('planner.book.crm-appointments.refresh-one', ['crmAppointmentId' => '__CRM_APPOINTMENT__']));
        const bookingCrmUpdateUrlTemplate = @json(route('planner.book.crm-appointments.update', ['crmAppointmentId' => '__CRM_APPOINTMENT__']));
        const bookingCrmProblemUrlTemplate = @json(route('planner.book.crm-appointments.problem', ['crmAppointmentId' => '__CRM_APPOINTMENT__']));
        const bookingTechnicianSearchUrl = @json(route('planner.book.technicians.search'));
        const bookingCalendarWindowUrl = @json(route('planner.book.calendar-window', [], false));
        const bookingStoreUrl = @json(route('planner.book.appointments.store'));
        const bookingMailPreviewUrlTemplate = @json(route('planner.book.appointments.mail.preview', ['appointment' => '__APPOINTMENT__']));
        const bookingMailSendUrlTemplate = @json(route('planner.book.appointments.mail.send', ['appointment' => '__APPOINTMENT__']));
        const bookingMailStatusUrlTemplate = @json(route('planner.book.appointments.mail.status', ['appointment' => '__APPOINTMENT__']));
        const updateBookingMailDelivery = (id, messages) => document.getElementById('booking-mail-delivery')?.dispatchEvent(new CustomEvent('cofrac:mail-status', {
            detail: { url: id ? bookingMailStatusUrlTemplate.replace('__APPOINTMENT__', id) : '', messages },
        }));
        const bookingCommentUrlTemplate = @json(route('planner.tracking.appointments.comment', ['appointment' => '__APPOINTMENT__']));
        const bookingProblemUrlTemplate = @json(route('planner.tracking.appointments.problem', ['appointment' => '__APPOINTMENT__']));
        const bookingAppointmentRefreshUrlTemplate = @json(route('planner.tracking.appointments.coffrac.refresh', ['appointment' => '__APPOINTMENT__']));
        const bookingTrackingUrl = @json($bookingTrackingUrl ?? route('planner.tracking'));
        const bookingReplaceSearchUrl = @json($replaceSearchUrl ?? null);
        const bookingReplacementPageUrl = @json($replacementPageUrl ?? url()->current());
        const bookingCsrfToken = @json(csrf_token());
        const bookingMapboxToken = @json($mapboxToken);
        const bookingInitialCrmAppointmentId = @json($initialCrmAppointmentId);
        const bookingInitialReplaceAppointmentId = @json($initialReplaceAppointmentId ?? null);
        const bookingServices = @json($bookingServices);
        const bookingMailTemplates = @json($bookingMailTemplates);
        let bookingCrmAppointments = @json($crmAppointments->values());
        const routeColors = ['#1d4ed8', '#0f766e', '#b45309', '#7e22ce', '#be123c', '#475569', '#a16207', '#0369a1'];
        let bookingMap = null;
        let bookingCalendar = null;
        let bookingMapMarkers = [];
        let crmDetailMap = null;
        let crmDetailMapMarkers = [];
        let currentCrmDetailAppointmentId = null;
        let bookingInitialCrmDetailComment = '';
        let bookingTravelTooltip = null;
        let bookingPlacedTooltip = null;
        let bookingCrmAppointmentTooltip = null;
        let bookingCrmCommentTooltipTarget = null;
        let currentTechnicianColors = {};
        let currentCrmAppointmentId = null;
        let currentAnalysisPayload = null;
        let currentAppointmentRequest = null;
        let bookingAnalysisGeneration = 0;
        let currentTechnicians = [];
        let selectedTechnicianIds = new Set();
        let currentFilters = null;
        let currentCalendarEvents = [];
        let currentCalendarSuggestions = [];
        let technicianSearchAbortController = null;
        let technicianSearchTimer = null;
        let calendarWindowAbortController = null;
        let bookingInitialDetailComment = '';
        let calendarWindowRequestId = 0;
        let lastCalendarDateInfo = null;
        let mapRenderRequestId = 0;
        let shouldFetchCalendarWindow = false;
        let detailMap = null;
        let detailMapMarkers = [];
        let detailMapLayerHandlers = [];
        let detailMapRenderRequestId = 0;
        let selectedCalendarEvent = null;

        const mapboxTokenPreview = () => {
            if (!bookingMapboxToken) return null;

            return `${String(bookingMapboxToken).slice(0, 10)}...${String(bookingMapboxToken).slice(-6)}`;
        };

        const mapboxStatus = () => ({
            token_found: Boolean(bookingMapboxToken),
            token_preview: mapboxTokenPreview(),
            mapboxgl_found: Boolean(window.mapboxgl),
            mapboxgl_version: window.mapboxgl?.version || null,
            script_tag_found: Boolean(document.querySelector('script[src*="mapbox-gl.js"]')),
            css_tag_found: Boolean(document.querySelector('link[href*="mapbox-gl.css"]')),
        });

        const sanitizeMapboxUrl = (url) => {
            const clone = new URL(url.toString());
            if (clone.searchParams.has('access_token')) {
                clone.searchParams.set('access_token', '[masked]');
            }

            return clone.toString();
        };

        const mapboxDebug = () => {};

        const showMapboxUnavailable = (containerId, reason) => {
            const container = document.getElementById(containerId);
            if (!container) return;

            container.innerHTML = `
                <div class="flex h-full min-h-[260px] items-center justify-center rounded-2xl border border-dashed px-5 text-center" style="border-color:var(--gc-border);background:var(--gc-accent-soft);color:var(--gc-text);">
                    <div>
                        <p class="font-semibold">Mapbox indisponible</p>
                        <p class="mt-2 text-sm" style="color:var(--gc-text-soft);">${escapeHtml(reason)}</p>
                        <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">token: ${bookingMapboxToken ? 'present' : 'absent'} · mapboxgl: ${window.mapboxgl ? 'present' : 'absent'}</p>
                    </div>
                </div>
            `;
        };

        const analysisSection = document.getElementById('booking-analysis-section');
        const crmBookingSection = document.getElementById('crm-booking-section');
        const bookingReplacementSearchSection = document.getElementById('booking-replacement-search-section');
        const placementConfirmationSection = document.getElementById('booking-placement-confirmation');
        const bookingFeedback = document.getElementById('booking-feedback');
        const bookingResultsAnchor = document.getElementById('booking-results-anchor');
        const bookingDossierSummary = document.getElementById('booking-dossier-summary');
        const updateBookingDossierSummary = (appointment) => {
            if (!bookingDossierSummary) return;
            const summary = appointment ? {
                beneficiary: appointment.beneficiary_name || appointment.customer_name || `${appointment.first_name || ''} ${appointment.last_name || ''}`.trim(),
                phone_numbers: appointment.phone ? [{ label: appointment.phone }] : [],
                email: appointment.customer_email || appointment.email, address: appointment.address,
                postal_code: appointment.postal_code, city: appointment.city,
                service: appointment.service?.name || appointment.service_display_name || appointment.service_name,
                site: appointment.site_name, installer: appointment.installer_name,
                lot: appointment.external_payload?.lot_name,
                delegataire: appointment.external_payload?.lot_delegataire,
                ...appointment.dossier_summary,
                location_warning: appointment.location_warning || appointment.dossier_summary?.location_warning,
            } : null;
            bookingDossierSummary.dataset.bookingSummary = JSON.stringify(summary);
            bookingDossierSummary.dispatchEvent(new CustomEvent('techcalendar:booking-summary-updated'));
        };
        const bookingCrmSearch = document.getElementById('booking_crm_search');
        const bookingCrmCompany = document.getElementById('booking_crm_company');
        const bookingCrmSort = document.getElementById('booking_crm_sort');
        const bookingFilterSummary = document.getElementById('booking-filter-summary');
        const bookingCrmGrid = document.getElementById('booking-crm-grid');
        let bookingCrmCards = Array.from(document.querySelectorAll('.crm-appointment-card'));
        const bookingCrmEmpty = document.getElementById('booking-crm-empty');
        const bookingCrmSource = document.getElementById('booking-crm-source');
        const bookingLotSource = document.getElementById('booking-lot-source');
        const bookingMymarSource = document.getElementById('booking-mymar-source');
        const bookingSourceTabs = Array.from(document.querySelectorAll('[data-booking-source]'));
        const bookingSourceDescription = document.getElementById('booking-source-description');
        const bookingPendingSummary = document.getElementById('booking-pending-summary');
        const bookingCrmSearchWrap = document.getElementById('booking-crm-search-wrap');
        const bookingCrmPagination = document.getElementById('booking-crm-pagination');
        const bookingCrmRefreshButton = document.getElementById('booking-crm-refresh');
        const bookingExternalRefreshButtons = Array.from(document.querySelectorAll('[data-external-refresh-source]'));
        const bookingCrmRefreshStatus = document.getElementById('booking-crm-refresh-status');
        const techniciansList = document.getElementById('eligible-technicians-list');
        const technicianSearchInput = document.getElementById('eligible-technician-search');
        const technicianSearchResults = document.getElementById('eligible-technician-search-results');
        const technicianSearchStatus = document.getElementById('eligible-technician-search-status');
        const technicianSelectionCount = document.getElementById('eligible-technician-selection-count');
        const technicianSelectAllButton = document.getElementById('eligible-technician-select-all');
        const bookingAppointmentModal = document.getElementById('booking-appointment-modal');
        const bookingCrmDetailModal = document.getElementById('booking-crm-detail-modal');
        const bookingCrmDetailForm = document.getElementById('booking-crm-detail-form');
        const bookingCrmDetailService = document.getElementById('booking_crm_detail_service_id');
        const bookingCrmDetailAddress = document.getElementById('booking_crm_detail_address_input');
        const bookingCrmDetailComment = document.getElementById('booking_crm_detail_comment');
        const bookingCrmDetailStatus = document.getElementById('booking_crm_detail_status');
        const bookingCrmDetailSave = document.getElementById('booking-crm-detail-save');
        const bookingCrmDetailProblem = document.getElementById('booking-crm-detail-problem');
        const bookingCrmDetailSaveComment = document.getElementById('booking-crm-detail-save-comment');
        const bookingCrmProblemSection = document.getElementById('booking-crm-problem-section');
        const bookingCrmProblemComment = document.getElementById('booking_crm_problem_comment');
        const bookingCrmProblemType = document.getElementById('booking_crm_problem_type');
        const bookingCrmProblemRecallFields = document.getElementById('booking_crm_problem_recall_fields');
        const bookingCrmProblemRecallDate = document.getElementById('booking_crm_problem_recall_date');
        const bookingCrmProblemRecallTime = document.getElementById('booking_crm_problem_recall_time');
        const bookingCrmDetailRefreshDocuments = document.getElementById('booking-crm-detail-refresh-documents');
        const bookingCrmDetailDocumentsStatus = document.getElementById('booking_crm_detail_documents_status');
        const bookingDetailRefreshDocuments = document.getElementById('booking-detail-refresh-documents');
        const bookingDetailDocumentsStatus = document.getElementById('booking_detail_documents_status');
        const bookingProblemSection = document.getElementById('booking-problem-section');
        const bookingProblemComment = document.getElementById('booking_problem_comment');
        const bookingProblemType = document.getElementById('booking_problem_type');
        const bookingProblemRecallFields = document.getElementById('booking_problem_recall_fields');
        const bookingProblemRecallDate = document.getElementById('booking_problem_recall_date');
        const bookingProblemRecallTime = document.getElementById('booking_problem_recall_time');
        const bookingDetailStatus = document.getElementById('booking_detail_status');
        const bookingDetailComment = document.getElementById('booking_detail_comment');
        const bookingSaveComment = document.getElementById('booking-save-comment-btn');
        const manualBookingSection = document.getElementById('manual-booking-section');
        const manualBookingStatus = document.getElementById('manual-booking-status');
        const manualBookingToggle = document.getElementById('manual-booking-toggle');
        const bookingAnalysisLoader = document.getElementById('booking-analysis-loader');
        const bookingAnalysisLoaderTitle = document.getElementById('booking-analysis-loader-title');
        const bookingAnalysisLoaderDetail = document.getElementById('booking-analysis-loader-detail');
        const bookingAnalysisLoaderLabel = document.getElementById('booking-analysis-loader-label');
        const bookingAnalysisLoaderBar = document.getElementById('booking-analysis-loader-bar');
        const bookingCalendarLoader = document.getElementById('booking-calendar-loader');
        const bookingCalendarLoaderDetail = document.getElementById('booking-calendar-loader-detail');
        const bookingCalendarLoaderLabel = document.getElementById('booking-calendar-loader-label');
        const bookingCalendarLoaderBar = document.getElementById('booking-calendar-loader-bar');
        const confirmationTrackLink = document.getElementById('booking-confirmation-track-link');
        const confirmationMailToggle = document.getElementById('booking-confirmation-mail-toggle');
        const confirmationMailPanel = document.getElementById('booking-confirmation-mail-panel');
        const confirmationMailForm = document.getElementById('booking-confirmation-mail-form');
        const confirmationMailTemplate = document.getElementById('booking_confirmation_mail_template');
        const confirmationMailRecipient = document.getElementById('booking_confirmation_mail_recipient');
        const confirmationMailSubject = document.getElementById('booking_confirmation_mail_subject');
        const confirmationMailBody = document.getElementById('booking_confirmation_mail_body');
        const confirmationMailStatus = document.getElementById('booking_confirmation_mail_status');
        const confirmationMailSend = document.getElementById('booking-confirmation-mail-send');
        const confirmationMailPreviewSubject = document.getElementById('booking_confirmation_mail_preview_subject');
        const confirmationMailPreviewStatus = document.getElementById('booking_confirmation_mail_preview_status');
        const confirmationMailPreviewFrame = document.getElementById('booking_confirmation_mail_preview_frame');
        const confirmationGlobalPlusCard = document.getElementById('booking-confirmation-global-plus-card');
        const confirmationGlobalPlusSummary = document.getElementById('booking-confirmation-global-plus-summary');
        const confirmationGlobalPlusBadge = document.getElementById('booking-confirmation-global-plus-badge');
        const confirmationGlobalPlusError = document.getElementById('booking-confirmation-global-plus-error');
        const confirmationGlobalPlusOpen = document.getElementById('booking-confirmation-global-plus-open');
        const confirmationGlobalPlusSyncDocuments = document.getElementById('booking-confirmation-global-plus-sync-documents');
        const confirmationGlobalPlusForm = document.getElementById('booking-confirmation-global-plus-form');
        const confirmationGlobalPlusFormStatus = document.getElementById('booking-confirmation-global-plus-form-status');
        const confirmationGlobalPlusVersion = document.getElementById('booking_confirmation_global_plus_version');
        const confirmationGlobalPlusClient = document.getElementById('booking_confirmation_global_plus_client');
        const confirmationGlobalPlusClientConfirmed = document.getElementById('booking_confirmation_global_plus_client_confirmed');
        const confirmationGlobalPlusControllerSummary = document.getElementById('booking-confirmation-global-plus-controller-summary');
        const confirmationGlobalPlusController = document.getElementById('booking_confirmation_global_plus_controller_id');
        const confirmationGlobalPlusInstaller = document.getElementById('booking_confirmation_global_plus_installer');
        const confirmationGlobalPlusInstallerName = document.getElementById('booking_confirmation_global_plus_installer_name');
        const confirmationGlobalPlusInstallerSiren = document.getElementById('booking_confirmation_global_plus_installer_siren');
        const confirmationGlobalPlusInstallerAddress = document.getElementById('booking_confirmation_global_plus_installer_address');
        const confirmationGlobalPlusInstallerPostalCode = document.getElementById('booking_confirmation_global_plus_installer_postal_code');
        const confirmationGlobalPlusInstallerCity = document.getElementById('booking_confirmation_global_plus_installer_city');
        const confirmationGlobalPlusInstallerPhone = document.getElementById('booking_confirmation_global_plus_installer_phone');
        const confirmationGlobalPlusTitle = document.getElementById('booking_confirmation_global_plus_title');
        const confirmationGlobalPlusSubTitle = document.getElementById('booking_confirmation_global_plus_sub_title');
        const confirmationGlobalPlusPrecariousness = document.getElementById('booking_confirmation_global_plus_precariousness');
        const confirmationGlobalPlusSendDocuments = document.getElementById('booking_confirmation_global_plus_send_documents');
        const confirmationGlobalPlusSubmit = document.getElementById('booking-confirmation-global-plus-submit');
        const bookingReplacementSearchForm = document.getElementById('booking-replacement-search-form');
        const bookingReplacementSearchQuery = document.getElementById('booking_replacement_search_query');
        const bookingReplacementSearchDateFrom = document.getElementById('booking_replacement_search_date_from');
        const bookingReplacementSearchDateTo = document.getElementById('booking_replacement_search_date_to');
        const bookingReplacementSearchStatusFilter = document.getElementById('booking_replacement_search_status');
        const bookingReplacementSearchSubmit = document.getElementById('booking-replacement-search-submit');
        const bookingReplacementSearchReset = document.getElementById('booking-replacement-search-reset');
        const bookingReplacementSearchSummary = document.getElementById('booking-replacement-search-summary');
        const bookingReplacementSearchStatus = document.getElementById('booking-replacement-search-status');
        const bookingReplacementSearchResults = document.getElementById('booking-replacement-search-results');
        const bookingCrmPageSize = 10;
        const bookingSourceModeStorageKey = 'techcalendar.planner.book.source_mode';
        let bookingCrmPage = 1;
        let bookingSourceMode = 'crm';
        let bookingReplacementSearchAbortController = null;
        const bookingReplacementSearchResultEvents = new Map();
        let bookingAnalysisProgress = 0;
        let bookingAnalysisProgressTimer = null;
        let bookingCalendarProgress = 0;
        let bookingCalendarProgressTimer = null;
        let externalSyncSubscription = null;
        let externalSyncLocalRefreshTimer = null;
        let externalSyncPollingTimer = null;
        let externalSyncPollStartedAt = null;
        let confirmationMailAppointmentId = null;
        let confirmationMailPreviewTimer = null;
        let confirmationMailPreviewAbortController = null;
        let confirmationMailSent = false;
        let confirmationGlobalPlusAppointment = null;
        let confirmationGlobalPlusReferences = null;
        let confirmationGlobalPlusSending = false;
        const confirmationGlobalPlusReferencesCache = new Map();

        const externalRefreshStatusStyles = {
            available: {
                background: '#dcfce7',
                color: '#15803d',
                borderColor: '#86efac',
            },
            syncing: {
                background: '#fef3c7',
                color: '#b45309',
                borderColor: '#fcd34d',
            },
            unavailable: {
                background: '#fee2e2',
                color: '#be123c',
                borderColor: '#fecdd3',
            },
        };

        const escapeHtml = (value) => String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');

        const formatShortDate = (value) => {
            if (!value) return '-';

            return window.TechCalendarDateTime.formatAppointmentDateTime(value);
        };

        const formatShortDateTime = (value) => {
            if (!value) return '-';

            const date = new Date(value);

            if (Number.isNaN(date.getTime())) {
                return String(value);
            }

            return window.TechCalendarDateTime.formatAppointmentDateTime(value, {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            });
        };

        const bookingSearchEyeIcon = () => `
            <svg viewBox="0 0 24 24" aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M2.25 12s3.5-6.75 9.75-6.75S21.75 12 21.75 12 18.25 18.75 12 18.75 2.25 12 2.25 12Z" />
                <circle cx="12" cy="12" r="3" />
            </svg>
        `;

        const bookingSearchReplaceIcon = () => `
            <svg viewBox="0 0 24 24" aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M4 7h10a4 4 0 0 1 0 8H7" />
                <path d="M7 11 3 7l4-4" />
                <path d="M20 17h-8a4 4 0 0 0 0 8" transform="translate(0 -4)" />
            </svg>
        `;

        const bookingPostalCity = (props) => [props.postal_code, props.city]
            .filter(Boolean)
            .join(' ')
            .trim();

        const bookingFullAddress = (props) => {
            const address = String(props.address || '').trim();
            const postalCity = bookingPostalCity(props);
            const location = String(props.location_label || '').trim();
            const suffix = postalCity || (location && location !== address ? location : '');

            if (!address) {
                return suffix || 'Adresse non renseignée';
            }

            if (!suffix || address.toLowerCase().includes(suffix.toLowerCase())) {
                return address;
            }

            return `${address}, ${suffix}`;
        };

        const normalizeBookingEventPayload = (payload) => {
            const event = {
                id: String(payload.id),
                title: payload.title || '',
                start: payload.start ? new Date(payload.start) : null,
                end: payload.end ? new Date(payload.end) : null,
                backgroundColor: payload.backgroundColor || null,
                borderColor: payload.borderColor || null,
                textColor: payload.textColor || null,
                classNames: Array.isArray(payload.classNames) ? payload.classNames : [],
                extendedProps: payload.extendedProps || {},
                setExtendedProp(key, value) {
                    this.extendedProps = {
                        ...(this.extendedProps || {}),
                        [key]: value,
                    };
                },
                setProp(key, value) {
                    this[key] = value;
                },
            };

            return event;
        };

        const setBookingReplacementSearchStatus = (message = '', type = 'info') => {
            if (!bookingReplacementSearchStatus) return;

            bookingReplacementSearchStatus.textContent = message;
            bookingReplacementSearchStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
            bookingReplacementSearchStatus.style.background = type === 'error'
                ? '#fff1f2'
                : (type === 'success' ? '#ecfdf5' : 'var(--gc-accent-soft)');
            bookingReplacementSearchStatus.classList.toggle('hidden', message === '');
        };

        const renderBookingReplacementSearchResults = (appointments) => {
            if (!bookingReplacementSearchResults || !bookingReplacementSearchSummary) return;

            bookingReplacementSearchResultEvents.clear();

            if (!appointments.length) {
                bookingReplacementSearchSummary.textContent = '0 RDV trouvé.';
                bookingReplacementSearchResults.innerHTML = '<div class="px-4 py-5 text-sm" style="color:var(--gc-text-soft);">Aucun RDV ne correspond à cette recherche.</div>';
                return;
            }

            const events = appointments.map(normalizeBookingEventPayload);

            events.forEach((event) => bookingReplacementSearchResultEvents.set(String(event.id), event));

            bookingReplacementSearchSummary.textContent = `${events.length} RDV trouvé(s), 50 maximum affichés.`;
            bookingReplacementSearchResults.innerHTML = events.map((event) => {
                const props = event.extendedProps || {};
                const fullAddress = bookingFullAddress(props);
                const statusLabel = props.status === 'problem' ? 'Problème RDV' : 'Planifié';
                const statusStyle = props.status === 'problem'
                    ? 'background:#fff7ed;color:#9a3412;border-color:#fdba74;'
                    : 'background:#ecfdf5;color:#047857;border-color:#86efac;';

                return `
                    <article class="grid grid-cols-1 gap-2 px-4 py-3 text-sm transition hover:bg-[color:var(--gc-accent-soft)] lg:grid-cols-[1.2fr_1fr_1fr_1.4fr_170px] lg:items-center lg:gap-3">
                        <div class="min-w-0">
                            <p class="truncate font-semibold" style="color:var(--gc-text);">${escapeHtml(props.customer_name || 'Client non renseigné')}</p>
                            <p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${escapeHtml([props.customer_phone, props.external_reference ? `Ref. ${props.external_reference}` : null].filter(Boolean).join(' · '))}</p>
                        </div>
                        <div class="min-w-0">
                            <p class="truncate font-medium" style="color:var(--gc-text);">${escapeHtml(props.technician_name || 'Technicien non renseigné')}</p>
                        </div>
                        <div>
                            <p class="font-medium" style="color:var(--gc-text);">${escapeHtml(formatShortDateTime(event.start))}</p>
                            <span class="mt-1 inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold" style="${statusStyle}">${escapeHtml(statusLabel)}</span>
                        </div>
                        <div class="min-w-0">
                            <p class="truncate font-medium" style="color:var(--gc-text);">${escapeHtml(props.service_label || 'Prestation non renseignée')}</p>
                            <p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${escapeHtml(fullAddress)}</p>
                        </div>
                        <div class="flex flex-wrap justify-start gap-2 lg:justify-end">
                            <button type="button" class="gc-btn-soft inline-flex items-center gap-2 px-3 py-1.5 text-xs" data-booking-replacement-view="${escapeHtml(event.id)}" aria-label="Voir le RDV">
                                ${bookingSearchEyeIcon()}
                                Voir
                            </button>
                            <button type="button" class="gc-btn-primary inline-flex items-center gap-2 px-3 py-1.5 text-xs" data-booking-replacement-start="${escapeHtml(event.id)}" aria-label="Replacer le RDV">
                                ${bookingSearchReplaceIcon()}
                                Replacer
                            </button>
                        </div>
                    </article>
                `;
            }).join('');
        };

        const runBookingReplacementSearch = async () => {
            if (!bookingReplaceSearchUrl || !bookingReplacementSearchSubmit) return;

            bookingReplacementSearchAbortController?.abort();
            bookingReplacementSearchAbortController = new AbortController();
            bookingReplacementSearchSubmit.disabled = true;
            bookingReplacementSearchSubmit.textContent = 'Recherche...';
            setBookingReplacementSearchStatus('Recherche des RDV en cours...');

            try {
                const response = await fetch(bookingReplaceSearchUrl, {
                    method: 'POST',
                    signal: bookingReplacementSearchAbortController.signal,
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        q: bookingReplacementSearchQuery?.value?.trim() || null,
                        date_from: bookingReplacementSearchDateFrom?.value || null,
                        date_to: bookingReplacementSearchDateTo?.value || null,
                        appointment_status: bookingReplacementSearchStatusFilter?.value || 'all',
                        limit: 50,
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : payload?.message;
                    throw new Error(firstError || 'Recherche impossible.');
                }

                renderBookingReplacementSearchResults(payload.appointments || []);
                setBookingReplacementSearchStatus(`${payload.count || 0} RDV trouvé(s).`, 'success');
            } catch (error) {
                if (error.name !== 'AbortError') {
                    setBookingReplacementSearchStatus(error.message || 'Recherche impossible.', 'error');
                }
            } finally {
                bookingReplacementSearchSubmit.disabled = false;
                bookingReplacementSearchSubmit.textContent = 'Rechercher';
            }
        };

        const startReplacementWorkflow = async (appointmentId) => {
            if (!appointmentId) return false;

            return analyzeAppointment(
                { replace_appointment_id: Number(appointmentId) },
                'RDV à replacer'
            );
        };

        const showFeedback = (message, type = 'info') => {
            bookingFeedback.textContent = message;
            bookingFeedback.classList.remove('hidden');
            bookingFeedback.style.borderColor = type === 'error' ? '#fecdd3' : 'var(--gc-border)';
            bookingFeedback.style.background = type === 'error' ? '#fff1f2' : 'var(--gc-accent-soft)';
            bookingFeedback.style.color = type === 'error' ? '#be123c' : 'var(--gc-text)';
        };

        const clearFeedback = () => {
            bookingFeedback.textContent = '';
            bookingFeedback.classList.add('hidden');
        };

        const setBookingCrmRefreshStatus = (message = '', type = 'info') => {
            if (!bookingCrmRefreshStatus) return;

            bookingCrmRefreshStatus.textContent = message;
            bookingCrmRefreshStatus.classList.toggle('hidden', message === '');
            bookingCrmRefreshStatus.style.color = type === 'error' ? '#be123c' : 'var(--gc-text-soft)';
        };

        const renderBookingCrmCard = (appointment) => {
            const customerName = `${appointment.last_name || ''} ${appointment.first_name || ''}`.trim();
            const companyName = (appointment.company_name || '').trim();
            const serviceDisplayType = window.TechCalendarLabels.cofrac(appointment.service?.type || appointment.service_type || '').trim();
            const serviceDisplayName = (appointment.service?.name || appointment.service_display_name || appointment.service_name || '').trim();
            const serviceLabel = [serviceDisplayType, serviceDisplayName].filter(Boolean).join(' - ');
            const postalCode = String(appointment.postal_code ?? '').trim();
            const locationBadgeLabel = postalCode ? `CP ${postalCode}` : (appointment.department_code ? `Dép. ${appointment.department_code}` : 'CP non renseigné');
            const createdAtLabel = formatShortDateTime(appointment.created_at || appointment.external_payload?.created_at || appointment.fetched_at);
            const searchHaystack = `${customerName} ${companyName} ${serviceDisplayType} ${serviceDisplayName}`.trim().toLowerCase();
            const hasCoordinates = appointment.latitude != null && appointment.longitude != null
                && Number.isFinite(Number(appointment.latitude)) && Number.isFinite(Number(appointment.longitude));
            const serviceBadge = serviceLabel
                ? `<span title="${escapeHtml(serviceLabel)}">${serviceDisplayType ? `<span class="gc-booking-request-service-type">${escapeHtml(serviceDisplayType)}</span>` : ''}${serviceDisplayName ? `<span class="gc-booking-request-service-name">${escapeHtml(serviceDisplayName)}</span>` : ''}</span>`
                : '<span class="gc-booking-request-service-name text-rose-700" title="Service non renseigné">Service non renseigné</span>';
            const gpsBadge = hasCoordinates || !bookingConnectorsEnabled
                ? ''
                : '<span class="gc-booking-request-gps" title="GPS à recalculer">GPS à recalculer</span>';
            const replacementLink = appointment.replace_appointment_id
                ? `<a class="crm-appointment-replace-link gc-booking-request-action gc-booking-request-action-warning" href="${escapeHtml(bookingReplacementPageUrl)}?replace_appointment_id=${encodeURIComponent(appointment.replace_appointment_id)}" aria-label="Replacer le RDV ou modifier l’horaire" title="Replacer le RDV ou modifier l’horaire · RDV actuel : ${escapeHtml(formatShortDateTime(appointment.existing_appointment_at))}">Replacer / horaire</a>`
                : '<span class="gc-booking-request-action gc-booking-request-action-primary" aria-hidden="true">Placer le RDV</span>';
            const dossierUrl = appointment.dossier_summary?.dossier_url;
            const detailLabel = dossierUrl ? 'Voir le dossier' : 'Voir le détail du RDV';
            const detailTag = dossierUrl ? 'a' : 'button';
            const detailClass = dossierUrl ? 'crm-appointment-dossier-link' : 'crm-appointment-detail-button';
            const detailAttributes = dossierUrl
                ? `href="${escapeHtml(dossierUrl)}"`
                : `type="button" data-crm-detail-id="${escapeHtml(appointment.id)}"`;

            return `
                <div
                    role="button"
                    tabindex="0"
                    class="crm-appointment-card gc-booking-request-row"
                    data-crm-id="${escapeHtml(appointment.id)}"
                    data-client="${escapeHtml(searchHaystack)}"
                    data-has-coordinates="${hasCoordinates ? '1' : '0'}"
                >
                    <div class="gc-booking-request-client">
                        <p data-crm-comments-trigger tabindex="0" class="gc-booking-request-name" title="${escapeHtml(customerName)}">${escapeHtml(customerName)}</p>
                        <p class="gc-booking-request-meta">${escapeHtml(companyName || window.TechCalendarLabels.cofrac(appointment.source || ''))}</p>
                        <p class="gc-booking-request-created">Créé le ${escapeHtml(createdAtLabel)}</p>
                    </div>
                    <p class="gc-booking-request-phone text-sm font-bold tabular-nums" style="color:var(--gc-text);" title="${escapeHtml(appointment.phone)}">${escapeHtml(appointment.phone || 'Téléphone non renseigné')}</p>
                    <div class="gc-booking-request-location">
                        <p class="gc-booking-request-address">${escapeHtml(appointment.address)}</p>
                        <span class="gc-booking-request-postal">${escapeHtml(locationBadgeLabel)}</span>
                    </div>
                    <div class="gc-booking-request-service">
                        ${serviceBadge}
                        ${gpsBadge}
                    </div>
                    <div class="gc-booking-request-actions">
                        ${replacementLink}
                        <${detailTag} ${detailAttributes} class="${detailClass} gc-booking-request-action gc-booking-request-action-icon" title="${detailLabel}" aria-label="${detailLabel}">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M2.75 12s3.25-6.25 9.25-6.25S21.25 12 21.25 12 18 18.25 12 18.25 2.75 12 2.75 12Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M12 14.75A2.75 2.75 0 1 0 12 9.25a2.75 2.75 0 0 0 0 5.5Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </${detailTag}>
                    </div>
                </div>
            `;
        };

        const setBookingExternalSourceStatus = (sourceKey, apiStatus) => {
            if (!apiStatus) return;

            const state = apiStatus.state || 'unavailable';
            const style = externalRefreshStatusStyles[state] || externalRefreshStatusStyles.unavailable;
            const button = document.querySelector(`[data-external-refresh-source="${sourceKey}"]`);

            if (!button) return;

            button.dataset.apiState = state;
            button.dataset.apiLabel = apiStatus.label || '';
            button.dataset.apiDetail = apiStatus.detail || '';
            button.dataset.apiProgress = String(apiStatus.progress ?? button.dataset.apiProgress ?? (state === 'syncing' ? 5 : 100));
            button.dataset.apiStage = apiStatus.stage || apiStatus.message || button.dataset.apiDetail || '';
            button.title = button.dataset.apiDetail || button.textContent.trim();
            button.style.setProperty('background', style.background);
            button.style.setProperty('color', style.color);
            button.style.setProperty('border-color', style.borderColor);
            renderExternalRefreshButton(button);
        };

        const renderExternalRefreshButton = (button) => {
            const state = button.dataset.apiState || 'unavailable';
            const progress = clampProgress(button.dataset.apiProgress ?? (state === 'syncing' ? 5 : 100));
            const label = button.dataset.refreshLabel || button.textContent.trim();
            const labelElement = button.querySelector('[data-external-refresh-label]');
            const progressLabel = button.querySelector('[data-external-refresh-progress-label]');
            const progressBar = button.querySelector('[data-external-refresh-progress-bar]');
            const isSyncing = state === 'syncing';

            if (labelElement) {
                labelElement.textContent = isSyncing ? 'Synchronisation Cofrac' : label;
            }

            if (progressLabel) {
                progressLabel.textContent = `${progress}%`;
                progressLabel.classList.toggle('hidden', !isSyncing);
            }

            if (progressBar) {
                progressBar.style.width = `${progress}%`;
                progressBar.classList.toggle('hidden', !isSyncing);
            }
        };

        const bookingExternalStatusMessage = (apiStatus) => {
            if (!apiStatus) return '';

            const progress = clampProgress(apiStatus.progress ?? (apiStatus.state === 'syncing' ? 5 : 100));
            const pieces = [];

            if (apiStatus.state === 'syncing') {
                pieces.push(`${progress}%`);
            }

            pieces.push(apiStatus.stage || apiStatus.detail || apiStatus.label || 'Statut Cofrac inconnu.');

            if (Number.isFinite(Number(apiStatus.count))) {
                const totalCount = Number(apiStatus.count);
                const displayedCount = Number.isFinite(Number(apiStatus.displayed_count))
                    ? Number(apiStatus.displayed_count)
                    : totalCount;

                pieces.push(displayedCount < totalCount
                    ? `${displayedCount}/${totalCount} RDV à placer affichés`
                    : `${totalCount} RDV à placer en local`);
            }

            if (Number(apiStatus.missing_coordinates_count || 0) > 0) {
                pieces.push(`${Number(apiStatus.missing_coordinates_count)} à regéocoder`);
            }

            return pieces.join(' · ');
        };

        const renderBookingCrmAppointments = (appointments, apiStatus = null, options = {}) => {
            if (!bookingCrmGrid) return;

            const preserveUi = Boolean(options.preserveUi);
            const previousSearch = bookingCrmSearch.value;
            const previousPage = bookingCrmPage;

            const previousCount = bookingCrmAppointments.length;
            bookingCrmAppointments = Array.isArray(appointments) ? appointments : [];
            bookingCrmGrid.innerHTML = bookingCrmAppointments.map(renderBookingCrmCard).join('');
            bookingCrmCards = Array.from(bookingCrmGrid.querySelectorAll('.crm-appointment-card'));
            window.TechCalendarBookingCompanies.renderOptions(bookingCrmCompany, bookingCrmAppointments);
            setBookingExternalSourceStatus('coffrac', apiStatus);
            bookingCrmSearch.value = preserveUi ? previousSearch : '';
            bookingCrmPage = preserveUi ? previousPage : 1;
            bindBookingCrmCards();
            filterBookingCrmCards();
            updateNativeBookingCount(!options.skipCountRefresh && previousCount !== bookingCrmAppointments.length);
        };

        const updateNativeBookingCount = (changed = false) => {
            if (bookingConnectorsEnabled || bookingIsReplacementMode) return;

            const count = new Set(bookingCrmAppointments.map(row => row.dossier_id)).size;
            const summary = document.getElementById('booking-pending-summary');
            if (summary) summary.textContent = `${count} dossier(s) · ${bookingCrmAppointments.length} prestation(s)`;
            if (changed) document.dispatchEvent(new CustomEvent('techcalendar:booking-pending-changed'));
        };

        let nativeBookingQueueRefresh = null;
        const refreshNativeBookingQueue = async () => {
            if (bookingConnectorsEnabled || bookingIsReplacementMode || document.visibilityState === 'hidden') return;

            nativeBookingQueueRefresh?.abort();
            const controller = new AbortController();
            nativeBookingQueueRefresh = controller;
            try {
                const response = await fetch(bookingCrmIndexUrl, {
                    headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal,
                });
                if (!response.ok) return;
                const payload = await response.json();
                if (nativeBookingQueueRefresh === controller && Array.isArray(payload.appointments)) {
                    renderBookingCrmAppointments(payload.appointments, null, { preserveUi: true });
                }
            } catch {
                // Keep the current list and selection when the connection is unavailable.
            }
        };

        const refreshBookingCrmAppointments = async () => {
            if (!bookingCrmRefreshButton || bookingCrmRefreshButton.disabled) return;

            bookingCrmRefreshButton.disabled = true;
            setBookingExternalSourceStatus('coffrac', {
                state: 'syncing',
                label: 'Synchronisation Cofrac en cours',
                detail: 'Synchronisation Cofrac lancée...',
                progress: 3,
                stage: 'Synchronisation Cofrac lancée...',
            });
            setBookingCrmRefreshStatus('Lancement de la synchronisation Cofrac...');
            startExternalSyncPolling();

            try {
                const response = await fetch(bookingCrmRefreshUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || 'Actualisation Cofrac impossible.');
                }

                if (!payload.sync_queued || (payload.appointments || []).length > 0) {
                    renderBookingCrmAppointments(payload.appointments || [], payload.coffrac_api_status || null, { preserveUi: true });
                } else {
                    setBookingExternalSourceStatus('coffrac', payload.coffrac_api_status || null);
                }
                setBookingCrmRefreshStatus(bookingExternalStatusMessage(payload.coffrac_api_status) || payload.message || `${(payload.appointments || []).length} RDV Cofrac disponibles en local.`);
            } catch (error) {
                setBookingCrmRefreshStatus(error.message || 'Actualisation Cofrac impossible.', 'error');
            } finally {
                bookingCrmRefreshButton.disabled = false;
            }
        };

        const loadBookingCrmAppointmentsFromLocal = async (options = {}) => {
            const response = await fetch(bookingCrmIndexUrl, {
                method: 'GET',
                headers: {
                    Accept: 'application/json',
                },
            });
            const payload = await response.json();

            if (!response.ok) {
                throw new Error(payload.message || 'Rechargement des RDV Cofrac impossible.');
            }

            renderBookingCrmAppointments(payload.appointments || [], payload.coffrac_api_status || null, {
                preserveUi: Boolean(options.preserveUi),
            });

            if (!options.quiet) {
                setBookingCrmRefreshStatus(bookingExternalStatusMessage(payload.coffrac_api_status) || 'RDV Cofrac rechargés depuis la base locale.');
            }

            return payload;
        };

        const stopExternalSyncPolling = () => {
            window.clearInterval(externalSyncPollingTimer);
            externalSyncPollingTimer = null;
            externalSyncPollStartedAt = null;
        };

        const startExternalSyncPolling = () => {
            if (!bookingConnectorsEnabled) return;

            stopExternalSyncPolling();
            externalSyncPollStartedAt = Date.now();

            externalSyncPollingTimer = window.setInterval(async () => {
                try {
                    const payload = await loadBookingCrmAppointmentsFromLocal({ preserveUi: true, quiet: true });
                    const status = payload.coffrac_api_status || {};

                    setBookingCrmRefreshStatus(bookingExternalStatusMessage(status));

                    if (status.state !== 'syncing') {
                        stopExternalSyncPolling();
                        return;
                    }

                    if (clampProgress(status.progress || 0) <= 3 && externalSyncPollStartedAt && Date.now() - externalSyncPollStartedAt > 30000) {
                        setBookingCrmRefreshStatus('La synchronisation est toujours en attente de démarrage. Vérifie que le worker de queue tourne bien.', 'error');
                    }
                } catch (error) {
                    setBookingCrmRefreshStatus(error.message || 'Impossible de relire le statut Cofrac.', 'error');
                }
            }, 2500);
        };

        const scheduleBookingCrmLocalRefresh = () => {
            window.clearTimeout(externalSyncLocalRefreshTimer);
            externalSyncLocalRefreshTimer = window.setTimeout(async () => {
                try {
                    await loadBookingCrmAppointmentsFromLocal();
                } catch (error) {
                    setBookingCrmRefreshStatus(error.message || 'Rechargement des RDV Cofrac impossible.', 'error');
                }
            }, 500);
        };

        const handleExternalApiSyncProgress = (payload) => {
            if (!bookingConnectorsEnabled || !payload || payload.source !== 'coffrac') return;

            const state = payload.state === 'available'
                ? 'available'
                : (payload.state === 'syncing' ? 'syncing' : 'unavailable');
            const label = state === 'available'
                ? 'API Cofrac disponible'
                : (state === 'syncing' ? 'Synchronisation Cofrac en cours' : 'API Cofrac indisponible');

            setBookingExternalSourceStatus('coffrac', {
                state,
                label,
                detail: payload.message || payload.stage || label,
                progress: payload.progress ?? (state === 'syncing' ? 5 : 100),
                stage: payload.stage || payload.message || label,
            });
            setBookingCrmRefreshStatus(payload.stage || payload.message || label, state === 'unavailable' ? 'error' : 'info');

            if (state !== 'syncing') {
                stopExternalSyncPolling();
                scheduleBookingCrmLocalRefresh();
            } else if (!externalSyncPollingTimer) {
                startExternalSyncPolling();
            }
        };

        const subscribeToExternalApiSync = () => {
            if (!bookingConnectorsEnabled) return;

            bookingExternalRefreshButtons.forEach((button) => renderExternalRefreshButton(button));

            if (!window.TechCalendarReverb?.subscribePrivate) {
                return;
            }

            externalSyncSubscription?.unsubscribe?.();
            externalSyncSubscription = window.TechCalendarReverb.subscribePrivate(
                'external-api-sync.coffrac',
                'external-api-sync.progressed',
                handleExternalApiSyncProgress,
                {
                    onError: () => {
                        if (bookingCrmRefreshButton?.dataset.apiState === 'syncing') {
                            setBookingCrmRefreshStatus('Reverb indisponible, le statut se mettra à jour au prochain rechargement.', 'error');
                        }
                    },
                },
            );
        };

        const renderBookingCrmPagination = (visibleCount) => {
            if (!bookingCrmPagination) return;

            const totalPages = Math.max(1, Math.ceil(visibleCount / bookingCrmPageSize));

            if (bookingSourceMode !== 'crm' || totalPages <= 1) {
                bookingCrmPagination.innerHTML = '';
                bookingCrmPagination.classList.add('hidden');
                return;
            }

            bookingCrmPagination.classList.remove('hidden');
            const first = (bookingCrmPage - 1) * bookingCrmPageSize + 1;
            const last = Math.min(bookingCrmPage * bookingCrmPageSize, visibleCount);
            const summary = bookingPaginationLabels.results.replace(':first', first).replace(':last', last).replace(':total', visibleCount);
            const position = bookingPaginationLabels.page.replace(':current', bookingCrmPage).replace(':last', totalPages);
            bookingCrmPagination.innerHTML = `
                <p class="gc-pagination-summary" role="status">${escapeHtml(summary)}</p>
                <div class="gc-pagination-controls">
                    <button type="button" class="gc-pagination-button gc-pagination-step" aria-label="${escapeHtml(bookingPaginationLabels.previous)}" title="${escapeHtml(bookingPaginationLabels.previous)}" data-crm-page-action="prev" ${bookingCrmPage <= 1 ? 'disabled' : ''}>
                        <svg class="gc-pagination-icon" width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true" focusable="false"><path d="m12 5-5 5 5 5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                        <span>${escapeHtml(bookingPaginationLabels.previous)}</span>
                    </button>
                    <span class="gc-pagination-position">${escapeHtml(position)}</span>
                    <button type="button" class="gc-pagination-button gc-pagination-step" aria-label="${escapeHtml(bookingPaginationLabels.next)}" title="${escapeHtml(bookingPaginationLabels.next)}" data-crm-page-action="next" ${bookingCrmPage >= totalPages ? 'disabled' : ''}>
                        <span>${escapeHtml(bookingPaginationLabels.next)}</span>
                        <svg class="gc-pagination-icon" width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true" focusable="false"><path d="m8 5 5 5-5 5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    </button>
                </div>
            `;

            bookingCrmPagination.querySelectorAll('[data-crm-page-action]').forEach((button) => {
                button.addEventListener('click', () => {
                    const direction = button.dataset.crmPageAction === 'next' ? 1 : -1;
                    bookingCrmPage = Math.min(totalPages, Math.max(1, bookingCrmPage + direction));
                    filterBookingCrmCards();
                });
            });
        };

        const filterBookingCrmCards = () => {
            const matchingRows = window.TechCalendarBookingCompanies.filter(bookingCrmAppointments, {
                query: bookingCrmSearch.value, company: bookingCrmCompany.value, sort: bookingCrmSort.value,
            });
            const cards = new Map(bookingCrmCards.map(card => [String(card.dataset.crmId), card]));
            const matchingCards = matchingRows.map(row => cards.get(String(row.id))).filter(Boolean);
            matchingCards.forEach(card => bookingCrmGrid.append(card));
            const totalPages = Math.max(1, Math.ceil(matchingCards.length / bookingCrmPageSize));

            bookingCrmPage = Math.min(bookingCrmPage, totalPages);
            const pageStart = (bookingCrmPage - 1) * bookingCrmPageSize;
            const pageCards = new Set(matchingCards.slice(pageStart, pageStart + bookingCrmPageSize));

            bookingCrmCards.forEach((card) => {
                const isVisible = bookingSourceMode === 'crm' && pageCards.has(card);
                card.classList.toggle('hidden', !isVisible);
            });

            bookingCrmEmpty.classList.toggle('hidden', bookingSourceMode !== 'crm' || matchingCards.length > 0);
            bookingFilterSummary.textContent = `${matchingCards.length} prestation(s) affichée(s) sur ${bookingCrmAppointments.length}`;
            renderBookingCrmPagination(matchingCards.length);
        };

        const storedBookingSourceMode = () => {
            try {
                const mode = window.localStorage?.getItem(bookingSourceModeStorageKey);

                return bookingSourceTabs.some((tab) => tab.dataset.bookingSource === mode) ? mode : 'crm';
            } catch (error) {
                return 'crm';
            }
        };

        const persistBookingSourceMode = (mode) => {
            try {
                window.localStorage?.setItem(bookingSourceModeStorageKey, mode);
            } catch (error) {
                // Stockage indisponible : on garde le comportement courant sans bloquer la page.
            }
        };

        const setBookingSourceMode = (mode, { persist = true } = {}) => {
            bookingSourceMode = bookingSourceTabs.some((tab) => tab.dataset.bookingSource === mode) ? mode : 'crm';
            const isCrmMode = bookingSourceMode === 'crm';

            if (persist) {
                persistBookingSourceMode(bookingSourceMode);
            }

            for (const [source, panel] of [['crm', bookingCrmSource], ['lot', bookingLotSource], ['mymar', bookingMymarSource]]) {
                if (!panel) continue;
                panel.hidden = bookingSourceMode !== source;
                panel.classList.toggle('hidden', panel.hidden);
            }
            if (bookingMymarSource?.dispatchEvent) {
                bookingMymarSource.dispatchEvent(new Event(bookingSourceMode === 'mymar' ? 'cofrac:mymar:activate' : 'cofrac:mymar:deactivate'));
            }
            bookingCrmSearchWrap?.classList.toggle('hidden', !isCrmMode);
            bookingPendingSummary?.classList.toggle('hidden', !isCrmMode);
            bookingExternalRefreshButtons.forEach((button) => button.classList.toggle('hidden', !isCrmMode));
            bookingCrmRefreshStatus?.classList.toggle('hidden', !isCrmMode || bookingCrmRefreshStatus.textContent === '');
            bookingCrmEmpty?.classList.add('hidden');
            bookingSourceTabs.forEach((tab) => {
                const selected = tab.dataset.bookingSource === bookingSourceMode;
                tab.setAttribute('aria-selected', String(selected));
                tab.tabIndex = selected ? 0 : -1;
                tab.style.setProperty('background', selected ? 'var(--gc-primary)' : 'transparent');
                tab.style.setProperty('color', selected ? '#fff' : 'var(--gc-text)');
            });
            if (bookingSourceDescription) {
                bookingSourceDescription.textContent = isCrmMode ? bookingSourceDescription.dataset.crmDescription
                    : bookingSourceMode === 'lot' ? 'Dossiers à planifier depuis les lots.' : 'Rendez-vous gérés dans MYMAR, sans reprise du CRM.';
            }

            if (!isCrmMode) {
                bookingCrmPagination?.classList.add('hidden');
                bookingCrmCards.forEach((card) => card.classList.add('hidden'));
                return;
            }

            bookingCrmPage = 1;
            filterBookingCrmCards();
        };

        const clampProgress = (value) => Math.max(0, Math.min(100, Math.round(Number(value || 0))));

        const setProgressBar = (bar, label, progress) => {
            const safeProgress = clampProgress(progress);

            if (bar) bar.style.width = `${safeProgress}%`;
            if (label) label.textContent = `${safeProgress}%`;

            return safeProgress;
        };

        const nextSoftProgress = (progress, cap = 92) => {
            if (progress >= cap) return progress;

            const step = progress < 45 ? 4 : (progress < 75 ? 2 : 0.7);

            return Math.min(cap, progress + step);
        };

        const finishProgress = (setProgress, stopTimer, hide, message = null) => new Promise((resolve) => {
            stopTimer();
            let current = setProgress(null, message);
            const timer = window.setInterval(() => {
                current = setProgress(Math.min(100, current + (current < 85 ? 8 : 16)), message);

                if (current >= 100) {
                    window.clearInterval(timer);
                    window.setTimeout(() => {
                        hide();
                        resolve();
                    }, 160);
                }
            }, 70);
        });

        const stopBookingAnalysisLoader = () => {
            if (bookingAnalysisProgressTimer) {
                window.clearInterval(bookingAnalysisProgressTimer);
                bookingAnalysisProgressTimer = null;
            }
        };

        const setBookingAnalysisProgress = (progress = null, detail = null) => {
            if (progress !== null) {
                bookingAnalysisProgress = setProgressBar(bookingAnalysisLoaderBar, bookingAnalysisLoaderLabel, progress);
            }

            if (detail) {
                bookingAnalysisLoaderDetail.textContent = detail;
            }

            return bookingAnalysisProgress;
        };

        const startBookingAnalysisLoader = (sourceLabel) => {
            stopBookingAnalysisLoader();
            bookingAnalysisProgress = 8;
            bookingAnalysisLoaderTitle.textContent = `Analyse ${sourceLabel.toLowerCase()}`;
            bookingAnalysisLoaderDetail.textContent = 'Lecture des données du rendez-vous...';
            setProgressBar(bookingAnalysisLoaderBar, bookingAnalysisLoaderLabel, bookingAnalysisProgress);
            bookingAnalysisLoader.classList.remove('hidden');

            const stages = [
                'Vérification du département et de la prestation...',
                'Recherche des techniciens éligibles...',
                'Calcul des trajets et contraintes horaires...',
                'Préparation de la carte et du calendrier...',
            ];

            bookingAnalysisProgressTimer = window.setInterval(() => {
                bookingAnalysisProgress = nextSoftProgress(bookingAnalysisProgress, 91);
                setProgressBar(bookingAnalysisLoaderBar, bookingAnalysisLoaderLabel, bookingAnalysisProgress);
                bookingAnalysisLoaderDetail.textContent = stages[Math.min(stages.length - 1, Math.floor(bookingAnalysisProgress / 25))];
            }, 360);
        };

        const finishBookingAnalysisLoader = (message = 'Analyse terminée.', generation = bookingAnalysisGeneration) => finishProgress(
            (progress, detail) => generation === bookingAnalysisGeneration ? setBookingAnalysisProgress(progress, detail) : 100,
            () => { if (generation === bookingAnalysisGeneration) stopBookingAnalysisLoader(); },
            () => { if (generation === bookingAnalysisGeneration) bookingAnalysisLoader.classList.add('hidden'); },
            message,
        );

        const scrollToBookingResults = () => {
            if (!bookingResultsAnchor) return;

            bookingResultsAnchor.scrollIntoView({
                behavior: 'smooth',
                block: 'start',
            });

            window.setTimeout(() => {
                bookingMap?.resize?.();
                bookingCalendar?.updateSize?.();
            }, 360);
        };

        const stopBookingCalendarLoader = () => {
            if (bookingCalendarProgressTimer) {
                window.clearInterval(bookingCalendarProgressTimer);
                bookingCalendarProgressTimer = null;
            }
        };

        const setBookingCalendarProgress = (progress = null, detail = null) => {
            if (progress !== null) {
                bookingCalendarProgress = setProgressBar(bookingCalendarLoaderBar, bookingCalendarLoaderLabel, progress);
            }

            if (detail) {
                bookingCalendarLoaderDetail.textContent = detail;
            }

            return bookingCalendarProgress;
        };

        const showCalendarLoader = () => {
            stopBookingCalendarLoader();
            bookingCalendarProgress = 12;
            bookingCalendarLoader?.classList.remove('hidden');
            setBookingCalendarProgress(bookingCalendarProgress, 'Calcul des propositions pour la semaine affichée...');
            bookingCalendarProgressTimer = window.setInterval(() => {
                bookingCalendarProgress = nextSoftProgress(bookingCalendarProgress, 90);
                setBookingCalendarProgress(bookingCalendarProgress, bookingCalendarProgress < 70
                    ? 'Vérification des disponibilités des techniciens...'
                    : 'Assemblage des propositions dans le calendrier...');
            }, 300);
        };

        const hideCalendarLoader = (immediate = false) => {
            if (immediate) {
                stopBookingCalendarLoader();
                bookingCalendarLoader?.classList.add('hidden');
                return;
            }

            void finishProgress(
                setBookingCalendarProgress,
                stopBookingCalendarLoader,
                () => bookingCalendarLoader?.classList.add('hidden'),
                'Calendrier prêt.',
            );
        };

        const setManualStatus = (message, type = 'info') => {
            manualBookingStatus.textContent = message;
            manualBookingStatus.style.color = type === 'error' ? '#be123c' : '#0f766e';
            manualBookingStatus.classList.remove('hidden');
        };

        const clearManualStatus = () => {
            manualBookingStatus.textContent = '';
            manualBookingStatus.classList.add('hidden');
        };

        const extractDepartmentCode = (feature) => {
            const contexts = Array.isArray(feature?.context) ? feature.context : [];
            const postcodeContext = contexts.find((context) => String(context.id || '').startsWith('postcode'));
            const postcode = postcodeContext?.text || feature?.properties?.postcode || feature?.place_name?.match(/\b\d{5}\b/)?.[0] || '';

            if (!postcode) return '';

            return String(postcode).slice(0, 3).startsWith('97')
                ? String(postcode).slice(0, 3)
                : String(postcode).slice(0, 2).toUpperCase();
        };

        const initManualAddressAutocomplete = () => {
            const addressInput = document.getElementById('manual_address');
            const departmentCodeInput = document.getElementById('manual_department_code');
            const latInput = document.getElementById('manual_latitude');
            const lngInput = document.getElementById('manual_longitude');

            mapboxDebug('init manual address autocomplete', {
                address_input_found: Boolean(addressInput),
                department_input_found: Boolean(departmentCodeInput),
                lat_input_found: Boolean(latInput),
                lng_input_found: Boolean(lngInput),
            });

            if (!addressInput || !departmentCodeInput || !latInput || !lngInput) return;

            let list = addressInput.parentElement.querySelector('.gc-mapbox-suggestions');
            if (!list) {
                list = document.createElement('div');
                list.className = 'gc-mapbox-suggestions hidden';
                addressInput.parentElement.appendChild(list);
            }

            if (!bookingMapboxToken) {
                mapboxDebug('manual autocomplete blocked: token missing');
                addressInput.addEventListener('focus', () => setManualStatus('Token Mapbox absent: impossible de récupérer les coordonnées automatiquement.', 'error'));
                return;
            }

            if (addressInput.dataset.mapboxBound === '1') {
                mapboxDebug('manual autocomplete already bound');
                return;
            }
            addressInput.dataset.mapboxBound = '1';
            mapboxDebug('manual autocomplete bound');

            let debounceTimer;
            addressInput.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                const query = addressInput.value.trim();
                departmentCodeInput.value = '';
                latInput.value = '';
                lngInput.value = '';

                if (query.length < 3) {
                    list.innerHTML = '';
                    list.classList.add('hidden');
                    return;
                }

                debounceTimer = setTimeout(async () => {
                    const url = new URL(`https://api.mapbox.com/geocoding/v5/mapbox.places/${encodeURIComponent(query)}.json`);
                    url.searchParams.set('access_token', bookingMapboxToken);
                    url.searchParams.set('autocomplete', 'true');
                    url.searchParams.set('language', 'fr');
                    url.searchParams.set('country', 'fr');
                    url.searchParams.set('limit', '5');

                    try {
                        mapboxDebug('geocoding request', {
                            query,
                            url: sanitizeMapboxUrl(url),
                        });
                        const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
                        const data = await response.json();
                        const features = Array.isArray(data.features) ? data.features : [];

                        mapboxDebug('geocoding response', {
                            ok: response.ok,
                            status: response.status,
                            status_text: response.statusText,
                            features_count: features.length,
                            mapbox_code: data.code || null,
                            mapbox_message: data.message || null,
                        });

                        if (features.length === 0) {
                            list.innerHTML = '';
                            list.classList.add('hidden');
                            return;
                        }

                        list.innerHTML = features.map((feature) => {
                            const address = escapeHtml(feature.place_name || '');
                            const departmentCode = escapeHtml(extractDepartmentCode(feature));
                            const lng = escapeHtml(feature.center?.[0] ?? '');
                            const lat = escapeHtml(feature.center?.[1] ?? '');

                            return `<button type="button" class="gc-mapbox-item" data-address="${address}" data-department-code="${departmentCode}" data-lng="${lng}" data-lat="${lat}">${address}</button>`;
                        }).join('');
                        list.classList.remove('hidden');

                        list.querySelectorAll('.gc-mapbox-item').forEach((item) => {
                            item.addEventListener('click', () => {
                                addressInput.value = item.dataset.address || '';
                                departmentCodeInput.value = item.dataset.departmentCode || '';
                                lngInput.value = item.dataset.lng || '';
                                latInput.value = item.dataset.lat || '';
                                list.innerHTML = '';
                                list.classList.add('hidden');
                                clearManualStatus();
                            });
                        });
                    } catch (error) {
                        setManualStatus('Erreur Mapbox pendant la recherche adresse.', 'error');
                    }
                }, 280);
            });
        };

        const initBookingMap = () => {
            mapboxDebug('init booking map', {
                container_found: Boolean(document.getElementById('booking-map')),
                existing_map: Boolean(bookingMap),
            });

            if (!bookingMapboxToken || !window.mapboxgl) {
                mapboxDebug('booking map blocked: missing token or mapboxgl');
                showMapboxUnavailable('booking-map', !bookingMapboxToken
                    ? 'Token Mapbox absent côté Laravel.'
                    : 'La librairie Mapbox GL JS n’est pas chargée. Vérifie la CSP script-src/script-src-elem et le chargement du CDN.');
                return null;
            }

            window.mapboxgl.accessToken = bookingMapboxToken;

            if (bookingMap) {
                bookingMap.resize();
                mapboxDebug('booking map reused and resized');
                return bookingMap;
            }

            bookingMap = new window.mapboxgl.Map({
                container: 'booking-map',
                style: 'mapbox://styles/mapbox/light-v11',
                center: [2.4, 46.7],
                zoom: 5,
            });
            bookingMap.on('load', () => mapboxDebug('booking map load event'));
            mapboxDebug('booking map instance created');

            return bookingMap;
        };

        const markerElement = (color, label = '') => {
            const element = document.createElement('div');
            element.className = 'flex h-7 w-7 items-center justify-center rounded-full border-2 border-white text-[10px] font-bold shadow-lg';
            element.style.background = color;
            element.style.color = '#fff';
            element.textContent = label;
            return element;
        };

        const crmAppointmentById = (crmId) => bookingCrmAppointments
            .find((appointment) => String(appointment.id) === String(crmId)) || null;

        const safeExternalDocumentUrl = (url) => {
            const normalizedUrl = String(url || '').trim();

            return /^https?:\/\//i.test(normalizedUrl) ? normalizedUrl : '';
        };

        const crmDetailInfoRow = (label, value) => `
            <div>
                <dt style="color:var(--gc-text-soft);">${escapeHtml(label)}</dt>
                <dd class="font-medium" style="color:var(--gc-text);">${escapeHtml(value || '-')}</dd>
            </div>
        `;

        const setCrmDetailStatus = (message = '', type = 'info') => {
            if (!bookingCrmDetailStatus) return;

            bookingCrmDetailStatus.textContent = message;
            bookingCrmDetailStatus.classList.toggle('hidden', message === '');
            bookingCrmDetailStatus.style.color = type === 'error' ? '#be123c' : '#0f766e';
        };

        const setCrmDetailSaving = (isSaving) => {
            if (!bookingCrmDetailSave) return;

            bookingCrmDetailSave.disabled = isSaving;
            bookingCrmDetailSave.textContent = isSaving ? 'Enregistrement...' : 'Enregistrer';
        };

        const setCrmDetailProblemSaving = (isSaving) => {
            if (!bookingCrmDetailProblem) return;

            bookingCrmDetailProblem.disabled = isSaving;
            bookingCrmDetailProblem.textContent = isSaving ? 'Signalement...' : 'Déclarer le problème RDV';
        };

        const updateCrmDetailCommentButtonVisibility = () => {
            if (!bookingCrmDetailSaveComment || !bookingCrmDetailComment) return;

            const hasChanged = bookingCrmDetailComment.value.trim() !== bookingInitialCrmDetailComment.trim();
            bookingCrmDetailSaveComment.classList.toggle('hidden', !currentCrmDetailAppointmentId || !hasChanged);
        };

        const setCrmDetailCommentSaving = (isSaving) => {
            if (!bookingCrmDetailSaveComment) return;

            bookingCrmDetailSaveComment.disabled = isSaving;
            bookingCrmDetailSaveComment.textContent = isSaving ? 'Enregistrement...' : 'Enregistrer mon commentaire';
        };

        const problemTypeRequiresRecall = (select) => select?.selectedOptions?.[0]?.dataset.requiresRecall === '1';

        const syncProblemRecallFields = (select, wrapper, dateInput, timeInput) => {
            const requiresRecall = problemTypeRequiresRecall(select);

            wrapper?.classList.toggle('hidden', bookingConnectorsEnabled && !requiresRecall);

            if (bookingConnectorsEnabled && !requiresRecall) {
                if (dateInput) dateInput.value = '';
                if (timeInput) timeInput.value = '';
            }
        };

        const resetProblemSection = (section, commentInput, typeSelect, recallWrapper, recallDateInput, recallTimeInput) => {
            if (section) section.open = false;
            const audience = section?.querySelector('[name="audience"]');
            if (audience) audience.value = 'client';
            if (commentInput) commentInput.value = '';
            if (typeSelect) typeSelect.value = '';
            if (recallDateInput) recallDateInput.value = '';
            if (recallTimeInput) recallTimeInput.value = '';

            syncProblemRecallFields(typeSelect, recallWrapper, recallDateInput, recallTimeInput);
        };

        const problemPayloadFromFields = (commentInput, typeSelect, recallDateInput, recallTimeInput) => {
            const comment = commentInput?.value.trim() || '';
            const problemType = typeSelect?.value || '';
            const requiresRecall = problemTypeRequiresRecall(typeSelect);
            const recallDate = recallDateInput?.value || '';
            const recallTime = recallTimeInput?.value || '';

            if (!comment) {
                throw new Error('Un commentaire de problème est obligatoire avant de déclarer un problème RDV.');
            }

            if (!problemType) {
                throw new Error('Le type de problème RDV est obligatoire.');
            }

            if (!bookingConnectorsEnabled && recallTime && !recallDate) {
                throw new Error('Indiquez la date du rappel.');
            }

            if (requiresRecall && (!recallDate || !recallTime)) {
                throw new Error('La date et l’heure de rappel sont obligatoires pour une demande de rappel.');
            }

            return {
                comment,
                problem_type: problemType,
                recall_date: !bookingConnectorsEnabled || requiresRecall ? (recallDate || null) : null,
                recall_time: !bookingConnectorsEnabled || requiresRecall ? (recallTime || null) : null,
                ...(!bookingConnectorsEnabled ? { audience: commentInput?.closest('details')?.querySelector('[name="audience"]')?.value || 'client' } : {}),
            };
        };

        const updateBookingDetailCommentButtonVisibility = () => {
            if (!bookingSaveComment || !bookingDetailComment) return;

            const appointmentId = document.getElementById('booking_detail_appointment_id')?.value || '';
            const crmAppointmentId = document.getElementById('booking_detail_crm_id')?.value || '';
            const canSaveComment = Boolean(appointmentId) || isPendingDossierId(crmAppointmentId);
            const hasChanged = bookingDetailComment.value.trim() !== bookingInitialDetailComment.trim();

            bookingSaveComment.classList.toggle('hidden', !canSaveComment || !hasChanged);
        };

        const setBookingDetailCommentSaving = (isSaving) => {
            if (!bookingSaveComment) return;

            bookingSaveComment.disabled = isSaving;
            bookingSaveComment.textContent = isSaving ? 'Enregistrement...' : 'Enregistrer mon commentaire';
        };

        const fillCrmDetailForm = (appointment) => {
            if (bookingCrmDetailService) {
                bookingCrmDetailService.value = appointment?.service?.id ? String(appointment.service.id) : '';
            }

            if (bookingCrmDetailAddress) {
                bookingCrmDetailAddress.value = appointment?.address || '';
            }

            if (bookingCrmDetailComment) {
                bookingCrmDetailComment.value = appointment?.comment || appointment?.external_payload?.comment || '';
            }

            bookingInitialCrmDetailComment = bookingCrmDetailComment?.value || '';
            setCrmDetailStatus();
            updateCrmDetailCommentButtonVisibility();
        };

        const initCrmDetailAddressAutocomplete = () => {
            if (!bookingCrmDetailAddress) return;

            let list = bookingCrmDetailAddress.parentElement.querySelector('.gc-mapbox-suggestions');
            if (!list) {
                list = document.createElement('div');
                list.className = 'gc-mapbox-suggestions hidden';
                bookingCrmDetailAddress.parentElement.appendChild(list);
            }

            if (bookingCrmDetailAddress.dataset.mapboxBound === '1') return;
            bookingCrmDetailAddress.dataset.mapboxBound = '1';

            if (!bookingMapboxToken) {
                bookingCrmDetailAddress.addEventListener('focus', () => {
                    setCrmDetailStatus('Token Mapbox absent: autocomplétion indisponible.', 'error');
                });
                return;
            }

            let debounceTimer;
            bookingCrmDetailAddress.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                const query = bookingCrmDetailAddress.value.trim();

                if (query.length < 3) {
                    list.innerHTML = '';
                    list.classList.add('hidden');
                    return;
                }

                debounceTimer = setTimeout(async () => {
                    const url = new URL(`https://api.mapbox.com/geocoding/v5/mapbox.places/${encodeURIComponent(query)}.json`);
                    url.searchParams.set('access_token', bookingMapboxToken);
                    url.searchParams.set('autocomplete', 'true');
                    url.searchParams.set('language', 'fr');
                    url.searchParams.set('country', 'fr');
                    url.searchParams.set('types', 'address,postcode,place,locality');
                    url.searchParams.set('limit', '5');

                    try {
                        const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
                        const data = await response.json();
                        const features = Array.isArray(data.features) ? data.features : [];

                        if (!response.ok || features.length === 0) {
                            list.innerHTML = '';
                            list.classList.add('hidden');
                            return;
                        }

                        list.innerHTML = features.map((feature) => {
                            const address = escapeHtml(feature.place_name || '');

                            return `<button type="button" class="gc-mapbox-item" data-address="${address}">${address}</button>`;
                        }).join('');
                        list.classList.remove('hidden');

                        list.querySelectorAll('.gc-mapbox-item').forEach((item) => {
                            item.addEventListener('click', () => {
                                bookingCrmDetailAddress.value = item.dataset.address || '';
                                list.innerHTML = '';
                                list.classList.add('hidden');
                                setCrmDetailStatus('Adresse sélectionnée. Clique sur Enregistrer pour corriger le RDV et relancer le géocodage.', 'success');
                            });
                        });
                    } catch (error) {
                        setCrmDetailStatus('Erreur Mapbox pendant la recherche d’adresse.', 'error');
                    }
                }, 280);
            });

            document.addEventListener('click', (event) => {
                if (!bookingCrmDetailAddress.parentElement.contains(event.target)) {
                    list.classList.add('hidden');
                }
            });
        };

        const formatExternalCommentDate = (value) => {
            if (!value) return '';

            const date = new Date(value);

            if (Number.isNaN(date.getTime())) {
                return String(value);
            }

            return date.toLocaleString('fr-FR', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            });
        };

        const limitTooltipText = (value, maxLength = 220) => {
            const text = String(window.TechCalendarComments?.text(value) ?? value ?? '').replace(/\s+/g, ' ').trim();

            return text.length > maxLength ? `${text.slice(0, maxLength - 1).trim()}…` : text;
        };

        const crmAppointmentCommentItems = (appointment) => {
            if (!appointment) return [];

            const items = [];
            const mainComment = limitTooltipText(appointment.comment || appointment.external_payload?.comment || '');

            if (mainComment) {
                items.push({
                    title: 'Commentaire',
                    meta: 'Note principale',
                    text: mainComment,
                });
            }

            const externalComments = Array.isArray(appointment.comments)
                ? appointment.comments
                : (Array.isArray(appointment.external_payload?.comments) ? appointment.external_payload.comments : []);

            externalComments.forEach((comment) => {
                const text = limitTooltipText(comment?.text || comment?.comment || comment?.body || '');

                if (!text) return;

                const author = comment?.author_name || 'Cofrac';
                const createdAt = formatExternalCommentDate(comment?.created_at);

                items.push({
                    title: author,
                    meta: createdAt,
                    text,
                });
            });

            return items;
        };

        const ensureCrmAppointmentTooltip = () => {
            if (bookingCrmAppointmentTooltip) {
                return bookingCrmAppointmentTooltip;
            }

            bookingCrmAppointmentTooltip = document.createElement('div');
            bookingCrmAppointmentTooltip.id = 'booking-crm-comments-tooltip';
            bookingCrmAppointmentTooltip.setAttribute('role', 'tooltip');
            bookingCrmAppointmentTooltip.style.cssText = [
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
            document.body.appendChild(bookingCrmAppointmentTooltip);

            return bookingCrmAppointmentTooltip;
        };

        const moveCrmAppointmentTooltip = (event) => {
            const tooltip = ensureCrmAppointmentTooltip();
            const safeLeft = Math.min(Math.max(event.clientX, 210), window.innerWidth - 210);
            const safeTop = Math.max(event.clientY, 130);

            tooltip.style.left = `${safeLeft}px`;
            tooltip.style.top = `${safeTop}px`;
        };

        const showCrmAppointmentTooltip = (event, appointment) => {
            const comments = crmAppointmentCommentItems(appointment);

            if (comments.length === 0) {
                hideCrmAppointmentTooltip();
                return;
            }

            const tooltip = ensureCrmAppointmentTooltip();
            const visibleComments = comments.slice(0, 4);
            const remainingCount = comments.length - visibleComments.length;
            const commentsHtml = visibleComments.map((comment, index) => `
                <div style="${index === 0 ? 'margin-top:10px;' : 'margin-top:10px;border-top:1px solid rgba(255,255,255,.18);padding-top:10px;'}">
                    <div style="display:flex;gap:8px;align-items:center;justify-content:space-between;">
                        <p style="font-weight:700;">${escapeHtml(comment.title)}</p>
                        ${comment.meta ? `<p style="color:rgba(255,255,255,.62);font-size:11px;">${escapeHtml(comment.meta)}</p>` : ''}
                    </div>
                    <p style="margin-top:5px;color:rgba(255,255,255,.9);">${escapeHtml(comment.text)}</p>
                </div>
            `).join('');

            tooltip.innerHTML = `
                <div>
                    <p style="font-weight:800;letter-spacing:.02em;">Commentaires du RDV</p>
                    ${commentsHtml}
                    ${remainingCount > 0 ? `<p style="margin-top:10px;color:rgba(255,255,255,.72);">+ ${remainingCount} commentaire(s) dans le détail</p>` : ''}
                </div>
            `;
            tooltip.style.display = 'block';
            moveCrmAppointmentTooltip(event);
        };

        const hideCrmAppointmentTooltip = () => {
            bookingCrmCommentTooltipTarget?.removeAttribute('aria-describedby');
            bookingCrmCommentTooltipTarget = null;
            if (bookingCrmAppointmentTooltip) {
                bookingCrmAppointmentTooltip.style.display = 'none';
            }
        };

        const renderExternalComments = (comments, listId, countId) => {
            const list = document.getElementById(listId);
            const count = document.getElementById(countId);
            const safeComments = Array.isArray(comments) ? comments : [];

            if (!list || !count) return;

            count.textContent = `${safeComments.length} commentaire(s)`;

            if (safeComments.length === 0) {
                list.innerHTML = '<p class="text-sm" style="color:var(--gc-text-soft);">Aucun commentaire enregistré sur ce dossier.</p>';
                return;
            }

            list.innerHTML = safeComments.map((comment) => {
                const authorName = comment.author_name || 'Cofrac';
                const createdAt = formatExternalCommentDate(comment.created_at);
                const text = comment.text || comment.comment || comment.body || '';
                const privateBadge = comment.is_private
                    ? '<span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" style="background:#fee2e2;color:#be123c;">Privé</span>'
                    : '';

                return `
                    <article class="rounded-lg border px-3 py-2" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="mb-1 flex flex-wrap items-center gap-2 text-xs" style="color:var(--gc-text-soft);">
                            <span class="font-semibold" style="color:var(--gc-text);">${escapeHtml(authorName)}</span>
                            ${createdAt ? `<span>${escapeHtml(createdAt)}</span>` : ''}
                            ${privateBadge}
                        </div>
                        <div class="gc-comment-body text-sm" style="color:var(--gc-text);">${window.TechCalendarComments?.html(text) ?? escapeHtml(text)}</div>
                    </article>
                `;
            }).join('');
        };

        @include('planner.partials.report-outcome-script')

        const renderCrmDetailDocuments = (documents) => {
            const list = document.getElementById('booking_crm_detail_documents');
            const count = document.getElementById('booking_crm_detail_documents_count');
            const safeDocuments = Array.isArray(documents) ? documents : [];

            count.textContent = `${safeDocuments.length} document(s)`;

            if (safeDocuments.length === 0) {
                list.innerHTML = '<p class="text-sm" style="color:var(--gc-text-soft);">Aucun document associé à ce RDV.</p>';
                return;
            }

            list.innerHTML = safeDocuments.map((document, index) => {
                const name = document.name || document.title || document.filename || document.original_name || `Document ${index + 1}`;
                const scope = document.scope || document.type || '';
                const url = safeExternalDocumentUrl(document.url || document.download_url || document.href);

                return `
                    <div class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium" style="color:var(--gc-text);">${escapeHtml(name)}</p>
                            ${renderReportOutcome(document.outcome)}
                            ${scope ? `<p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${escapeHtml(scope)}</p>` : ''}
                        </div>
                        ${url
                            ? `<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" class="gc-link shrink-0">Ouvrir</a>`
                            : '<span class="shrink-0 text-xs" style="color:var(--gc-text-soft);">Lien absent</span>'}
                    </div>
                `;
            }).join('');
        };

        const renderBookingDetailDocuments = (documents) => {
            const list = document.getElementById('booking_detail_documents');
            const count = document.getElementById('booking_detail_documents_count');
            const safeDocuments = Array.isArray(documents) ? documents : [];

            if (!list || !count) return;

            count.textContent = `${safeDocuments.length} document(s)`;

            if (safeDocuments.length === 0) {
                list.innerHTML = '<p class="text-sm" style="color:var(--gc-text-soft);">Aucun document associé à ce RDV.</p>';
                return;
            }

            list.innerHTML = safeDocuments.map((document, index) => {
                const name = document.name || document.title || document.filename || document.original_name || `Document ${index + 1}`;
                const scope = document.scope || document.type || '';
                const url = safeExternalDocumentUrl(document.url || document.download_url || document.href);

                return `
                    <div class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium" style="color:var(--gc-text);">${escapeHtml(name)}</p>
                            ${renderReportOutcome(document.outcome)}
                            ${scope ? `<p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${escapeHtml(scope)}</p>` : ''}
                        </div>
                        ${url
                            ? `<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" class="gc-link shrink-0">Ouvrir</a>`
                            : '<span class="shrink-0 text-xs" style="color:var(--gc-text-soft);">Lien absent</span>'}
                    </div>
                `;
            }).join('');
        };

        const setBookingCrmDetailDocumentsStatus = (message = '', type = 'info') => {
            if (!bookingCrmDetailDocumentsStatus) return;

            bookingCrmDetailDocumentsStatus.textContent = message;
            bookingCrmDetailDocumentsStatus.style.color = type === 'error' ? '#9f1239' : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
            bookingCrmDetailDocumentsStatus.classList.toggle('hidden', message === '');
        };

        const setBookingDetailDocumentsStatus = (message = '', type = 'info') => {
            if (!bookingDetailDocumentsStatus) return;

            bookingDetailDocumentsStatus.textContent = message;
            bookingDetailDocumentsStatus.style.color = type === 'error' ? '#9f1239' : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
            bookingDetailDocumentsStatus.classList.toggle('hidden', message === '');
        };

        const setBookingDetailDocumentsRefreshVisible = (event) => {
            if (!bookingDetailRefreshDocuments) return;

            const props = event?.extendedProps || {};
            const isRefreshable = Boolean(event?.id) && !props.is_suggestion && props.external_source === 'coffrac';

            bookingDetailRefreshDocuments.classList.toggle('hidden', !isRefreshable);
            bookingDetailRefreshDocuments.disabled = false;
            bookingDetailRefreshDocuments.textContent = 'Mettre à jour';
            setBookingDetailDocumentsStatus();
        };

        const initCrmDetailMap = () => {
            if (!bookingMapboxToken || !window.mapboxgl) {
                showMapboxUnavailable('booking-crm-detail-map', !bookingMapboxToken
                    ? 'Token Mapbox absent côté Laravel.'
                    : 'La librairie Mapbox GL JS n’est pas chargée.');
                return null;
            }

            window.mapboxgl.accessToken = bookingMapboxToken;

            if (crmDetailMap) {
                crmDetailMap.resize();
                return crmDetailMap;
            }

            crmDetailMap = new window.mapboxgl.Map({
                container: 'booking-crm-detail-map',
                style: 'mapbox://styles/mapbox/light-v11',
                center: [2.4, 46.7],
                zoom: 5,
            });
            crmDetailMap.addControl(new window.mapboxgl.NavigationControl({ showCompass: false }), 'top-right');

            return crmDetailMap;
        };

        const clearCrmDetailMap = () => {
            crmDetailMapMarkers.forEach((marker) => marker.remove());
            crmDetailMapMarkers = [];
        };

        const renderCrmDetailMap = (appointment) => {
            const latitude = appointment?.latitude == null ? NaN : Number(appointment.latitude);
            const longitude = appointment?.longitude == null ? NaN : Number(appointment.longitude);
            const container = document.getElementById('booking-crm-detail-map');

            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                if (container) {
                    container.innerHTML = `
                        <div class="flex h-full items-center justify-center rounded-2xl border border-dashed px-5 text-center" style="border-color:var(--gc-border);background:var(--gc-accent-soft);color:var(--gc-text-soft);">
                            Coordonnées GPS indisponibles pour ce RDV.
                        </div>
                    `;
                }
                return;
            }

            const map = initCrmDetailMap();
            if (!map) return;

            const drawPoint = () => {
                clearCrmDetailMap();

                crmDetailMapMarkers.push(new window.mapboxgl.Marker({ element: markerElement('#31424c', 'R') })
                    .setLngLat([longitude, latitude])
                    .setPopup(new window.mapboxgl.Popup().setHTML(`<strong>RDV</strong><br>${escapeHtml(appointment.address || '')}`))
                    .addTo(map));

                map.flyTo({
                    center: [longitude, latitude],
                    zoom: 13,
                    essential: true,
                });
            };

            if (map.loaded()) {
                drawPoint();
            } else {
                map.once('load', drawPoint);
            }
        };

        const openCrmAppointmentDetail = (crmId) => {
            const appointment = crmAppointmentById(crmId);

            if (!appointment || !bookingCrmDetailModal) {
                showFeedback('Impossible de retrouver ce RDV dans les données locales.', 'error');
                return;
            }

            currentCrmDetailAppointmentId = appointment.id;
            const customerName = `${appointment.last_name || ''} ${appointment.first_name || ''}`.trim() || 'Client';
            const companyName = (appointment.company_name || '').trim();
            const serviceDisplayType = window.TechCalendarLabels.cofrac(appointment.service?.type || appointment.service_type || '').trim();
            const serviceDisplayName = (appointment.service?.name || appointment.service_display_name || appointment.service_name || '').trim();
            const serviceLabel = [serviceDisplayType, serviceDisplayName].filter(Boolean).join(' - ') || 'Prestation non renseignée';
            const addressParts = [
                appointment.address,
                appointment.postal_code || null,
                appointment.city || null,
            ].filter(Boolean);

            document.getElementById('booking_crm_detail_title').textContent = customerName;
            document.getElementById('booking_crm_detail_subtitle').textContent = `${appointment.source || 'Source externe'} · Réf. ${appointment.external_reference || appointment.id || '-'}`;
            document.getElementById('booking_crm_detail_infos').innerHTML = [
                crmDetailInfoRow('Source', appointment.source || '-'),
                crmDetailInfoRow('Référence', appointment.external_reference || appointment.id || '-'),
                crmDetailInfoRow('Créé le', formatShortDateTime(appointment.created_at || appointment.external_payload?.created_at || appointment.fetched_at)),
                crmDetailInfoRow('Client', customerName),
                crmDetailInfoRow('Société', companyName || '-'),
                crmDetailInfoRow('Téléphone', appointment.phone || '-'),
                crmDetailInfoRow('Prestation', serviceLabel),
                crmDetailInfoRow('Département', appointment.department_code || '-'),
                crmDetailInfoRow('Adresse actuelle', addressParts.join(' · ') || '-'),
                crmDetailInfoRow('GPS', appointment.latitude != null && appointment.longitude != null && Number.isFinite(Number(appointment.latitude)) && Number.isFinite(Number(appointment.longitude))
                    ? `${Number(appointment.latitude).toFixed(6)}, ${Number(appointment.longitude).toFixed(6)}`
                    : '-'),
            ].join('');
            fillCrmDetailForm(appointment);
            initCrmDetailAddressAutocomplete();
            resetProblemSection(
                bookingCrmProblemSection,
                bookingCrmProblemComment,
                bookingCrmProblemType,
                bookingCrmProblemRecallFields,
                bookingCrmProblemRecallDate,
                bookingCrmProblemRecallTime,
            );
            renderExternalComments(appointment.comments || appointment.external_payload?.comments || [], 'booking_crm_detail_comments', 'booking_crm_detail_comments_count');
            renderCrmDetailDocuments(appointment.documents || []);
            setBookingCrmDetailDocumentsStatus();

            bookingCrmDetailModal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';

            requestAnimationFrame(() => {
                renderCrmDetailMap(appointment);
                window.setTimeout(() => crmDetailMap?.resize?.(), 160);
            });
        };

        const closeCrmAppointmentDetail = () => {
            bookingCrmDetailModal?.classList.add('hidden');
            currentCrmDetailAppointmentId = null;
            setCrmDetailStatus();
            resetProblemSection(
                bookingCrmProblemSection,
                bookingCrmProblemComment,
                bookingCrmProblemType,
                bookingCrmProblemRecallFields,
                bookingCrmProblemRecallDate,
                bookingCrmProblemRecallTime,
            );
            clearCrmDetailMap();

            if (bookingAppointmentModal?.classList.contains('hidden')) {
                document.body.style.overflow = '';
            }
        };

        const saveCrmAppointmentDetail = async () => {
            if (!currentCrmDetailAppointmentId) return;

            const address = bookingCrmDetailAddress?.value.trim() || '';

            if (address === '') {
                setCrmDetailStatus('Adresse obligatoire pour regéocoder le RDV.', 'error');
                return;
            }

            setCrmDetailSaving(true);
            setCrmDetailStatus('Géocodage Mapbox et sauvegarde en cours...');

            try {
                const response = await fetch(
                    bookingCrmUpdateUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(currentCrmDetailAppointmentId)),
                    {
                        method: 'PATCH',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': bookingCsrfToken,
                        },
                        body: JSON.stringify({
                            service_id: bookingCrmDetailService?.value || null,
                            address,
                            comment: bookingCrmDetailComment?.value || '',
                        }),
                    },
                );
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Impossible de mettre à jour ce RDV.');
                }

                renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);
                openCrmAppointmentDetail(payload.appointment?.id || currentCrmDetailAppointmentId);
                setCrmDetailStatus(payload.message || 'RDV externe mis à jour.');
            } catch (error) {
                setCrmDetailStatus(error.message || 'Impossible de mettre à jour ce RDV.', 'error');
            } finally {
                setCrmDetailSaving(false);
            }
        };

        const saveCrmAppointmentComment = async () => {
            if (!currentCrmDetailAppointmentId || bookingCrmDetailSaveComment?.disabled) return;

            const comment = bookingCrmDetailComment?.value || '';

            setCrmDetailCommentSaving(true);
            setCrmDetailStatus('Enregistrement du commentaire...');

            try {
                const response = await fetch(
                    bookingCrmUpdateUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(currentCrmDetailAppointmentId)),
                    {
                        method: 'PATCH',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': bookingCsrfToken,
                        },
                        body: JSON.stringify({ comment }),
                    },
                );
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Impossible d’enregistrer le commentaire.');
                }

                renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);

                if (currentAppointmentRequest?.id === currentCrmDetailAppointmentId) {
                    currentAppointmentRequest.comment = payload.appointment?.comment || comment;
                }

                bookingInitialCrmDetailComment = payload.appointment?.comment || comment;
                updateCrmDetailCommentButtonVisibility();
                setCrmDetailStatus('Commentaire enregistré.', 'success');
            } catch (error) {
                setCrmDetailStatus(error.message || 'Impossible d’enregistrer le commentaire.', 'error');
            } finally {
                setCrmDetailCommentSaving(false);
            }
        };

        const clearMap = () => {
            bookingMapMarkers.forEach((marker) => marker.remove());
            bookingMapMarkers = [];

            if (!bookingMap) return;
            const style = bookingMap.getStyle();
            if (!style) return;

            [...(style.layers || [])]
                .filter((layer) => layer.id.startsWith('tech-route-'))
                .forEach((layer) => bookingMap.removeLayer(layer.id));

            Object.keys(style.sources || {})
                .filter((source) => source.startsWith('tech-route-'))
                .forEach((source) => bookingMap.removeSource(source));
        };

        const straightRoute = (technician, crmAppointment) => ({
            type: 'Feature',
            geometry: {
                type: 'LineString',
                coordinates: [
                    [Number(technician.longitude), Number(technician.latitude)],
                    [Number(crmAppointment.longitude), Number(crmAppointment.latitude)],
                ],
            },
        });

        const fetchRoute = async (technician, crmAppointment) => {
            if (!bookingMapboxToken) {
                mapboxDebug('route request skipped: token missing, using straight route', {
                    technician_id: technician.id,
                });
                return straightRoute(technician, crmAppointment);
            }

            const url = new URL(`https://api.mapbox.com/directions/v5/mapbox/driving/${technician.longitude},${technician.latitude};${crmAppointment.longitude},${crmAppointment.latitude}`);
            url.searchParams.set('access_token', bookingMapboxToken);
            url.searchParams.set('geometries', 'geojson');
            url.searchParams.set('overview', 'full');

            try {
                mapboxDebug('directions request for technician route', {
                    technician_id: technician.id,
                    technician_name: technician.name,
                    url: sanitizeMapboxUrl(url),
                });
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
                const data = await response.json();
                const route = data.routes?.[0]?.geometry;

                mapboxDebug('directions response for technician route', {
                    technician_id: technician.id,
                    ok: response.ok,
                    status: response.status,
                    status_text: response.statusText,
                    routes_count: Array.isArray(data.routes) ? data.routes.length : 0,
                    has_geometry: Boolean(route),
                    mapbox_code: data.code || null,
                    mapbox_message: data.message || null,
                });

                return route ? { type: 'Feature', geometry: route } : straightRoute(technician, crmAppointment);
            } catch (error) {
                return straightRoute(technician, crmAppointment);
            }
        };

        const fetchRouteBetween = async (origin, destination, signal = undefined) => {
            const fallback = () => {
                const distanceKm = haversineDistanceKm(origin.lat, origin.lng, destination.lat, destination.lng);

                return {
                    feature: {
                        type: 'Feature',
                        geometry: {
                            type: 'LineString',
                            coordinates: [[origin.lng, origin.lat], [destination.lng, destination.lat]],
                        },
                    },
                    distance_km: distanceKm,
                    duration_minutes: Math.max(1, Math.round((distanceKm / 65) * 60)),
                    source: 'estimation interne',
                };
            };

            if (!bookingMapboxToken) {
                mapboxDebug('route between skipped: token missing, using fallback', { origin, destination });
                return fallback();
            }

            const url = new URL(`https://api.mapbox.com/directions/v5/mapbox/driving/${origin.lng},${origin.lat};${destination.lng},${destination.lat}`);
            url.searchParams.set('access_token', bookingMapboxToken);
            url.searchParams.set('geometries', 'geojson');
            url.searchParams.set('overview', 'full');

            try {
                mapboxDebug('directions request between points', {
                    origin,
                    destination,
                    url: sanitizeMapboxUrl(url),
                });
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, signal });
                const data = await response.json();
                const route = data.routes?.[0];

                mapboxDebug('directions response between points', {
                    ok: response.ok,
                    status: response.status,
                    status_text: response.statusText,
                    routes_count: Array.isArray(data.routes) ? data.routes.length : 0,
                    has_geometry: Boolean(route?.geometry),
                    distance_m: route?.distance || null,
                    duration_s: route?.duration || null,
                    mapbox_code: data.code || null,
                    mapbox_message: data.message || null,
                });

                return route?.geometry ? {
                    feature: { type: 'Feature', geometry: route.geometry },
                    distance_km: Number(route.distance || 0) / 1000,
                    duration_minutes: Math.max(1, Math.round(Number(route.duration || 0) / 60)),
                    source: 'Mapbox voiture',
                } : fallback();
            } catch (error) {
                return fallback();
            }
        };

        const haversineDistanceKm = (fromLat, fromLng, toLat, toLng) => {
            const earthRadiusKm = 6371;
            const toRadians = (value) => value * Math.PI / 180;
            const latDelta = toRadians(toLat - fromLat);
            const lngDelta = toRadians(toLng - fromLng);
            const a = Math.sin(latDelta / 2) ** 2
                + Math.cos(toRadians(fromLat)) * Math.cos(toRadians(toLat)) * Math.sin(lngDelta / 2) ** 2;

            return earthRadiusKm * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
        };

        const isFallbackRoute = (source) => source === 'fallback' || source === 'estimation interne';

        const formatRouteDuration = (minutes, source = '') => {
            if (minutes == null || minutes === '' || !Number.isFinite(Number(minutes)) || Number(minutes) < 0) return 'Durée indisponible';
            const safeMinutes = Math.round(Number(minutes));
            const hours = Math.floor(safeMinutes / 60);
            const remainingMinutes = safeMinutes % 60;
            const duration = hours === 0 ? `${remainingMinutes} min`
                : (remainingMinutes > 0 ? `${hours}h${String(remainingMinutes).padStart(2, '0')}` : `${hours}h`);
            return `${isFallbackRoute(source) ? 'Durée estimée : ' : ''}${duration}`;
        };

        const formatRouteDistance = (distanceKm, source = '') => {
            if (distanceKm == null || distanceKm === '' || !Number.isFinite(Number(distanceKm)) || Number(distanceKm) < 0) return 'Distance indisponible';
            const unit = isFallbackRoute(source) ? 'km à vol d’oiseau'
                : (source === 'mapbox' || source === 'Mapbox voiture' ? 'km voiture' : 'km');
            return `${Number(distanceKm).toFixed(1)} ${unit}`;
        };

        const ensureBookingTravelTooltip = () => bookingTravelTooltip ||= window.TechCalendarBookingTravel.create({
            routeBetween: fetchRouteBetween,
            getEvents: () => bookingCalendar?.getEvents() || [],
            getTechnician: (id) => technicianById(id),
        });
        const tooltipForBookingEvent = (event) => event.extendedProps?.is_suggestion
            ? ensureBookingTravelTooltip() : (bookingPlacedTooltip ||= window.TechCalendarAppointmentTooltip.create());
        const hideSuggestionTooltip = () => { bookingTravelTooltip?.hide(); bookingPlacedTooltip?.hide(); };

        const addMinutes = (date, minutes) => new Date(date.getTime() + (Number(minutes || 0) * 60000));

        const requestDurationMinutes = () => Math.max(30, Number(currentAppointmentRequest?.service?.average_duration_minutes || 60));

        const serviceById = (serviceId) => bookingServices.find((service) => String(service.id) === String(serviceId));

        const serviceLabel = (service) => service
            ? `${window.TechCalendarLabels.cofrac(service.type)} - ${service.name}`
            : 'Prestation non renseignée';

        const coffracAliasesForServiceId = (serviceId) => {
            const service = serviceById(serviceId);

            return Array.isArray(service?.coffrac_aliases) ? service.coffrac_aliases : [];
        };

        const lotAliasOptionsForProps = (props = {}) => {
            const aliases = Array.isArray(props.lot_service_aliases) && props.lot_service_aliases.length
                ? props.lot_service_aliases
                : (currentAppointmentRequest?.coffrac_service_aliases || currentAppointmentRequest?.service?.coffrac_aliases || []);

            return Array.isArray(aliases) ? aliases : [];
        };

        const requiresLotAliasSelection = (props) => Boolean(
            props?.is_suggestion
            && props.lot_appointment_id
            && lotAliasOptionsForProps(props).length
        );

        const populateLotAliasSelect = (select, props = {}) => {
            if (!select) return;

            const aliases = lotAliasOptionsForProps(props);
            select.innerHTML = '';

            if (!aliases.length) {
                select.add(new Option('Aucun alias Cofrac disponible', ''));
                select.disabled = true;
                return;
            }

            aliases.forEach((alias) => {
                select.add(new Option(alias.label, alias.id));
            });

            const selectedAliasId = props.lot_service_alias_id
                || currentAppointmentRequest?.coffrac_service_alias_id
                || aliases[0]?.id
                || '';

            select.value = aliases.some((alias) => String(alias.id) === String(selectedAliasId))
                ? String(selectedAliasId)
                : String(aliases[0]?.id || '');
            select.disabled = false;
        };

        const syncLotAliasSelection = () => {
            if (!selectedCalendarEvent) return;

            const aliasSelect = document.getElementById('booking_detail_lot_alias_select');
            const props = selectedCalendarEvent.extendedProps || {};
            const aliases = lotAliasOptionsForProps(props);
            const selectedAlias = aliases.find((alias) => String(alias.id) === String(aliasSelect?.value));

            selectedCalendarEvent.extendedProps = {
                ...props,
                lot_service_alias_id: selectedAlias?.id || null,
                lot_service_alias_label: selectedAlias?.label || null,
            };
        };

        const technicianById = (technicianId) => currentTechnicians.find((technician) => String(technician.id) === String(technicianId));

        const selectedTechnicians = () => currentTechnicians
            .filter((technician) => selectedTechnicianIds.has(String(technician.id)));

        const technicianAbsences = (technician) => Array.isArray(technician?.absences) ? technician.absences : [];

        const technicianIsAbsentAt = (technician, date) => {
            if (!date) return false;

            const checkedAt = new Date(date).getTime();

            return technicianAbsences(technician).some((absence) => {
                const startsAt = absence.starts_at ? new Date(absence.starts_at).getTime() : NaN;
                const endsAt = absence.ends_at ? new Date(absence.ends_at).getTime() : NaN;

                return Number.isFinite(startsAt) && Number.isFinite(endsAt) && startsAt <= checkedAt && endsAt >= checkedAt;
            });
        };

        const selectedAvailableTechnicians = (date) => selectedTechnicians()
            .filter((technician) => !technicianIsAbsentAt(technician, date));

        const absenceBadgesForTechnician = (technician) => technicianAbsences(technician)
            .map((absence) => {
                const label = absence.label || `Abs du ${formatShortDate(absence.starts_at)} au ${formatShortDate(absence.ends_at)}`;
                const reason = absence.reason ? ` · ${absence.reason}` : '';

                return `<span class="rounded-lg px-2 py-1 text-xs font-semibold" style="background:#fee2e2;color:#be123c;">${escapeHtml(label)}${escapeHtml(reason)}</span>`;
            })
            .join('');

        const mergeTechnicianUpdates = (technicians) => {
            (technicians || []).forEach((technician) => {
                const technicianId = String(technician.id);
                const existingIndex = currentTechnicians.findIndex((currentTechnician) => String(currentTechnician.id) === technicianId);

                if (existingIndex >= 0) {
                    currentTechnicians[existingIndex] = {
                        ...currentTechnicians[existingIndex],
                        ...technician,
                    };
                }
            });
        };

        const selectedTechnicianIdsArray = () => selectedTechnicians()
            .map((technician) => Number(technician.id))
            .filter((id) => Number.isFinite(id));

        const visibleCalendarItems = (items) => (items || [])
            .filter((item) => selectedTechnicianIds.has(String(item.extendedProps?.technician_id || '')));

        const parseCalendarDate = (value) => {
            return window.TechCalendarDateTime.parseAppointmentDate(value);
        };

        const calendarTimeLabel = (value) => {
            const date = parseCalendarDate(value);

            if (!date) return '-';

            return window.TechCalendarDateTime.formatAppointmentDateTime(date, {
                hour: '2-digit',
                minute: '2-digit',
            });
        };

        const travelBadgesForSuggestion = (suggestion) => {
            const props = suggestion.extendedProps || {};
            const suggestionTime = calendarTimeLabel(suggestion.start);
            const badges = [];

            if (props.has_previous_appointment && Number(props.travel_to_minutes || 0) > 0) {
                badges.push({
                    key: `${suggestion.id}-previous`,
                    kind: 'before',
                    label: `← ${formatRouteDuration(props.travel_to_minutes, props.route_source)}`,
                    title: `RDV précédent → proposition de ${suggestionTime} · ${formatRouteDistance(props.travel_to_distance_km, props.route_source)} · ${formatRouteDuration(props.travel_to_minutes, props.route_source)}`,
                });
            }

            if (props.has_next_appointment && Number(props.travel_after_minutes || 0) > 0) {
                badges.push({
                    key: `${suggestion.id}-next`,
                    kind: 'after',
                    label: `${formatRouteDuration(props.travel_after_minutes, props.route_source)} →`,
                    title: `Proposition de ${suggestionTime} → RDV suivant · ${formatRouteDistance(props.travel_after_distance_km, props.route_source)} · ${formatRouteDuration(props.travel_after_minutes, props.route_source)}`,
                });
            }

            return badges;
        };

        const refreshTechnicianColors = () => {
            const existingColors = currentTechnicianColors;

            currentTechnicianColors = Object.fromEntries(
                currentTechnicians.map((technician, index) => {
                    const technicianId = String(technician.id);

                    return [technicianId, existingColors[technicianId] || routeColors[index % routeColors.length]];
                })
            );
        };

        const technicianColor = (technicianId) => {
            const normalizedTechnicianId = String(technicianId);
            const technicianIndex = currentTechnicians.findIndex((technician) => String(technician.id) === normalizedTechnicianId);

            return currentTechnicianColors[normalizedTechnicianId]
                || routeColors[Math.max(0, technicianIndex) % routeColors.length]
                || '#31424c';
        };

        const technicianOrdinal = (technicianId) => {
            const technicianIndex = currentTechnicians.findIndex((technician) => String(technician.id) === String(technicianId));

            return technicianIndex >= 0 ? technicianIndex + 1 : null;
        };

        const updateTechnicianSelectionCount = () => {
            if (!technicianSelectionCount) return;

            technicianSelectionCount.textContent = `${selectedTechnicianIds.size}/${currentTechnicians.length} technicien(s) affiche(s)`;
            technicianSelectAllButton?.classList.toggle('hidden', currentTechnicians.length === selectedTechnicianIds.size);
        };

        const upsertTechnician = (technician) => {
            const technicianId = String(technician.id);
            const existingIndex = currentTechnicians.findIndex((currentTechnician) => String(currentTechnician.id) === technicianId);

            if (existingIndex >= 0) {
                currentTechnicians[existingIndex] = {
                    ...currentTechnicians[existingIndex],
                    ...technician,
                };
            } else {
                currentTechnicians.push(technician);
            }

            selectedTechnicianIds.add(technicianId);
        };

        const sameLocalDay = (leftDate, rightDate) => leftDate?.toDateString?.() === rightDate?.toDateString?.();

        const previousAppointmentForTechnician = (technicianId, startsAt) => {
            if (!bookingCalendar) return null;

            return bookingCalendar.getEvents()
                .filter((event) => {
                    const props = event.extendedProps || {};

                    return String(props.technician_id || '') === String(technicianId)
                        && !props.is_suggestion
                        && event.end
                        && event.end <= startsAt
                        && sameLocalDay(event.start, startsAt);
                })
                .sort((left, right) => right.end - left.end)
                .at(0) || null;
        };

        const routeOriginForTechnician = (technician, startsAt) => {
            const previousAppointment = previousAppointmentForTechnician(technician.id, startsAt);

            if (previousAppointment) {
                const props = previousAppointment.extendedProps || {};

                return {
                    label: 'rdv précédent',
                    name: props.customer_name || previousAppointment.title || 'RDV précédent',
                    lat: Number(props.latitude),
                    lng: Number(props.longitude),
                };
            }

            return {
                label: 'domicile',
                name: 'Domicile',
                lat: Number(technician.latitude),
                lng: Number(technician.longitude),
            };
        };

        const serviceLabelForRequest = () => currentAppointmentRequest?.service
            ? `${window.TechCalendarLabels.cofrac(currentAppointmentRequest.service.type)} - ${currentAppointmentRequest.service.name}`
            : 'Prestation non renseignée';

        const draftPropsForTechnician = (technician, startsAt) => {
            const origin = routeOriginForTechnician(technician, startsAt);

            return {
                technician_id: technician.id,
                technician_name: technician.name,
                technician_address: technician.address,
                technician_latitude: routeNumber(technician.latitude),
                technician_longitude: routeNumber(technician.longitude),
                is_suggestion: true,
                is_calendar_click: true,
                allow_technician_change: true,
                origin_label: origin.label,
                origin_latitude: origin.lat,
                origin_longitude: origin.lng,
                origin_name: origin.name,
                latitude: Number(currentAppointmentRequest.latitude),
                longitude: Number(currentAppointmentRequest.longitude),
                address: currentAppointmentRequest.address,
                customer_name: currentAppointmentRequest.customer_name
                    || `${currentAppointmentRequest.first_name || ''} ${currentAppointmentRequest.last_name || ''}`.trim()
                    || currentAppointmentRequest.company_name
                    || currentAppointmentRequest.site_name
                    || 'Client à qualifier',
                company_name: currentAppointmentRequest.company_name || null,
                site_name: currentAppointmentRequest.site_name || null,
                installer_name: currentAppointmentRequest.installer_name || null,
                customer_phone: currentAppointmentRequest.phone,
                service_label: serviceLabelForRequest(),
                crm_appointment_id: currentAppointmentRequest.id,
                crm_service_id: null,
                lot_appointment_id: currentAppointmentRequest.lot_appointment_id || null,
                lot_service_alias_id: currentAppointmentRequest.coffrac_service_alias_id || null,
                lot_service_alias_label: currentAppointmentRequest.coffrac_service_alias_label || null,
                lot_service_aliases: currentAppointmentRequest.coffrac_service_aliases || currentAppointmentRequest.service?.coffrac_aliases || [],
                replace_appointment_id: currentAppointmentRequest.replace_appointment_id || null,
                documents: currentAppointmentRequest.documents || [],
                comments: currentAppointmentRequest.comments || currentAppointmentRequest.external_payload?.comments || [],
                can_validate: Boolean(currentAppointmentRequest.service),
                duration_minutes: requestDurationMinutes(),
                comment: '',
            };
        };

        const applyTechnicianToDraftEvent = (event, technicianId) => {
            const technician = technicianById(technicianId);

            if (!technician) return;

            const currentProps = event.extendedProps || {};
            const selectedLotAliasId = currentProps.lot_service_alias_id || null;
            const selectedLotAliasLabel = currentProps.lot_service_alias_label || null;
            const draftProps = draftPropsForTechnician(technician, event.start);

            event.extendedProps = {
                ...currentProps,
                ...draftProps,
                lot_service_alias_id: selectedLotAliasId || draftProps.lot_service_alias_id || null,
                lot_service_alias_label: selectedLotAliasLabel || draftProps.lot_service_alias_label || null,
                duration_minutes: Number(document.getElementById('booking_detail_duration')?.value || event.extendedProps?.duration_minutes || requestDurationMinutes()),
                comment: document.getElementById('booking_detail_comment')?.value || currentProps.comment || '',
            };

            document.getElementById('booking_detail_technician').textContent = technician.name || '-';
            document.getElementById('booking_detail_origin').textContent = `${event.extendedProps.origin_label || '-'}${event.extendedProps.origin_name ? ` (${event.extendedProps.origin_name})` : ''}`;
            document.getElementById('booking_detail_technician_id').value = technician.id;
            renderRouteSummary(event.extendedProps, null, true);
            if (requiresCrmServiceSelection(event.extendedProps)) {
                syncCrmServiceSelection();
            }
            requestAnimationFrame(() => renderDetailMap(event));
        };

        const syncDraftEventFromInputs = () => {
            if (!selectedCalendarEvent?.extendedProps?.is_calendar_click) return;

            const startValue = document.getElementById('booking_detail_starts_at').value;
            const durationMinutes = Number(document.getElementById('booking_detail_duration').value || requestDurationMinutes());
            const technicianId = document.getElementById('booking_detail_technician_select').value;

            if (startValue) {
                const startsAt = window.TechCalendarDateTime.parseAppointmentDate(startValue);
                if (!startsAt) {
                    showDetailStatus('Horaire invalide ou inexistant en Europe/Paris (changement d\'heure).', 'error');
                    return;
                }
                selectedCalendarEvent.start = startsAt;
                selectedCalendarEvent.end = addMinutes(selectedCalendarEvent.start, durationMinutes);
            }

            selectedCalendarEvent.extendedProps.duration_minutes = durationMinutes;
            applyTechnicianToDraftEvent(selectedCalendarEvent, technicianId);
        };

        let bookingPlacementForm = null;
        const openCalendarSlotModal = (info = {}) => {
            try {
                if (!window.TechCalendarPlacementForm) throw new Error('Le formulaire est en cours de chargement. Réessayez dans un instant.');
                bookingPlacementForm ||= window.TechCalendarPlacementForm.create({
                    getContext: () => ({ request: currentAppointmentRequest, technicians: selectedTechnicians(),
                        duration: requestDurationMinutes(), forceAllowed: bookingForcePlacementEnabled && !currentAppointmentRequest?.is_mymar }),
                    onPlace: options => {
                        if (options.context.request !== currentAppointmentRequest) throw new Error('Le dossier sélectionné a changé. Fermez puis rouvrez le formulaire.');
                        const technician = options.context.technicians.find(tech => Number(tech.id) === options.values.technician_id);
                        const start = window.TechCalendarDateTime.parseAppointmentDate(options.values.starts_at);
                        const draft = { id: `calendar-draft-${Date.now()}`, title: `Placement | ${technician.name}`,
                            start, end: addMinutes(start, options.values.duration_minutes),
                            extendedProps: draftPropsForTechnician(technician, start) };
                        return placeSelectedAppointment(options.forced, { ...options, event: draft });
                    },
                });
                const date = info.date || bookingCalendar?.getDate() || new Date();
                const day = window.TechCalendarDateTime.formatAppointmentInput(date).slice(0, 10);
                bookingPlacementForm.open({ date: info.date && !info.allDay ? date : `${day}T09:00`, resource: info.resource, trigger: info.trigger });
            } catch (error) { showFeedback(error.message, 'error'); }
        };

        const renderRouteSummary = (props, route = null, isLoading = false) => {
            const summary = document.getElementById('booking_route_summary');
            const originLabel = props.origin_label || 'origine';
            const originName = props.origin_name ? ` (${props.origin_name})` : '';

            if (isLoading) {
                summary.innerHTML = `
                    <div class="flex items-center justify-between gap-3">
                        <span style="color:var(--gc-text-soft);">Calcul du trajet depuis ${escapeHtml(originLabel)}${escapeHtml(originName)}...</span>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold" style="background:#ffffff;color:var(--gc-text);">En cours</span>
                    </div>
                `;
                return;
            }

            if (!route) {
                summary.innerHTML = '<span style="color:var(--gc-text-soft);">Trajet indisponible pour ce rendez-vous.</span>';
                return;
            }

            summary.innerHTML = `
                <div class="grid grid-cols-1 gap-3 md:grid-cols-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Origine</p>
                        <p class="mt-1 font-medium">${escapeHtml(originLabel)}${escapeHtml(originName)}</p>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Distance</p>
                        <p class="mt-1 font-medium">${escapeHtml(formatRouteDistance(route.distance_km, route.source))}</p>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Durée</p>
                        <p class="mt-1 font-medium">${escapeHtml(formatRouteDuration(route.duration_minutes, route.source))}</p>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Calcul</p>
                        <p class="mt-1 font-medium">${escapeHtml(route.source)}</p>
                    </div>
                </div>
            `;
        };

        const setBookingDayRouteSummary = (content) => {
            const summary = document.getElementById('booking_day_route_summary');
            if (summary) summary.innerHTML = content;
        };

        const routeNumber = (value) => value === null || value === undefined || value === '' ? NaN : Number(value);

        const isCoffracCrmId = (value) => String(value || '').startsWith('coffrac-');
        const isPendingDossierId = (value) => bookingConnectorsEnabled
            ? isCoffracCrmId(value)
            : /^dossier-[1-9]\d*$/.test(String(value || ''));

        const setBookingDetailText = (id, value) => {
            const element = document.getElementById(id);
            if (element) element.textContent = value || '-';
        };

        const bookingConnectorMeta = (props = {}, isSuggestion = false) => {
            const source = String(props.external_source || '').toLowerCase();
            const isCoffrac = source === 'coffrac' || isCoffracCrmId(props.crm_appointment_id);
            const isLot = Boolean(props.lot_appointment_id);

            if (isCoffrac && bookingConnectorsEnabled) {
                return {
                    badge: 'Cofrac',
                    className: 'gc-status-pill gc-status-pill-success shrink-0',
                    origin: 'Cofrac',
                    reference: props.external_reference || props.crm_appointment_id || '-',
                    summary: isSuggestion
                        ? 'Demande Cofrac à placer. La validation doit mettre à jour le dossier côté Cofrac.'
                        : 'RDV Cofrac déjà placé, avec synchronisation possible des documents et commentaires.',
                    globalPlus: 'Non concerné',
                };
            }

            if (isLot) {
                return {
                    badge: 'Lot',
                    className: 'gc-status-pill gc-status-pill-warning shrink-0',
                    origin: props.external_payload?.lot_name ? `Lot - ${props.external_payload.lot_name}` : 'Lot TechCalendar',
                    reference: props.external_reference || `Dossier lot #${props.lot_appointment_id}`,
                    summary: isSuggestion
                        ? 'Dossier issu d’un lot. La liaison Global+ sera proposée après validation du RDV physique.'
                        : 'RDV physique issu d’un lot TechCalendar.',
                    globalPlus: isSuggestion
                        ? 'Disponible après validation'
                        : (props.global_plus_status_label || (props.global_plus_demand_id ? `Créé (${props.global_plus_demand_id})` : 'Non créé')),
                };
            }

            return {
                badge: 'Local',
                className: 'gc-status-pill gc-status-pill-neutral shrink-0',
                origin: 'TechCalendar',
                reference: props.external_reference || '-',
                summary: isSuggestion
                    ? 'Proposition générée localement pour ce placement.'
                    : 'RDV géré localement dans TechCalendar.',
                globalPlus: 'Non concerné',
            };
        };

        const renderBookingConnectorSummary = (props = {}, isSuggestion = false) => {
            const meta = bookingConnectorMeta(props, isSuggestion);
            const badge = document.getElementById('booking_detail_connector_badge');

            if (badge) {
                badge.textContent = meta.badge;
                badge.className = meta.className;
            }

            setBookingDetailText('booking_detail_connector_summary', meta.summary);
            setBookingDetailText('booking_detail_connector_origin', meta.origin);
            setBookingDetailText('booking_detail_connector_reference', meta.reference);
            setBookingDetailText('booking_detail_connector_global_plus', meta.globalPlus);
        };

        const validRoutePoint = (point) => Number.isFinite(point?.lat) && Number.isFinite(point?.lng);

        const sameEventIdentity = (left, right) => {
            if (!left || !right) return false;
            if (left === right) return true;

            return String(left.id || '') !== '' && String(left.id) === String(right.id || '');
        };

        const technicianHomePoint = (props) => {
            const technician = technicianById(props.technician_id);
            const lat = routeNumber(props.technician_latitude ?? technician?.latitude);
            const lng = routeNumber(props.technician_longitude ?? technician?.longitude);

            return {
                kind: 'home',
                lat,
                lng,
                name: props.technician_address || technician?.address || 'Domicile',
                label: 'Domicile',
            };
        };

        const appointmentPointFromEvent = (event, currentEvent) => {
            const props = event.extendedProps || {};

            return {
                kind: 'appointment',
                lat: routeNumber(props.latitude),
                lng: routeNumber(props.longitude),
                name: props.customer_name || props.service_label || event.title || 'RDV',
                label: props.is_suggestion ? 'Proposition' : 'RDV',
                event,
                isCurrent: sameEventIdentity(event, currentEvent),
            };
        };

        const sameDayAppointmentsForEvent = (currentEvent) => {
            const props = currentEvent.extendedProps || {};
            const calendarEvents = bookingCalendar ? bookingCalendar.getEvents() : [];
            const events = calendarEvents.filter((event) => {
                const eventProps = event.extendedProps || {};

                return String(eventProps.technician_id || '') === String(props.technician_id || '')
                    && sameLocalDay(event.start, currentEvent.start)
                    && !eventProps.is_suggestion
                    && Number.isFinite(routeNumber(eventProps.latitude))
                    && Number.isFinite(routeNumber(eventProps.longitude));
            });

            if (!events.some((event) => sameEventIdentity(event, currentEvent))) {
                events.push(currentEvent);
            }

            return Array.from(new Map(events.map((event) => [String(event.id), event])).values())
                .filter((event) => event.start)
                .sort((left, right) => left.start - right.start);
        };

        const buildBookingDayRouteSegments = (event) => {
            const props = event.extendedProps || {};
            const home = technicianHomePoint(props);

            if (!validRoutePoint(home)) return [];

            const appointmentPoints = sameDayAppointmentsForEvent(event)
                .map((appointmentEvent) => appointmentPointFromEvent(appointmentEvent, event))
                .filter(validRoutePoint);

            if (appointmentPoints.length === 0) return [];

            const points = [
                home,
                ...appointmentPoints,
                { ...home, label: 'Retour domicile', isReturnHome: true },
            ];

            return points.slice(0, -1).map((from, index) => {
                const to = points[index + 1];
                const isCurrent = Boolean(to.isCurrent);

                return {
                    from,
                    to,
                    isCurrent,
                    badge: isCurrent
                        ? 'Trajet vers ce RDV'
                        : (from.isCurrent ? 'Suite de journée' : (to.kind === 'home' ? 'Retour domicile' : 'Autre trajet')),
                };
            });
        };

        const fallbackCurrentSegment = (event) => {
            const props = event.extendedProps || {};
            const origin = {
                kind: 'origin',
                lat: routeNumber(props.origin_latitude),
                lng: routeNumber(props.origin_longitude),
                name: props.origin_name || props.origin_label || 'Origine',
                label: props.origin_label || 'Origine',
            };
            const destination = {
                kind: 'appointment',
                lat: routeNumber(props.latitude),
                lng: routeNumber(props.longitude),
                name: props.customer_name || event.title || 'RDV',
                label: 'RDV',
                isCurrent: true,
            };

            return validRoutePoint(origin) && validRoutePoint(destination)
                ? [{ from: origin, to: destination, isCurrent: true, badge: 'Trajet vers ce RDV' }]
                : [];
        };

        const enrichBookingDaySegments = async (segments, renderRequestId) => {
            const enrichedSegments = [];

            for (const segment of segments) {
                const route = await fetchRouteBetween(segment.from, segment.to);
                if (renderRequestId !== detailMapRenderRequestId) return null;
                enrichedSegments.push({ ...segment, route });
            }

            return enrichedSegments;
        };

        const bookingSegmentBounds = (segment) => {
            const bounds = new window.mapboxgl.LngLatBounds();
            const coordinates = segment.route?.feature?.geometry?.coordinates || [];

            if (coordinates.length > 0) {
                coordinates.forEach((coordinate) => bounds.extend(coordinate));
            } else {
                bounds.extend([segment.from.lng, segment.from.lat]);
                bounds.extend([segment.to.lng, segment.to.lat]);
            }

            return bounds;
        };

        const renderBookingDayRouteSummary = (segments, isLoading = false, activeIndex = null, onSelect = null) => {
            const summary = document.getElementById('booking_day_route_summary');

            if (!summary) return;

            if (isLoading) {
                summary.innerHTML = `
                    <div class="flex items-center justify-between gap-3">
                        <span style="color:var(--gc-text-soft);">Calcul de la journée du technicien...</span>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">En cours</span>
                    </div>
                `;
                return;
            }

            if (!segments || segments.length === 0) {
                summary.innerHTML = '<span style="color:var(--gc-text-soft);">Journée du technicien indisponible pour ce RDV.</span>';
                return;
            }

            const defaultActiveIndex = segments.findIndex((segment) => segment.isCurrent);
            const safeActiveIndex = Number.isInteger(activeIndex) && activeIndex >= 0 && activeIndex < segments.length
                ? activeIndex
                : Math.max(0, defaultActiveIndex);

            summary.innerHTML = `
                <div class="mb-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Journée du technicien</p>
                    <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Clique une ligne pour mettre son trajet en couleur. Les autres restent en pointillé.</p>
                </div>
                <div class="space-y-2">
                    ${segments.map((segment, index) => {
                        const isActive = index === safeActiveIndex;

                        return `
                        <button type="button" data-booking-day-segment-index="${index}" class="flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-left transition hover:shadow-sm" style="border-color:${isActive ? 'var(--gc-accent)' : 'transparent'};background:${isActive ? 'var(--gc-accent-soft)' : '#f8fafc'};">
                            <div class="min-w-0">
                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" style="background:${isActive ? '#ffffff' : 'var(--gc-accent-soft)'};color:var(--gc-text);">${escapeHtml(segment.badge)}</span>
                                <p class="mt-1 truncate font-medium">${escapeHtml(segment.from.name)} → ${escapeHtml(segment.to.name)}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-semibold">${escapeHtml(formatRouteDistance(segment.route?.distance_km, segment.route?.source))}</p>
                                <p class="text-xs" style="color:var(--gc-text-soft);">${escapeHtml(formatRouteDuration(segment.route?.duration_minutes, segment.route?.source))}</p>
                            </div>
                        </button>
                    `;
                    }).join('')}
                </div>
            `;

            summary.querySelectorAll('[data-booking-day-segment-index]').forEach((button) => {
                button.addEventListener('click', () => {
                    onSelect?.(Number(button.dataset.bookingDaySegmentIndex));
                });
            });
        };

        const initDetailMap = () => {
            mapboxDebug('init detail map', {
                container_found: Boolean(document.getElementById('booking-detail-map')),
                existing_map: Boolean(detailMap),
            });

            if (!bookingMapboxToken || !window.mapboxgl) {
                mapboxDebug('detail map blocked: missing token or mapboxgl');
                showMapboxUnavailable('booking-detail-map', !bookingMapboxToken
                    ? 'Token Mapbox absent côté Laravel.'
                    : 'La librairie Mapbox GL JS n’est pas chargée. Vérifie la CSP script-src/script-src-elem et le chargement du CDN.');
                return null;
            }

            window.mapboxgl.accessToken = bookingMapboxToken;

            if (detailMap) {
                detailMap.resize();
                mapboxDebug('detail map reused and resized');
                return detailMap;
            }

            detailMap = new window.mapboxgl.Map({
                container: 'booking-detail-map',
                style: 'mapbox://styles/mapbox/light-v11',
                center: [2.4, 46.7],
                zoom: 5,
            });
            detailMap.addControl(new window.mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
            detailMap.on('load', () => mapboxDebug('detail map load event'));
            mapboxDebug('detail map instance created');

            return detailMap;
        };

        const clearDetailMap = () => {
            detailMapMarkers.forEach((marker) => marker.remove());
            detailMapMarkers = [];

            if (!detailMap || !detailMap.loaded()) return;

            detailMapLayerHandlers.forEach(({ event, layerId, handler }) => {
                if (detailMap.getLayer(layerId)) {
                    detailMap.off(event, layerId, handler);
                }
            });
            detailMapLayerHandlers = [];

            [...detailMap.getStyle().layers]
                .filter((layer) => layer.id.startsWith('detail-route'))
                .forEach((layer) => detailMap.removeLayer(layer.id));

            Object.keys(detailMap.getStyle().sources)
                .filter((source) => source.startsWith('detail-route'))
                .forEach((source) => detailMap.removeSource(source));
        };

        const renderDetailMap = async (event) => {
            const renderRequestId = ++detailMapRenderRequestId;
            const props = event.extendedProps;
            let segments = buildBookingDayRouteSegments(event);

            mapboxDebug('render detail map called', {
                event_id: event.id,
                technician_id: props.technician_id,
                segments_count: segments.length,
            });

            if (segments.length === 0) {
                segments = fallbackCurrentSegment(event);
            }

            if (segments.length === 0) {
                mapboxDebug('render detail map blocked: invalid coordinates');
                renderRouteSummary(props);
                renderBookingDayRouteSummary([]);
                return;
            }

            renderRouteSummary(props, null, true);
            renderBookingDayRouteSummary([], true);

            const enrichedSegments = await enrichBookingDaySegments(segments, renderRequestId);
            if (!enrichedSegments || renderRequestId !== detailMapRenderRequestId) return;

            const map = initDetailMap();
            if (!map) {
                mapboxDebug('render detail map aborted: map unavailable');
                return;
            }

            const defaultActiveIndex = Math.max(0, enrichedSegments.findIndex((segment) => segment.isCurrent));

            const renderSelectedSegment = async (activeSegmentIndex = defaultActiveIndex) => {
                if (renderRequestId !== detailMapRenderRequestId) return;
                const safeActiveIndex = Number.isInteger(activeSegmentIndex) && activeSegmentIndex >= 0 && activeSegmentIndex < enrichedSegments.length
                    ? activeSegmentIndex
                    : defaultActiveIndex;
                const activeSegment = enrichedSegments[safeActiveIndex] || enrichedSegments[0];

                renderRouteSummary(props, activeSegment.route);
                renderBookingDayRouteSummary(enrichedSegments, false, safeActiveIndex, (selectedIndex) => {
                    void renderSelectedSegment(selectedIndex);
                });

                mapboxDebug('render detail map drawing route', { active_segment_index: safeActiveIndex });
                clearDetailMap();

                const color = currentTechnicianColors[String(props.technician_id)] || '#31424c';
                const bounds = new window.mapboxgl.LngLatBounds();
                const appointmentMarkerKeys = new Set();
                const segmentsForDisplay = enrichedSegments.map((segment, index) => ({
                    ...segment,
                    originalIndex: index,
                    isHighlighted: index === safeActiveIndex,
                }));
                const orderedSegments = [
                    ...segmentsForDisplay.filter((segment) => !segment.isHighlighted),
                    ...segmentsForDisplay.filter((segment) => segment.isHighlighted),
                ];

                detailMapMarkers.push(new window.mapboxgl.Marker({ element: markerElement(color, 'D') })
                    .setLngLat([enrichedSegments[0].from.lng, enrichedSegments[0].from.lat])
                    .addTo(map));
                bounds.extend([enrichedSegments[0].from.lng, enrichedSegments[0].from.lat]);

                enrichedSegments.forEach((segment) => {
                    [segment.from, segment.to].forEach((point) => bounds.extend([point.lng, point.lat]));

                    const routeCoordinates = segment.route?.feature?.geometry?.coordinates || [];
                    routeCoordinates.forEach((coordinate) => bounds.extend(coordinate));

                    if (segment.to.kind === 'appointment') {
                        const key = segment.to.event?.id ? String(segment.to.event.id) : `${segment.to.lng},${segment.to.lat}`;

                        if (!appointmentMarkerKeys.has(key)) {
                            appointmentMarkerKeys.add(key);
                            detailMapMarkers.push(new window.mapboxgl.Marker({
                                element: markerElement(segment.to.isCurrent ? '#31424c' : color, segment.to.isCurrent ? 'R' : String(appointmentMarkerKeys.size)),
                            })
                                .setLngLat([segment.to.lng, segment.to.lat])
                                .addTo(map));
                        }
                    }
                });

                orderedSegments.forEach((segment, index) => {
                    const sourceId = `detail-route-${index}`;
                    const layerId = `detail-route-${index}`;

                    if (!segment.route?.feature) return;

                    map.addSource(sourceId, { type: 'geojson', data: segment.route.feature });
                    map.addLayer({
                        id: layerId,
                        type: 'line',
                        source: sourceId,
                        layout: { 'line-cap': 'round', 'line-join': 'round' },
                        paint: {
                            'line-color': segment.isHighlighted ? color : '#64748b',
                            'line-width': segment.isHighlighted ? 5 : 3,
                            'line-opacity': segment.isHighlighted ? 0.9 : 0.5,
                            ...(segment.isHighlighted ? {} : { 'line-dasharray': [1.5, 2.2] }),
                        },
                    });

                    const clickHandler = () => void renderSelectedSegment(segment.originalIndex);
                    const enterHandler = () => { map.getCanvas().style.cursor = 'pointer'; };
                    const leaveHandler = () => { map.getCanvas().style.cursor = ''; };

                    map.on('click', layerId, clickHandler);
                    map.on('mouseenter', layerId, enterHandler);
                    map.on('mouseleave', layerId, leaveHandler);
                    detailMapLayerHandlers.push(
                        { event: 'click', layerId, handler: clickHandler },
                        { event: 'mouseenter', layerId, handler: enterHandler },
                        { event: 'mouseleave', layerId, handler: leaveHandler },
                    );
                });

                map.fitBounds(bookingSegmentBounds(activeSegment), { padding: 70, maxZoom: 14, duration: 450 });
            };

            if (map.loaded()) {
                await renderSelectedSegment();
            } else {
                mapboxDebug('detail map waiting for load event');
                map.once('load', () => renderSelectedSegment());
            }
        };

        const formatDateTimeForInput = (value) => {
            return window.TechCalendarDateTime.formatAppointmentInput(value);
        };

        const formatDateTimeForConfirmation = (value) => {
            if (!value) return '-';

            return window.TechCalendarDateTime.formatAppointmentDateTime(value, {
                dateStyle: 'full',
                timeStyle: 'short',
            });
        };

        const confirmationMailUrl = (template, appointmentId) => template.replace('__APPOINTMENT__', encodeURIComponent(appointmentId));

        const selectedConfirmationMailTemplate = () => {
            const selectedId = Number(confirmationMailTemplate?.value || 0);

            return bookingMailTemplates.find((template) => Number(template.id) === selectedId) || bookingMailTemplates[0] || null;
        };

        const setConfirmationMailStatus = (message = '', type = 'info') => {
            if (!confirmationMailStatus) return;

            confirmationMailStatus.textContent = message;
            confirmationMailStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
        };

        const setConfirmationMailPreviewStatus = (message = 'En attente', type = 'info') => {
            if (!confirmationMailPreviewStatus) return;

            confirmationMailPreviewStatus.textContent = message;
            confirmationMailPreviewStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
        };

        const renderConfirmationMailFallback = (message) => {
            if (!confirmationMailPreviewFrame) return;

            confirmationMailPreviewFrame.srcdoc = `<!doctype html><html><body style="font-family:sans-serif;color:#31424c;padding:24px;">${escapeHtml(message)}</body></html>`;
        };

        const setConfirmationMailFieldsDisabled = (disabled) => {
            [
                confirmationMailTemplate,
                confirmationMailRecipient,
                confirmationMailSubject,
                confirmationMailBody,
            ].forEach((field) => {
                if (field) field.disabled = disabled;
            });

            if (confirmationMailSend) {
                confirmationMailSend.disabled = disabled;
            }
        };

        const populateConfirmationMailFromTemplate = () => {
            const template = selectedConfirmationMailTemplate();

            if (!template) {
                if (confirmationMailSubject) confirmationMailSubject.value = '';
                if (confirmationMailBody) confirmationMailBody.value = '';
                renderConfirmationMailFallback('Aucun template actif disponible.');
                setConfirmationMailPreviewStatus('Aucun template', 'error');
                return;
            }

            confirmationMailSubject.value = template.subject || '';
            confirmationMailBody.value = template.markdown_body || '';
            scheduleConfirmationMailPreview(0);
        };

        const resetConfirmationMailComposer = (data) => {
            confirmationMailAppointmentId = data?.appointment_id || null;
            updateBookingMailDelivery(confirmationMailAppointmentId);
            if (confirmationMailSend) confirmationMailSend.textContent = 'Envoyer le mail';
            confirmationMailSent = false;
            confirmationMailPanel?.classList.add('hidden');
            confirmationMailToggle && (confirmationMailToggle.textContent = 'Préparer un mail');
            setConfirmationMailFieldsDisabled(false);
            setConfirmationMailStatus('');
            setConfirmationMailPreviewStatus('En attente');

            if (confirmationMailRecipient) {
                confirmationMailRecipient.value = data?.mail_recipient_email || '';
            }

            if (confirmationMailTemplate && bookingMailTemplates.length > 0) {
                confirmationMailTemplate.value = String(bookingMailTemplates[0].id);
                populateConfirmationMailFromTemplate();
            }
        };

        const updateConfirmationMailPreview = async () => {
            if (!confirmationMailAppointmentId || !confirmationMailSubject || !confirmationMailBody) {
                return;
            }

            if (!confirmationMailSubject.value.trim() || !confirmationMailBody.value.trim()) {
                renderConfirmationMailFallback('Renseigne un sujet et un contenu pour générer la preview.');
                setConfirmationMailPreviewStatus('En attente');
                return;
            }

            confirmationMailPreviewAbortController?.abort();
            confirmationMailPreviewAbortController = new AbortController();
            setConfirmationMailPreviewStatus('Génération...');

            try {
                const response = await fetch(confirmationMailUrl(bookingMailPreviewUrlTemplate, confirmationMailAppointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({
                        mail_template_id: confirmationMailTemplate ? Number(confirmationMailTemplate.value || 0) || null : null,
                        subject: confirmationMailSubject.value,
                        markdown_body: confirmationMailBody.value,
                    }),
                    signal: confirmationMailPreviewAbortController.signal,
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : payload?.message;
                    throw new Error(firstError || 'Preview impossible.');
                }

                confirmationMailPreviewSubject.textContent = payload.subject || 'Sujet du mail';
                confirmationMailPreviewFrame.srcdoc = payload.html || '';
                setConfirmationMailPreviewStatus('À jour', 'success');
            } catch (error) {
                if (error.name === 'AbortError') return;

                renderConfirmationMailFallback(error.message || 'Preview impossible.');
                setConfirmationMailPreviewStatus('Erreur', 'error');
            }
        };

        function scheduleConfirmationMailPreview(delay = 300) {
            window.clearTimeout(confirmationMailPreviewTimer);
            confirmationMailPreviewTimer = window.setTimeout(updateConfirmationMailPreview, delay);
        }

        const bookingGlobalPlusOption = (label, value = '', selected = false, disabled = false) => (
            `<option value="${escapeHtml(value)}" ${selected ? 'selected' : ''} ${disabled ? 'disabled' : ''}>${escapeHtml(label)}</option>`
        );

        const confirmationGlobalPlusStatusMeta = (appointment) => {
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
        };

        const setConfirmationGlobalPlusFormStatus = (message, color = 'var(--gc-text-soft)') => {
            if (!confirmationGlobalPlusFormStatus) return;

            confirmationGlobalPlusFormStatus.textContent = message;
            confirmationGlobalPlusFormStatus.style.color = color;
            confirmationGlobalPlusFormStatus.classList.remove('hidden');
        };

        const clearConfirmationGlobalPlusFormStatus = () => {
            confirmationGlobalPlusFormStatus?.classList.add('hidden');
            if (confirmationGlobalPlusFormStatus) {
                confirmationGlobalPlusFormStatus.textContent = '';
            }
        };

        const selectedConfirmationGlobalPlusInstaller = () => {
            const selectedAddressId = String(confirmationGlobalPlusInstaller?.value || '');

            if (!selectedAddressId || !Array.isArray(confirmationGlobalPlusReferences?.installers)) {
                return null;
            }

            return confirmationGlobalPlusReferences.installers.find((installer) => String(installer.address_id) === selectedAddressId) || null;
        };

        const fillConfirmationGlobalPlusInstallerFieldsFromSelection = () => {
            const installer = selectedConfirmationGlobalPlusInstaller();

            if (!installer) {
                if (confirmationGlobalPlusInstallerName) {
                    confirmationGlobalPlusInstallerName.value = confirmationGlobalPlusAppointment?.installer_name || confirmationGlobalPlusInstallerName.value || '';
                }
                return;
            }

            if (confirmationGlobalPlusInstallerName) confirmationGlobalPlusInstallerName.value = installer.name || installer.label || '';
            if (confirmationGlobalPlusInstallerSiren) confirmationGlobalPlusInstallerSiren.value = installer.siren || '';
            if (confirmationGlobalPlusInstallerAddress) confirmationGlobalPlusInstallerAddress.value = installer.address || '';
            if (confirmationGlobalPlusInstallerPostalCode) confirmationGlobalPlusInstallerPostalCode.value = installer.postal_code || '';
            if (confirmationGlobalPlusInstallerCity) confirmationGlobalPlusInstallerCity.value = installer.city || '';
            if (confirmationGlobalPlusInstallerPhone) confirmationGlobalPlusInstallerPhone.value = installer.phone || '';
        };

        const updateConfirmationGlobalPlusClientSelection = () => {
            const client = (confirmationGlobalPlusReferences?.clients || []).find((item) => String(item.address_id) === confirmationGlobalPlusClient.value);
            const matched = (confirmationGlobalPlusReferences?.matching_client_address_ids || []).map(String).includes(confirmationGlobalPlusClient.value);
            const needsConfirmation = Boolean(client) && !matched && !confirmationGlobalPlusClient.disabled;
            const confirmation = document.getElementById('booking-confirmation-global-plus-client-confirmation');
            confirmationGlobalPlusClientConfirmed.checked = false;
            confirmation.classList.toggle('hidden', !needsConfirmation);
            confirmation.classList.toggle('flex', needsConfirmation);
            document.getElementById('booking-confirmation-global-plus-client-summary').textContent = client
                ? [client.label, client.address, [client.postal_code, client.city].filter(Boolean).join(' ')].filter(Boolean).join(' · ')
                : 'Choisis le délégataire dans Global+, pas le client bénéficiaire de l’inspection.';
        };

        confirmationGlobalPlusClient?.addEventListener('change', updateConfirmationGlobalPlusClientSelection);

        const updateConfirmationGlobalPlusSubmit = () => window.TechCalendarGlobalPlus?.updateSubmit(confirmationGlobalPlusForm, confirmationGlobalPlusSubmit, {
            available: Boolean(confirmationGlobalPlusAppointment?.can_create_global_plus && !confirmationGlobalPlusSending && !confirmationGlobalPlusForm?.classList.contains('hidden')),
            references: confirmationGlobalPlusReferences,
            retry: Boolean(confirmationGlobalPlusAppointment?.global_plus_demand_id),
            client: confirmationGlobalPlusClient, version: confirmationGlobalPlusVersion, controller: confirmationGlobalPlusController,
            clientConfirmed: confirmationGlobalPlusClientConfirmed, installer: confirmationGlobalPlusInstaller, installerName: confirmationGlobalPlusInstallerName,
        });

        const populateConfirmationGlobalPlusReferences = (appointment, references) => {
            confirmationGlobalPlusReferences = references || {};
            const versions = Array.isArray(confirmationGlobalPlusReferences.intervention_versions)
                ? confirmationGlobalPlusReferences.intervention_versions
                : [];
            const installers = Array.isArray(confirmationGlobalPlusReferences.installers)
                ? confirmationGlobalPlusReferences.installers
                : [];
            const controllers = Array.isArray(confirmationGlobalPlusReferences.controllers)
                ? confirmationGlobalPlusReferences.controllers
                : [];
            const suggestedVersion = String(confirmationGlobalPlusReferences.suggested_version_formulaire_id || '');
            if (confirmationGlobalPlusClient) {
                const selectedClient = String((appointment.global_plus_demand_id
                    ? confirmationGlobalPlusReferences.existing_client_address_id || confirmationGlobalPlusReferences.suggested_client_address_id
                    : confirmationGlobalPlusReferences.suggested_client_address_id) || '');
                confirmationGlobalPlusClient.innerHTML = [
                    bookingGlobalPlusOption('Choisir le client Global+', ''),
                    ...(confirmationGlobalPlusReferences.clients || []).map((client) => bookingGlobalPlusOption(
                        client.label || `Client ${client.address_id}`, client.address_id, String(client.address_id) === selectedClient,
                        (confirmationGlobalPlusReferences.matching_client_address_ids || []).length > 0 && !confirmationGlobalPlusReferences.matching_client_address_ids.map(String).includes(String(client.address_id)),
                    )),
                ].join('');
                confirmationGlobalPlusClient.disabled = Boolean(appointment.global_plus_demand_id);
            }
            document.getElementById('booking-confirmation-global-plus-delegataire').textContent = `Délégataire du lot : ${confirmationGlobalPlusReferences.delegataire || 'non renseigné'}`;
            updateConfirmationGlobalPlusClientSelection();
            confirmationGlobalPlusSubmit.textContent = appointment.global_plus_demand_id ? 'Réessayer l’affectation' : 'Créer dans Global+';
            const savedInstaller = confirmationGlobalPlusReferences.existing_installer;
            const suggestedInstaller = String((savedInstaller ? savedInstaller.address_id : confirmationGlobalPlusReferences.suggested_installer_address_id) || '');
            const suggestedController = String(confirmationGlobalPlusReferences.suggested_controller_id || '');
            document.getElementById('booking-confirmation-global-plus-installer-hint').textContent = appointment.global_plus_demand_id
                ? 'Installateur déjà transmis : conservé à l’identique. Cette reprise concerne uniquement le technicien et les horaires.'
                : 'Si l’installateur n’est pas dans la liste, la saisie manuelle ci-dessous sera envoyée.';

            if (confirmationGlobalPlusVersion) {
                confirmationGlobalPlusVersion.disabled = Boolean(appointment.global_plus_demand_id);
                confirmationGlobalPlusVersion.innerHTML = [
                    bookingGlobalPlusOption('Choisir une prestation Global+', ''),
                    ...versions.map((version) => bookingGlobalPlusOption(
                        `${version.label || version.code} · ${version.code || version.version_formulaire_id}`,
                        version.version_formulaire_id,
                        String(version.version_formulaire_id) === suggestedVersion,
                    )),
                ].join('');
            }

            if (confirmationGlobalPlusInstaller) {
                confirmationGlobalPlusInstaller.disabled = Boolean(appointment.global_plus_demand_id);
                confirmationGlobalPlusInstaller.innerHTML = [
                    bookingGlobalPlusOption('Saisie manuelle / installateur du dossier', ''),
                    ...(suggestedInstaller && savedInstaller && !installers.some((item) => String(item.address_id) === suggestedInstaller)
                        ? [bookingGlobalPlusOption(savedInstaller.name || 'Installateur enregistré', suggestedInstaller, true)] : []),
                    ...installers.map((installer) => bookingGlobalPlusOption(
                        `${installer.label || installer.name}${installer.siren ? ` · ${installer.siren}` : ''}${installer.blocked ? ' · bloqué' : ''}`,
                        installer.address_id,
                        String(installer.address_id) === suggestedInstaller,
                        Boolean(installer.blocked),
                    )),
                ].join('');
            }

            if (confirmationGlobalPlusController) {
                confirmationGlobalPlusController.disabled = Boolean(appointment.is_contact);
                confirmationGlobalPlusController.innerHTML = [
                    bookingGlobalPlusOption('Choisir un technicien Global+', ''),
                    ...controllers.map((controller) => bookingGlobalPlusOption(
                        `${controller.name || 'Technicien'} · ${controller.email || 'email non renseigné'}${controller.active === false ? ' · inactif' : ''}`,
                        controller.id,
                        String(controller.id) === suggestedController,
                        controller.active === false,
                    )),
                ].join('');
            }

            if (confirmationGlobalPlusControllerSummary) {
                const controller = controllers.find((item) => String(item.id) === suggestedController);

                confirmationGlobalPlusControllerSummary.textContent = controller
                    ? `${controller.name || 'Technicien'} · ${controller.email || 'email non renseigné'}`
                    : 'Aucun technicien Global+ actif trouvé avec le même email. Sélectionne le technicien Global+ à utiliser.';
            }

            const installerFields = [
                [confirmationGlobalPlusInstallerName, 'name', appointment.installer_name],
                [confirmationGlobalPlusInstallerSiren, 'siren', appointment.installer_siren],
                [confirmationGlobalPlusInstallerAddress, 'address'],
                [confirmationGlobalPlusInstallerPostalCode, 'postal_code'],
                [confirmationGlobalPlusInstallerCity, 'city'],
                [confirmationGlobalPlusInstallerPhone, 'phone'],
            ];
            installerFields.forEach(([field, key, fallback]) => {
                if (!field) return;
                field.value = savedInstaller ? (savedInstaller[key] || '') : (fallback || '');
                field.readOnly = Boolean(appointment.global_plus_demand_id);
            });
            if (!savedInstaller) fillConfirmationGlobalPlusInstallerFieldsFromSelection();

            if (confirmationGlobalPlusTitle) {
                confirmationGlobalPlusTitle.value = confirmationGlobalPlusReferences.default_title ?? '';
                confirmationGlobalPlusTitle.closest('label').hidden = Boolean(appointment.global_plus_demand_id);
            }

            if (confirmationGlobalPlusSubTitle) {
                confirmationGlobalPlusSubTitle.value = confirmationGlobalPlusReferences.default_sub_title ?? '';
                document.getElementById('booking_confirmation_global_plus_reference_hint').textContent = confirmationGlobalPlusReferences.sub_title_hint ?? '';
                confirmationGlobalPlusSubTitle.closest('label').hidden = Boolean(appointment.global_plus_demand_id);
            }

            if (confirmationGlobalPlusPrecariousness) {
                confirmationGlobalPlusPrecariousness.value = '';
                confirmationGlobalPlusPrecariousness.disabled = Boolean(appointment.global_plus_demand_id);
            }

            if (confirmationGlobalPlusSendDocuments) {
                confirmationGlobalPlusSendDocuments.checked = true;
                confirmationGlobalPlusSendDocuments.disabled = Boolean(appointment.global_plus_demand_id);
            }
            confirmationGlobalPlusForm.dispatchEvent(new Event('global-plus:installer-reset'));
        };

        const loadConfirmationGlobalPlusReferences = async (appointment) => {
            if (!appointment?.global_plus_references_url) {
                throw new Error('Référentiel Global+ indisponible.');
            }

            if (confirmationGlobalPlusReferencesCache.has(String(appointment.id))) {
                return confirmationGlobalPlusReferencesCache.get(String(appointment.id));
            }

            setConfirmationGlobalPlusFormStatus('Chargement des référentiels Global+...');

            const response = await fetch(appointment.global_plus_references_url, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();

            if (!response.ok || payload.configured === false) {
                throw new Error(payload.message || 'Référentiels Global+ indisponibles.');
            }

            confirmationGlobalPlusReferencesCache.set(String(appointment.id), payload);

            return payload;
        };

        let confirmationGlobalPlusPollTimer;
        let confirmationGlobalPlusPollGeneration = 0;

        function watchConfirmationGlobalPlus(appointment, delay = 3000) {
            window.clearTimeout(confirmationGlobalPlusPollTimer);
            const generation = ++confirmationGlobalPlusPollGeneration;
            if (!appointment?.global_plus_processing || !appointment.global_plus_status_url) return;
            confirmationGlobalPlusPollTimer = window.setTimeout(async () => {
                if (placementConfirmationSection?.classList.contains('hidden') || confirmationGlobalPlusAppointment?.id !== appointment.id) return;
                try {
                    const response = await fetch(appointment.global_plus_status_url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) throw new Error('Suivi Global+ indisponible');
                    const payload = await response.json();
                    if (generation !== confirmationGlobalPlusPollGeneration || confirmationGlobalPlusAppointment?.id !== appointment.id) return;
                    configureConfirmationGlobalPlus(payload.global_plus);
                } catch (error) {
                    if (generation === confirmationGlobalPlusPollGeneration) watchConfirmationGlobalPlus(appointment, 10000);
                }
            }, delay);
        }

        const configureConfirmationGlobalPlus = (appointment) => {
            watchConfirmationGlobalPlus(appointment);
            confirmationGlobalPlusAppointment = appointment || null;
            confirmationGlobalPlusReferences = null;
            clearConfirmationGlobalPlusFormStatus();
            confirmationGlobalPlusForm?.classList.add('hidden');
            updateConfirmationGlobalPlusSubmit();

            const shouldShow = Boolean(appointment?.id && (appointment.appointment_id || appointment.is_contact));
            confirmationGlobalPlusCard?.classList.toggle('hidden', !shouldShow);

            if (!shouldShow) {
                return;
            }

            const meta = confirmationGlobalPlusStatusMeta(appointment);
            const hasDemand = Boolean(appointment.global_plus_demand_id);
            const canCreate = Boolean(appointment.can_create_global_plus);
            const canSyncDocuments = Boolean(appointment.can_sync_global_plus_documents);

            if (confirmationGlobalPlusBadge) {
                confirmationGlobalPlusBadge.textContent = appointment.global_plus_status_label || 'Non créé';
                confirmationGlobalPlusBadge.style.background = meta.background;
                confirmationGlobalPlusBadge.style.color = meta.color;
            }

            if (confirmationGlobalPlusSummary) {
                const documentsLabel = Number(appointment.documents_count || 0) > 0
                    ? ` ${appointment.documents_count} document(s) seront proposés à l’envoi.`
                    : '';

                confirmationGlobalPlusSummary.textContent = appointment.global_plus_processing ? appointment.global_plus_status_label
                    : appointment.global_plus_status === 'creation_uncertain' ? 'Création à vérifier avec Global+ avant tout nouvel envoi.'
                    : appointment.global_plus_status === 'appointment_sent' ? `Dossier ${appointment.global_plus_demand_id} : Global+ a accepté l’affectation, mais ne renvoie pas les champs permettant de la vérifier. À contrôler dans Global+.` : hasDemand
                    ? `Référence Global+ ${appointment.global_plus_demand_id}.${documentsLabel}`
                    : (canCreate
                        ? `Ce ${appointment.is_contact ? "contact téléphonique" : "RDV physique"} peut être créé dans Global+.${documentsLabel}`
                        : 'Global+ n’est pas disponible pour ce RDV.');
            }

            if (confirmationGlobalPlusError) {
                confirmationGlobalPlusError.textContent = appointment.global_plus_error_message || '';
                confirmationGlobalPlusError.classList.toggle('hidden', !appointment.global_plus_error_message);
            }

            if (confirmationGlobalPlusOpen) {
                confirmationGlobalPlusOpen.disabled = !canCreate;
                confirmationGlobalPlusOpen.textContent = appointment.global_plus_status === 'appointment_failed' ? 'Réessayer l’affectation du technicien' : (hasDemand ? 'Déjà créé dans Global+' : 'Préparer Global+');
                if (appointment.global_plus_processing) {
                    confirmationGlobalPlusOpen.innerHTML = '<span class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span> Traitement Global+ en cours';
                }
            }

            if (confirmationGlobalPlusSyncDocuments) {
                confirmationGlobalPlusSyncDocuments.classList.toggle('hidden', !canSyncDocuments);
                confirmationGlobalPlusSyncDocuments.disabled = !canSyncDocuments;
            }
        };

        const openConfirmationGlobalPlusForm = async () => {
            const appointment = confirmationGlobalPlusAppointment;

            if (!appointment?.can_create_global_plus) {
                return;
            }

            confirmationGlobalPlusForm?.classList.toggle('hidden');
            confirmationGlobalPlusReferences = null;
            updateConfirmationGlobalPlusSubmit();

            if (confirmationGlobalPlusForm?.classList.contains('hidden')) {
                return;
            }

            clearConfirmationGlobalPlusFormStatus();

            try {
                const references = await loadConfirmationGlobalPlusReferences(appointment);
                if (confirmationGlobalPlusAppointment !== appointment || confirmationGlobalPlusForm.classList.contains('hidden')) return;
                populateConfirmationGlobalPlusReferences(appointment, references);
                clearConfirmationGlobalPlusFormStatus();
            } catch (error) {
                if (confirmationGlobalPlusAppointment !== appointment) return;
                setConfirmationGlobalPlusFormStatus(error.message || 'Impossible de charger Global+.', '#be123c');
            } finally {
                updateConfirmationGlobalPlusSubmit();
            }
        };

        const submitConfirmationGlobalPlusCreate = async () => {
            const appointment = confirmationGlobalPlusAppointment;

            if (!appointment?.global_plus_store_url || !updateConfirmationGlobalPlusSubmit()) {
                return;
            }

            confirmationGlobalPlusSending = true;
            updateConfirmationGlobalPlusSubmit();
            confirmationGlobalPlusSubmit.textContent = 'Envoi et vérification en cours...';
            setConfirmationGlobalPlusFormStatus(appointment.global_plus_demand_id ? 'Reprise de l’affectation du technicien, sans recréer le dossier ni modifier le client...' : 'Création du dossier dans Global+...');

            try {
                const response = await fetch(appointment.global_plus_store_url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify(appointment.global_plus_demand_id ? { controller_id: Number(confirmationGlobalPlusController.value) } : {
                        version_formulaire_id: Number(confirmationGlobalPlusVersion.value),
                        client_address_id: Number(confirmationGlobalPlusClient.value),
                        client_delegataire_confirmed: confirmationGlobalPlusClientConfirmed.checked,
                        controller_id: Number(confirmationGlobalPlusController.value),
                        installer_address_id: confirmationGlobalPlusInstaller?.value ? Number(confirmationGlobalPlusInstaller.value) : null,
                        installer_name: confirmationGlobalPlusInstallerName?.value || null,
                        installer_siren: confirmationGlobalPlusInstallerSiren?.value || null,
                        installer_phone: confirmationGlobalPlusInstallerPhone?.value || null,
                        installer_address: confirmationGlobalPlusInstallerAddress?.value || null,
                        installer_postal_code: confirmationGlobalPlusInstallerPostalCode?.value || null,
                        installer_city: confirmationGlobalPlusInstallerCity?.value || null,
                        precariousness: confirmationGlobalPlusPrecariousness?.value ? Number(confirmationGlobalPlusPrecariousness.value) : null,
                        send_documents: Boolean(confirmationGlobalPlusSendDocuments?.checked),
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Création Global+ impossible.');
                }

                const updatedGlobalPlus = payload.global_plus || appointment;
                confirmationGlobalPlusReferencesCache.delete(String(appointment.id));
                if (confirmationGlobalPlusAppointment?.id !== appointment.id) return;
                configureConfirmationGlobalPlus(updatedGlobalPlus);
                setConfirmationGlobalPlusFormStatus(payload.message || 'Dossier créé dans Global+.', payload.warning ? '#be123c' : '#15803d');
            } catch (error) {
                if (confirmationGlobalPlusAppointment?.id !== appointment.id) return;
                setConfirmationGlobalPlusFormStatus(error.message || 'Création Global+ impossible.', '#be123c');
            } finally {
                confirmationGlobalPlusSending = false;
                updateConfirmationGlobalPlusSubmit();
                if (confirmationGlobalPlusAppointment?.id === appointment.id) {
                    confirmationGlobalPlusSubmit.textContent = confirmationGlobalPlusAppointment.global_plus_demand_id ? 'Réessayer l’affectation' : 'Créer dans Global+';
                }
            }
        };

        const syncConfirmationGlobalPlusDocuments = async () => {
            const appointment = confirmationGlobalPlusAppointment;

            if (!appointment?.global_plus_documents_sync_url || !confirmationGlobalPlusSyncDocuments) {
                return;
            }

            confirmationGlobalPlusSyncDocuments.disabled = true;
            confirmationGlobalPlusSyncDocuments.textContent = 'Synchronisation...';

            try {
                const response = await fetch(appointment.global_plus_documents_sync_url, {
                    method: 'PUT',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Synchronisation Global+ impossible.');
                }

                configureConfirmationGlobalPlus(payload.global_plus || appointment);
                setConfirmationGlobalPlusFormStatus(payload.message || 'Documents synchronisés avec Global+.', '#15803d');
            } catch (error) {
                setConfirmationGlobalPlusFormStatus(error.message || 'Synchronisation Global+ impossible.', '#be123c');
            } finally {
                confirmationGlobalPlusSyncDocuments.disabled = false;
                confirmationGlobalPlusSyncDocuments.textContent = 'Synchroniser les documents';
            }
        };

        const showPlacementConfirmation = (data, payload, event) => {
            const props = event?.extendedProps || {};
            const technician = technicianById(payload.technician_id);
            const startsAt = data.appointment?.start || payload.starts_at || event?.start || null;
            const isReplacement = Boolean(payload.replace_appointment_id || payload.reschedule_context);

            calendarWindowAbortController?.abort();
            technicianSearchAbortController?.abort();
            shouldFetchCalendarWindow = false;
            selectedCalendarEvent = null;

            crmBookingSection?.classList.add('hidden');
            bookingReplacementSearchSection?.classList.add('hidden');
            manualBookingSection?.classList.add('hidden');
            analysisSection?.classList.add('hidden');
            manualBookingToggle?.classList.add('hidden');
            placementConfirmationSection?.classList.remove('hidden');

            placementConfirmationSection.querySelector('h2').textContent = data.linked_appointment_id
                ? (isReplacement
                    ? (data.linked_lot_offer?.move ? 'Les deux rendez-vous ont bien été replacés' : 'Le rendez-vous a été replacé et le dossier voisin planifié')
                    : 'Les deux rendez-vous ont bien été placés')
                : (isReplacement ? 'Le rendez-vous a bien été replacé' : 'Le rendez-vous a bien été placé');
            placementConfirmationSection.querySelector('span').textContent = data.forced_placement
                ? (isReplacement ? 'Replacement forcé confirmé' : 'Placement forcé confirmé')
                : (isReplacement ? 'Replacement confirmé' : 'Placement confirmé');
            document.getElementById('booking_confirmation_reference').textContent = data.appointment_id
                ? `RDV #${data.appointment_id}${data.linked_appointment_id ? ` et #${data.linked_appointment_id}` : ''}`
                : (isReplacement ? 'RDV replacé' : 'RDV créé');
            document.getElementById('booking_confirmation_date').textContent = formatDateTimeForConfirmation(startsAt);
            document.getElementById('booking_confirmation_customer').textContent = props.customer_name || '-';
            document.getElementById('booking_confirmation_technician').textContent = technician?.name || props.technician_name || '-';
            document.getElementById('booking_confirmation_address').textContent = props.address || '-';

            const trackingUrl = new URL(bookingTrackingUrl, window.location.origin);
            trackingUrl.searchParams.set('technician_id', payload.technician_id);

            if (data.appointment_id) {
                trackingUrl.searchParams.set('appointment_id', data.appointment_id);
            }

            if (startsAt) {
                trackingUrl.searchParams.set('date', String(startsAt).slice(0, 10));
            }

            confirmationTrackLink.href = trackingUrl.toString();
            resetConfirmationMailComposer(data);
            configureConfirmationGlobalPlus(data.global_plus || null);

            window.scrollTo({ top: 0, behavior: 'smooth' });
        };

        const closeBookingAppointmentModal = () => {
            detailMapRenderRequestId++;
            bookingAppointmentModal.classList.add('hidden');
            selectedCalendarEvent = null;
            if (bookingCrmDetailModal?.classList.contains('hidden')) {
                document.body.style.overflow = '';
            }
        };

        const clearBookingAnalysisContext = () => {
            bookingAnalysisGeneration++;
            mapRenderRequestId++;
            updateBookingDossierSummary(null);
            calendarWindowAbortController?.abort();
            technicianSearchAbortController?.abort();
            shouldFetchCalendarWindow = false;
            currentAnalysisPayload = null;
            currentAppointmentRequest = null;
            currentCrmAppointmentId = null;
            currentTechnicians = [];
            selectedTechnicianIds = new Set();
            currentFilters = null;
            currentCalendarEvents = [];
            currentCalendarSuggestions = [];
            selectedCalendarEvent = null;

            hideCalendarLoader(true);
            analysisSection?.classList.add('hidden');
            techniciansList.innerHTML = '';
            clearMap();
            bookingCalendar?.removeAllEvents();
            window.CofracMymarCalendar?.setStatus('booking-mymar-status', null);
        };

        const showDetailStatus = (message, type = 'info') => {
            bookingDetailStatus.textContent = message;
            bookingDetailStatus.style.color = type === 'error' ? '#be123c' : '#0f766e';
            bookingDetailStatus.classList.remove('hidden');
        };

        const hideDetailStatus = () => {
            bookingDetailStatus.textContent = '';
            bookingDetailStatus.classList.add('hidden');
        };

        const bookingConfirmSuggestionLabel = () => bookingIsReplacementMode
            ? 'Valider le replacement'
            : 'Valider la prise du RDV';

        const requiresCrmServiceSelection = (props) => Boolean(
            props?.is_suggestion
            && props.crm_appointment_id
            && !props.lot_appointment_id
            && !currentAppointmentRequest?.service
        );

        const syncCrmServiceSelection = ({ updateDuration = false } = {}) => {
            if (!selectedCalendarEvent) return;

            const serviceSelect = document.getElementById('booking_detail_service_select');
            const selectedService = serviceById(serviceSelect?.value);
            const confirmButton = document.getElementById('booking-confirm-suggestion-btn');
            const durationInput = document.getElementById('booking_detail_duration');
            const props = selectedCalendarEvent.extendedProps || {};

            selectedCalendarEvent.extendedProps = {
                ...props,
                crm_service_id: selectedService?.id || null,
                service_label: serviceLabel(selectedService),
                can_validate: Boolean(selectedService),
            };

            document.getElementById('booking_detail_service').textContent = serviceLabel(selectedService);
            document.getElementById('booking_modal_title').textContent = serviceLabel(selectedService);

            if (selectedService && updateDuration) {
                durationInput.value = selectedService.average_duration_minutes;
                selectedCalendarEvent.extendedProps.duration_minutes = Number(selectedService.average_duration_minutes);
                selectedCalendarEvent.end = addMinutes(selectedCalendarEvent.start, selectedService.average_duration_minutes);
            }

            confirmButton.disabled = !selectedService;

            if (selectedService) {
                hideDetailStatus();
                return;
            }

            showDetailStatus('Choisis une prestation avant de valider ce RDV Cofrac.', 'error');
        };

        const openBookingAppointmentModal = async (event) => {
            selectedCalendarEvent = event;
            const props = event.extendedProps;
            const isSuggestion = Boolean(props.is_suggestion);
            const allowTechnicianChange = Boolean(props.allow_technician_change);
            const technicianSelectWrap = document.getElementById('booking_detail_technician_select_wrap');
            const technicianSelect = document.getElementById('booking_detail_technician_select');
            const serviceSelectWrap = document.getElementById('booking_detail_service_select_wrap');
            const serviceSelect = document.getElementById('booking_detail_service_select');
            const lotAliasSelectWrap = document.getElementById('booking_detail_lot_alias_select_wrap');
            const lotAliasSelect = document.getElementById('booking_detail_lot_alias_select');
            const startsAtInput = document.getElementById('booking_detail_starts_at');
            const durationInput = document.getElementById('booking_detail_duration');
            const shouldSelectCrmService = requiresCrmServiceSelection(props);
            const shouldSelectLotAlias = requiresLotAliasSelection(props);
            const canReportProblem = !isSuggestion || isPendingDossierId(props.crm_appointment_id);

            hideDetailStatus();
            document.getElementById('booking_modal_kind').textContent = props.is_calendar_click
                ? (bookingIsReplacementMode ? 'Replacement depuis le calendrier' : 'Placement depuis le calendrier')
                : (isSuggestion ? 'Proposition de rendez-vous' : 'Rendez-vous placé');
            document.getElementById('booking_modal_title').textContent = props.service_label || event.title;
            document.getElementById('booking_modal_subtitle').textContent = props.is_calendar_click
                ? 'Le RDV courant est repris; tu peux changer le technicien, l’heure et la durée avant validation.'
                : (isSuggestion
                ? (bookingIsReplacementMode ? 'Tu peux ajuster le replacement avant validation.' : 'Tu peux ajuster l’heure et la durée avant validation.')
                : 'Détail du rendez-vous déjà placé.');
            if (currentAppointmentRequest?.is_mymar) {
                document.getElementById('booking_modal_subtitle').textContent = 'Durée définie par la prestation MAR. Vous pouvez ajuster l’heure avant validation.';
            }
            document.getElementById('booking_detail_technician').textContent = props.technician_name || '-';
            document.getElementById('booking_detail_customer').textContent = props.customer_name || '-';
            document.getElementById('booking_detail_phone').textContent = props.customer_phone || '-';
            document.getElementById('booking_detail_service').textContent = props.service_label || '-';
            document.getElementById('booking_detail_address').textContent = props.address || '-';
            document.getElementById('booking_detail_origin').textContent = `${props.origin_label || '-'}${props.origin_name ? ` (${props.origin_name})` : ''}`;
            renderBookingConnectorSummary(props, isSuggestion);
            renderExternalComments(props.comments || props.external_payload?.comments || [], 'booking_detail_comments', 'booking_detail_comments_count');
            renderBookingDetailDocuments(props.documents || []);
            setBookingDetailDocumentsRefreshVisible(event);
            document.getElementById('booking_detail_appointment_id').value = isSuggestion ? '' : event.id;
            document.getElementById('booking_detail_crm_id').value = props.crm_appointment_id || '';
            document.getElementById('booking_detail_technician_id').value = props.technician_id || '';
            startsAtInput.value = formatDateTimeForInput(event.start);
            durationInput.value = props.duration_minutes || Math.max(30, Math.round(((event.end || addMinutes(event.start, requestDurationMinutes())) - event.start) / 60000));
            durationInput.readOnly = Boolean(currentAppointmentRequest?.is_mymar);
            document.getElementById('booking_detail_comment').value = props.comment || '';
            bookingInitialDetailComment = props.comment || '';
            renderRouteSummary(props, null, true);

            serviceSelectWrap.classList.toggle('hidden', !shouldSelectCrmService);
            serviceSelect.value = props.crm_service_id || '';
            serviceSelect.onchange = shouldSelectCrmService
                ? () => syncCrmServiceSelection({ updateDuration: true })
                : null;

            lotAliasSelectWrap?.classList.toggle('hidden', !shouldSelectLotAlias);
            if (shouldSelectLotAlias) {
                populateLotAliasSelect(lotAliasSelect, props);
                lotAliasSelect.onchange = syncLotAliasSelection;
            } else if (lotAliasSelect) {
                lotAliasSelect.innerHTML = '';
                lotAliasSelect.onchange = null;
            }

            technicianSelectWrap.classList.toggle('hidden', !allowTechnicianChange);
            technicianSelect.innerHTML = selectedTechnicians()
                .filter((technician) => bookingForcePlacementEnabled || !technicianIsAbsentAt(technician, event.start) || String(technician.id) === String(props.technician_id))
                .map((technician) => `
                    <option value="${escapeHtml(technician.id)}">${escapeHtml(technician.name)} · ${escapeHtml(technician.driving_duration_minutes)} min${technicianIsAbsentAt(technician, event.start) ? ' · ABSENT' : ''}</option>
                `).join('');
            technicianSelect.value = props.technician_id || '';
            technicianSelect.onchange = allowTechnicianChange ? syncDraftEventFromInputs : null;
            startsAtInput.onchange = allowTechnicianChange ? syncDraftEventFromInputs : null;
            durationInput.oninput = allowTechnicianChange ? syncDraftEventFromInputs : null;

            startsAtInput.disabled = !isSuggestion;
            durationInput.disabled = !isSuggestion;
            resetProblemSection(
                bookingProblemSection,
                bookingProblemComment,
                bookingProblemType,
                bookingProblemRecallFields,
                bookingProblemRecallDate,
                bookingProblemRecallTime,
            );
            bookingProblemSection?.classList.toggle('hidden', !canReportProblem);
            updateBookingDetailCommentButtonVisibility();
            document.getElementById('booking-confirm-suggestion-btn').textContent = bookingConfirmSuggestionLabel();
            document.getElementById('booking-confirm-suggestion-btn').classList.toggle('hidden', !isSuggestion);
            document.getElementById('booking-confirm-suggestion-btn').disabled = isSuggestion && !props.can_validate;
            document.getElementById('booking-force-placement-btn')?.classList.toggle('hidden', !isSuggestion || Boolean(currentAppointmentRequest?.is_mymar));
            document.getElementById('booking-place-alongside-btn')?.classList.toggle('hidden', isSuggestion || !currentAppointmentRequest || Boolean(currentAppointmentRequest?.is_mymar));
            document.getElementById('booking_detail_comment').disabled = Boolean(currentAppointmentRequest?.is_mymar && isSuggestion);
            document.getElementById('booking_detail_duration').min = currentAppointmentRequest?.is_mymar ? '60' : '30';
            document.getElementById('booking_detail_duration').step = currentAppointmentRequest?.is_mymar ? '60' : '5';

            if (shouldSelectCrmService) {
                syncCrmServiceSelection();
            } else if (isSuggestion && !props.can_validate) {
                showDetailStatus('Validation impossible: aucune prestation n’est renseignée.', 'error');
            }

            bookingAppointmentModal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
            requestAnimationFrame(() => renderDetailMap(event));
        };

        const renderMap = async (crmAppointment, technicians) => {
            const renderRequestId = ++mapRenderRequestId;
            const locationWarning = document.getElementById('booking-location-warning');
            locationWarning.textContent = crmAppointment?.location_warning || '';
            locationWarning.hidden = !locationWarning.textContent;
            if (crmAppointment?.latitude == null || crmAppointment?.longitude == null) {
                clearMap();
                return;
            }

            mapboxDebug('render booking map called', {
                crm_appointment_id: crmAppointment?.id,
                technicians_count: technicians.length,
                appointment_coordinates: {
                    lat: crmAppointment?.latitude,
                    lng: crmAppointment?.longitude,
                },
            });
            const map = initBookingMap();
            if (!map) {
                mapboxDebug('render booking map aborted: map unavailable');
                return;
            }

            const render = async () => {
                if (renderRequestId !== mapRenderRequestId) return;

                mapboxDebug('render booking map drawing', {
                    technicians_count: technicians.length,
                    map_loaded: map.loaded(),
                });
                clearMap();

                const bounds = new window.mapboxgl.LngLatBounds();
                const appointmentCoordinates = [Number(crmAppointment.longitude), Number(crmAppointment.latitude)];
                bounds.extend(appointmentCoordinates);

                bookingMapMarkers.push(new window.mapboxgl.Marker({ element: markerElement('#31424c', 'R') })
                    .setLngLat(appointmentCoordinates)
                    .setPopup(new window.mapboxgl.Popup().setHTML(`<strong>RDV</strong><br>${escapeHtml(crmAppointment.address)}`))
                    .addTo(map));

                for (const [index, technician] of technicians.entries()) {
                    const color = technicianColor(technician.id);
                    const markerLabel = String(technicianOrdinal(technician.id) || index + 1);
                    const techCoordinates = [Number(technician.longitude), Number(technician.latitude)];
                    bounds.extend(techCoordinates);

                    bookingMapMarkers.push(new window.mapboxgl.Marker({ element: markerElement(color, markerLabel) })
                        .setLngLat(techCoordinates)
                        .setPopup(new window.mapboxgl.Popup().setHTML(`<strong>${escapeHtml(technician.name)}</strong>`))
                        .addTo(map));

                    const route = await fetchRoute(technician, crmAppointment);
                    if (renderRequestId !== mapRenderRequestId) return;

                    const sourceId = `tech-route-${technician.id}`;
                    map.addSource(sourceId, { type: 'geojson', data: route });
                    map.addLayer({
                        id: sourceId,
                        type: 'line',
                        source: sourceId,
                        layout: { 'line-cap': 'round', 'line-join': 'round' },
                        paint: {
                            'line-color': color,
                            'line-width': 4,
                            'line-opacity': 0.72,
                        },
                    });

                }

                if (technicians.length > 0) {
                    map.fitBounds(bounds, { padding: 70, maxZoom: 10 });
                } else {
                    map.flyTo({ center: appointmentCoordinates, zoom: 9 });
                }
            };

            if (map.loaded()) {
                await render();
            } else {
                mapboxDebug('booking map waiting for load event');
                map.once('load', render);
            }
        };

        const renderTechnicians = (technicians, crmAppointment, filters) => {
            refreshTechnicianColors();
            updateTechnicianSelectionCount();

            const activeTechnicians = selectedTechnicians();
            document.getElementById('analysis-title').textContent = `${activeTechnicians.length}/${technicians.length} technicien(s) affiche(s)`;
            const serviceLabel = crmAppointment.service
                ? `${window.TechCalendarLabels.cofrac(crmAppointment.service.type)} - ${crmAppointment.service.name}`
                : null;
            const availabilityLabel = filters.preferred_starts_at
                ? ` Creneau client: ${window.TechCalendarDateTime.formatAppointmentDateTime(filters.preferred_starts_at, { dateStyle: 'short', timeStyle: 'short' })}.`
                : '';
            document.getElementById('analysis-subtitle').textContent = filters.service_required
                ? `Département ${filters.department_code} + prestation ${serviceLabel}.${availabilityLabel}`
                : `Département ${filters.department_code}; aucun service renseigné, pas de filtre prestation.${availabilityLabel}`;

            if (technicians.length === 0) {
                techniciansList.innerHTML = '<div class="rounded-xl border p-4 text-sm" style="border-color:#fecdd3;background:#fff1f2;color:#be123c;">Aucun technicien ne couvre ce département avec ces critères. Utilisez la recherche ci-dessus pour ajouter explicitement un technicien hors secteur.</div>';
                return;
            }

            techniciansList.innerHTML = technicians.map((technician, index) => {
                const coverageBadge = technician.covers_requested_department
                    ? '<span class="rounded-lg px-2 py-1 text-xs" style="background:#dcfce7;color:#15803d;">Département couvert</span>'
                    : `<span class="rounded-lg px-2 py-1 text-xs" style="background:#fee2e2;color:#be123c;">${technician.route_source === 'unavailable' ? 'Hors département' : 'Fallback proximité'}</span>`;
                const technicianId = String(technician.id);
                const isSelected = selectedTechnicianIds.has(technicianId);
                const color = technicianColor(technicianId);
                const rankLabel = technicianOrdinal(technicianId) || index + 1;
                const absenceBadges = absenceBadgesForTechnician(technician);

                return `
                    <label class="block cursor-pointer rounded-xl border p-4 transition hover:shadow-sm" style="border-color:${isSelected ? 'var(--gc-border)' : '#e2e8f0'};opacity:${isSelected ? '1' : '0.58'};">
                        <div class="flex items-start gap-3">
                            <input
                                type="checkbox"
                                class="eligible-technician-checkbox mt-1 h-4 w-4 rounded"
                                style="accent-color:${color};"
                                data-technician-id="${escapeHtml(technician.id)}"
                                ${isSelected ? 'checked' : ''}
                            />
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white" style="background:${color};">${rankLabel}</span>
                            <div class="min-w-0">
                                <h3 class="font-semibold" style="color:var(--gc-text);">${escapeHtml(technician.name)}</h3>
                                <p class="mt-1 text-sm" style="color:var(--gc-text-soft);">${escapeHtml(technician.phone || 'Téléphone non renseigné')}</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <span class="rounded-lg px-2 py-1 text-xs" style="background:var(--gc-accent-soft);color:var(--gc-text);">${escapeHtml(formatRouteDistance(technician.driving_distance_km, technician.route_source))}</span>
                                    <span class="rounded-lg px-2 py-1 text-xs" style="background:var(--gc-accent-soft);color:var(--gc-text);">${escapeHtml(formatRouteDuration(technician.driving_duration_minutes, technician.route_source))}</span>
                                    ${coverageBadge}
                                    ${absenceBadges}
                                </div>
                            </div>
                        </div>
                    </label>
                `;
            }).join('');

            techniciansList.querySelectorAll('.eligible-technician-checkbox').forEach((checkbox) => {
                checkbox.addEventListener('change', async () => {
                    const technicianId = String(checkbox.dataset.technicianId || '');

                    if (checkbox.checked) {
                        selectedTechnicianIds.add(technicianId);
                    } else {
                        selectedTechnicianIds.delete(technicianId);
                    }

                    await refreshBookingOutputs({ fetchCalendar: checkbox.checked });
                });
            });
        };

        const bookingCalendarEventContent = (info) => {
            if (window.CofracMymarCalendar?.isMymar(info.event)) return window.CofracMymarCalendar.content(info.event);
            const props = info.event.extendedProps || {};
            if (props.is_suggestion) {
                const hours = info.timeText || [info.event.start, info.event.end].filter(Boolean).map(calendarTimeLabel).join(' – ');
                const technician = props.technician_full_name || props.technician_name || '';
                return {
                    html: `<div class="booking-calendar-suggestion">
                        <span class="booking-calendar-suggestion-label"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5Z" stroke="currentColor" stroke-width="1.5"/></svg>Suggestion</span>
                        ${hours ? `<span class="booking-calendar-suggestion-time">${escapeHtml(hours)}</span>` : ''}
                        ${technician ? `<span class="booking-calendar-suggestion-technician">${escapeHtml(technician)}</span>` : ''}
                    </div>`,
                };
            }
            const badges = Array.isArray(props.booking_travel_badges) ? props.booking_travel_badges : [];
            const badgesHtml = badges.length > 0
                ? `<div class="booking-calendar-event-badges">${badges.map((badge) => `
                    <span class="booking-calendar-travel-badge is-${escapeHtml(badge.kind)}" title="${escapeHtml(badge.title)}">${escapeHtml(badge.label)}</span>
                `).join('')}</div>`
                : '';

            return {
                html: `
                    <div class="booking-calendar-event-content ${badges.length > 0 ? 'has-travel-badges' : ''}">
                        <div class="booking-calendar-event-header">
                            ${info.timeText ? `<span class="booking-calendar-event-time">${escapeHtml(info.timeText)}</span>` : ''}
                            ${badgesHtml}
                        </div>
                        <div class="booking-calendar-event-main">
                            <span class="booking-calendar-event-title" title="${escapeHtml(info.event.title)}">${escapeHtml(info.event.title)}</span>
                        </div>
                    </div>
                `,
            };
        };

        const colorizedEvents = (events, suggestions = []) => {
            const visibleEvents = visibleCalendarItems(events);
            const visibleSuggestions = visibleCalendarItems(suggestions);

            return [...visibleEvents, ...visibleSuggestions].map((event) => {
                if (window.CofracMymarCalendar?.isMymar(event)) return event;
                const technicianId = String(event.extendedProps?.technician_id || '');
                const color = currentTechnicianColors[technicianId] || '#31424c';
                const isSuggestion = Boolean(event.extendedProps?.is_suggestion);
                const isReplacementTarget = Boolean(event.extendedProps?.is_replacement_target);
                const travelBadges = isSuggestion ? travelBadgesForSuggestion(event) : [];

                return {
                    ...event,
                    extendedProps: {
                        ...(event.extendedProps || {}),
                        booking_travel_badges: travelBadges,
                    },
                    backgroundColor: isSuggestion ? `${color}0a` : color,
                    borderColor: isReplacementTarget ? '#faff00' : color,
                    textColor: isSuggestion ? color : '#ffffff',
                    classNames: [
                        ...(Array.isArray(event.classNames) ? event.classNames : []),
                        ...(isSuggestion ? ['appointment-suggestion'] : ['appointment-placed']),
                        ...(isReplacementTarget ? ['appointment-replacement-target'] : []),
                        ...(isSuggestion && travelBadges.length > 0 ? ['appointment-has-travel-badges'] : []),
                    ],
                };
            });
        };

        const refreshCalendarWindow = async (dateInfo, options = {}) => {
            lastCalendarDateInfo = dateInfo;

            const force = Boolean(options.force);

            if ((!force && !shouldFetchCalendarWindow) || !currentAnalysisPayload || !bookingCalendar) return;

            if (selectedTechnicianIds.size === 0) {
                bookingCalendar.removeAllEvents();
                hideCalendarLoader(true);
                return;
            }

            calendarWindowAbortController?.abort();
            calendarWindowAbortController = new AbortController();
            const requestId = ++calendarWindowRequestId;

            showCalendarLoader();

            try {
                const response = await fetch(bookingCalendarWindowUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: calendarWindowAbortController.signal,
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({
                        ...currentAnalysisPayload,
                        start: dateInfo.startStr,
                        end: dateInfo.endStr,
                        technician_ids: selectedTechnicianIdsArray(),
                    }),
                });
                const payload = await window.TechCalendarHttp.readJson(response);

                if (!response.ok) {
                    throw new Error(payload.message || 'Calcul des propositions impossible.');
                }

                if (requestId !== calendarWindowRequestId) return;

                currentCalendarEvents = payload.events || [];
                window.CofracMymarCalendar?.setStatus('booking-mymar-status', payload.mymar);
                currentCalendarSuggestions = payload.suggestions || [];
                if (Array.isArray(payload.technicians)) {
                    mergeTechnicianUpdates(payload.technicians);
                    renderTechnicians(currentTechnicians, currentAppointmentRequest, currentFilters);
                }
                bookingCalendar.removeAllEvents();
                bookingCalendar.addEventSource(colorizedEvents(currentCalendarEvents, currentCalendarSuggestions));
            } catch (error) {
                if (requestId === calendarWindowRequestId && error.name !== 'AbortError') {
                    showFeedback(error.message || 'Erreur pendant le calcul des propositions.', 'error');
                }
            } finally {
                if (requestId === calendarWindowRequestId) {
                    hideCalendarLoader();
                }
            }
        };

        let pendingNativeCalendarRender = null;
        const renderCalendar = (events, suggestions = [], focusDate = null, shouldAutoFocus = true) => {
            const calendarElement = document.getElementById('booking-calendar');
            const preparedEvents = colorizedEvents(events, suggestions);
            const firstSuggestionStart = shouldAutoFocus
                ? visibleCalendarItems(suggestions).find((suggestion) => suggestion?.start)?.start || null
                : null;
            const calendarFocusDate = focusDate || firstSuggestionStart;

            if (bookingCalendar) {
                hideSuggestionTooltip();
                bookingCalendar.removeAllEvents();
                bookingCalendar.addEventSource(preparedEvents);
                if (calendarFocusDate) {
                    bookingCalendar.gotoDate(calendarFocusDate);
                }
                return;
            }

            const BookingCalendar = window.CofracNativeCalendar?.Calendar || window.FullCalendar?.Calendar;
            if (!BookingCalendar) {
                pendingNativeCalendarRender = [events, suggestions, focusDate, shouldAutoFocus];
                return;
            }
            bookingCalendar = new BookingCalendar(calendarElement, {
                nativeDirectSlotSelection: true,
                customButtons: {
                    manualPlacement: { text: 'Placer manuellement', click: (event, button) => openCalendarSlotModal({ trigger: button }) },
                    @can('create', \App\Models\TechnicianAbsence::class)
                    blockAbsence: { text: 'Bloquer une demi-journée', click: (event, button) => {
                    window.dispatchEvent(new CustomEvent('planning:absence-open', { detail: {
                        date: window.TechCalendarDateTime.formatAppointmentInput(bookingCalendar.getDate()).slice(0, 10),
                        period: 'morning', technician_ids: selectedTechnicians().map(technician => technician.id), trigger: button,
                    } }));
                    } },
                    @endcan
                },
                nativeResources: () => selectedTechnicians().map(technician => ({ id: technician.id, name: technician.name })),
                locale: 'fr',
                initialView: 'timeGridWeek',
                firstDay: 1,
                hiddenDays: [0],
                allDaySlot: false,
                height: 'auto',
                nowIndicator: true,
                slotMinTime: '07:00:00',
                slotMaxTime: '21:00:00',
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: 'manualPlacement @can('create', \App\Models\TechnicianAbsence::class)blockAbsence @endcan timeGridWeek,dayGridMonth',
                },
                buttonText: {
                    today: 'Aujourd hui',
                    month: 'Mois',
                    week: 'Semaine',
                },
                eventClick: (info) => {
                    hideSuggestionTooltip();
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return window.CofracMymarCalendar.open(info.event, info.el);
                    openBookingAppointmentModal(info.event);
                },
                eventContent: bookingCalendarEventContent,
                eventMouseEnter: (info) => {
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return;
                    const tooltip = tooltipForBookingEvent(info.event);
                    const moveHandler = (event) => tooltip.move(event);
                    info.el._bookingSuggestionTooltipMoveHandler = moveHandler;
                    info.el.addEventListener('mousemove', moveHandler);
                    tooltip.show(info.jsEvent, info.event, info.el);
                },
                eventMouseLeave: (info) => {
                    const moveHandler = info.el._bookingSuggestionTooltipMoveHandler;

                    if (moveHandler) {
                        info.el.removeEventListener('mousemove', moveHandler);
                        delete info.el._bookingSuggestionTooltipMoveHandler;
                    }

                    hideSuggestionTooltip();
                },
                eventDidMount: (info) => {
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return window.CofracMymarCalendar.mount(info);
                    info.el.tabIndex = 0;
                    if (info.event.extendedProps?.is_suggestion) {
                        const props = info.event.extendedProps;
                        info.el.setAttribute('aria-label', ['Suggestion', calendarTimeLabel(info.event.start), calendarTimeLabel(info.event.end), props.technician_full_name || props.technician_name].filter(Boolean).join(' · '));
                        info.el.removeAttribute('title');
                    }
                    const focus = () => {
                        const box = info.el.getBoundingClientRect();
                        tooltipForBookingEvent(info.event).show({ clientX: box.left + box.width / 2, clientY: box.top }, info.event, info.el);
                    };
                    info.el._bookingTravelFocus = focus;
                    info.el.addEventListener('focus', focus);
                    info.el.addEventListener('blur', hideSuggestionTooltip);
                },
                eventWillUnmount: (info) => {
                    info.el.removeEventListener('mousemove', info.el._bookingSuggestionTooltipMoveHandler);
                    info.el.removeEventListener('focus', info.el._bookingTravelFocus);
                    info.el.removeEventListener('blur', hideSuggestionTooltip);
                    hideSuggestionTooltip();
                },
                dateClick: openCalendarSlotModal,
                datesSet: refreshCalendarWindow,
                events: preparedEvents,
            });

            bookingCalendar.render();

            if (calendarFocusDate) {
                bookingCalendar.gotoDate(calendarFocusDate);
            }
        };
        window.addEventListener('cofrac:native-calendar-ready', () => {
            if (pendingNativeCalendarRender) {
                const args = pendingNativeCalendarRender;
                pendingNativeCalendarRender = null;
                renderCalendar(...args);
            }
        }, { once: true });

        document.addEventListener('cofrac:mymar:updated', () => {
            if (bookingCalendar && lastCalendarDateInfo) void refreshCalendarWindow(lastCalendarDateInfo, { force: true });
        });

        const refreshBookingOutputs = async ({ fetchCalendar = false } = {}) => {
            if (!currentAppointmentRequest || !currentFilters) return;

            refreshTechnicianColors();
            renderTechnicians(currentTechnicians, currentAppointmentRequest, currentFilters);
            await renderMap(currentAppointmentRequest, selectedTechnicians());
            renderCalendar(currentCalendarEvents, currentCalendarSuggestions, null, false);

            if (fetchCalendar && lastCalendarDateInfo) {
                await refreshCalendarWindow(lastCalendarDateInfo, { force: true });
            }
        };

        const refreshBookingAfterAbsence = async (event) => {
            const createdAbsences = Array.isArray(event.detail?.absences) ? event.detail.absences : [];
            currentTechnicians.forEach((technician) => {
                const created = createdAbsences.filter(absence => absence?.id != null && String(absence.technician_id) === String(technician.id));
                if (!created.length) return;

                const byId = new Map(technicianAbsences(technician).map(absence => [String(absence.id), absence]));
                created.forEach(absence => byId.set(String(absence.id), absence));
                technician.absences = [...byId.values()];
            });
            if (currentAppointmentRequest && currentFilters) {
                renderTechnicians(currentTechnicians, currentAppointmentRequest, currentFilters);
            }
            if (lastCalendarDateInfo && currentAnalysisPayload && bookingCalendar) {
                hideSuggestionTooltip();
                await refreshCalendarWindow(lastCalendarDateInfo, { force: true });
            }
        };
        window.addEventListener('planning:absences-created', refreshBookingAfterAbsence);

        const analyzeAppointment = async (payload, sourceLabel = 'RDV', { scrollToResults = true } = {}) => {
            clearBookingAnalysisContext();
            const generation = bookingAnalysisGeneration;
            updateBookingDossierSummary(bookingCrmAppointments.find(row => row.id === payload.crm_appointment_id) || null);
            currentAnalysisPayload = payload;
            currentCrmAppointmentId = payload.crm_appointment_id || null;
            analysisSection.classList.remove('hidden');
            startBookingAnalysisLoader(sourceLabel);
            if (scrollToResults) {
                window.requestAnimationFrame(scrollToBookingResults);
            }
            clearFeedback();
            techniciansList.innerHTML = '<div class="rounded-xl border p-4 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">Analyse en cours...</div>';

            try {
                const response = await fetch(bookingAnalyzeUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify(payload),
                });

                const data = await window.TechCalendarHttp.readJson(response);

                if (generation !== bookingAnalysisGeneration) return false;

                if (!response.ok) {
                    throw new Error(data.message || 'Analyse impossible.');
                }

                const suggestions = data.suggestions || [];
                currentAppointmentRequest = data.crm_appointment;
                updateBookingDossierSummary(currentAppointmentRequest);
                if (!bookingConnectorsEnabled && payload.crm_appointment_id) {
                    renderBookingCrmAppointments(bookingCrmAppointments.map((row) => row.id === data.crm_appointment.id ? data.crm_appointment : row), null, { preserveUi: true });
                }
                currentTechnicians = data.technicians || [];
                currentTechnicianColors = {};
                selectedTechnicianIds = new Set(currentTechnicians.map((technician) => String(technician.id)));
                currentFilters = data.filters || null;
                currentCalendarEvents = data.events || [];
                window.CofracMymarCalendar?.setStatus('booking-mymar-status', data.mymar);
                currentCalendarSuggestions = suggestions;
                technicianSearchInput.value = '';
                clearTechnicianSearch();
                shouldFetchCalendarWindow = false;
                calendarWindowAbortController?.abort();
                hideCalendarLoader();

                renderTechnicians(currentTechnicians, currentAppointmentRequest, currentFilters);
                await renderMap(currentAppointmentRequest, selectedTechnicians());
                if (generation !== bookingAnalysisGeneration) return false;
                renderCalendar(currentCalendarEvents, currentCalendarSuggestions, currentFilters?.preferred_starts_at || null);
                await finishBookingAnalysisLoader('Analyse terminée, affichage des résultats.', generation);
                if (generation !== bookingAnalysisGeneration) return false;
                window.setTimeout(() => {
                    if (generation === bookingAnalysisGeneration) shouldFetchCalendarWindow = true;
                }, 250);

                if (data.crm_appointment?.location_warning) {
                    showFeedback(`${data.crm_appointment.location_warning} Sélectionnez un technicien puis utilisez « Placer manuellement ». Aucun trajet ni créneau automatique calculé.`, 'warning');
                } else if (data.technicians.length === 0) {
                    showFeedback(`Aucun technicien éligible pour ce ${sourceLabel}.`, 'error');
                } else if (suggestions.length === 0) {
                    showFeedback('Aucune proposition de placement calculée avec les contraintes actuelles.', 'error');
                } else if (sourceLabel === 'RDV manuel' || sourceLabel === 'RDV lot') {
                    showFeedback(`${suggestions.length} proposition(s) de placement calculée(s) pour ce ${sourceLabel.toLowerCase()}.`);
                }

                return true;
            } catch (error) {
                if (generation !== bookingAnalysisGeneration) return false;
                await finishBookingAnalysisLoader('Analyse interrompue.', generation);
                if (generation !== bookingAnalysisGeneration) return false;
                techniciansList.textContent = 'Analyse interrompue. Vous pouvez sélectionner à nouveau ce dossier pour réessayer.';
                showFeedback(error.message || 'Erreur pendant l’analyse du RDV.', 'error');
                return false;
            }
        };

        const analyzeCrmAppointment = async (crmId) => {
            const appointment = crmAppointmentById(crmId);
            if (appointment?.replace_appointment_id) {
                window.location.assign(`${bookingReplacementPageUrl}?replace_appointment_id=${encodeURIComponent(appointment.replace_appointment_id)}`);
                return false;
            }

            return analyzeAppointment({ crm_appointment_id: crmId }, bookingConnectorsEnabled ? 'RDV Cofrac' : 'Dossier à placer');
        };

        const lotBookButtonFor = (lotAppointmentId) => document.querySelector(`.lot-appointment-book-button[data-lot-appointment-id="${lotAppointmentId}"]`);
        const canBookLotMode = (button, mode) => mode === 'physical' ? button?.dataset.canSearch === '1'
            : mode === 'contact' && button?.dataset.canContact === '1';

        @if (config('crm.v2_enabled'))
        window.addEventListener('cofrac:mymar:select', (event) => {
            const detail = event.detail;
            if (!Number.isSafeInteger(detail?.dossier_id) || detail.dossier_id < 1) return;
            void analyzeAppointment({ mymar_dossier_id: detail.dossier_id }, 'RDV MAR');
        });
        @endif
        const closeLotAppointmentDetails = (lotAppointmentId) => {
            const row = document.querySelector(`[data-lot-appointment-row="${lotAppointmentId}"]`);
            row?.closest('details.booking-lot-details')?.removeAttribute('open');
        };

        const analyzeLotAppointment = async (lotAppointmentId) => {
            const button = lotBookButtonFor(lotAppointmentId);
            const mode = button?.dataset.processingMode;

            if (!canBookLotMode(button, mode)) {
                return false;
            }

            if (mode === 'contact') {
                openLotContactModal(button);
                return true;
            }

            closeLotAppointmentDetails(lotAppointmentId);

            return analyzeAppointment({
                lot_appointment_id: Number(lotAppointmentId),
            }, 'RDV lot');
        };

        const manualAppointmentPayload = () => ({
            first_name: document.getElementById('manual_first_name').value.trim(),
            last_name: document.getElementById('manual_last_name').value.trim(),
            phone: document.getElementById('manual_phone').value.trim(),
            service_id: document.getElementById('manual_service_id').value,
            address: document.getElementById('manual_address').value.trim(),
            department_code: document.getElementById('manual_department_code').value.trim(),
            latitude: document.getElementById('manual_latitude').value,
            longitude: document.getElementById('manual_longitude').value,
        });

        const setTechnicianSearchStatus = (message, type = 'info') => {
            technicianSearchStatus.textContent = message;
            technicianSearchStatus.style.color = type === 'error' ? '#be123c' : 'var(--gc-text-soft)';
            technicianSearchStatus.classList.remove('hidden');
        };

        const clearTechnicianSearch = () => {
            technicianSearchStatus.textContent = '';
            technicianSearchStatus.classList.add('hidden');
            technicianSearchResults.innerHTML = '';
            technicianSearchResults.classList.add('hidden');
        };

        const renderTechnicianSearchResults = (technicians) => {
            if (technicians.length === 0) {
                technicianSearchResults.innerHTML = '<div class="rounded-xl border p-3 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">Aucun technicien trouvé.</div>';
                technicianSearchResults.classList.remove('hidden');
                return;
            }

            technicianSearchResults.innerHTML = technicians.map((technician) => {
                const technicianId = String(technician.id);
                const isKnown = currentTechnicians.some((currentTechnician) => String(currentTechnician.id) === technicianId);
                const isSelected = selectedTechnicianIds.has(technicianId);
                const actionLabel = isSelected ? 'Déjà affiche' : (isKnown ? 'Recocher' : 'Ajouter');
                const coverageLabel = technician.covers_requested_department ? 'Dept. couvert' : 'Hors dept.';
                const absenceLabel = technician.absence_label ? ` · ${technician.absence_label}` : '';

                return `
                    <article class="flex items-center justify-between gap-3 rounded-xl border p-3" style="border-color:var(--gc-border);">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold" style="color:var(--gc-text);">${escapeHtml(technician.name)}</p>
                            <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">${escapeHtml(formatRouteDistance(technician.driving_distance_km, technician.route_source))} · ${escapeHtml(formatRouteDuration(technician.driving_duration_minutes, technician.route_source))} · ${coverageLabel}${escapeHtml(absenceLabel)}</p>
                        </div>
                        <button
                            type="button"
                            class="${isSelected ? 'gc-btn-soft opacity-60' : 'gc-btn-primary'} shrink-0 px-3 py-2 text-xs"
                            data-search-technician-id="${escapeHtml(technician.id)}"
                            ${isSelected ? 'disabled' : ''}
                        >
                            ${actionLabel}
                        </button>
                    </article>
                `;
            }).join('');
            technicianSearchResults.classList.remove('hidden');

            technicianSearchResults.querySelectorAll('[data-search-technician-id]').forEach((button) => {
                button.addEventListener('click', async () => {
                    const technician = technicians.find((candidate) => String(candidate.id) === String(button.dataset.searchTechnicianId));

                    if (!technician) return;

                    button.disabled = true;
                    button.textContent = 'Ajout...';
                    upsertTechnician(technician);
                    await refreshBookingOutputs({ fetchCalendar: true });
                    technicianSearchInput.value = '';
                    clearTechnicianSearch();
                    setTechnicianSearchStatus(`${technician.name} ajouté à la Sélection.`);
                });
            });
        };

        const searchTechnicians = async (query) => {
            const normalizedQuery = query.trim();

            if (normalizedQuery.length < 2) {
                clearTechnicianSearch();
                return;
            }

            if (!currentAnalysisPayload) {
                setTechnicianSearchStatus('Lance d’abord une analyse Cofrac ou manuelle.', 'error');
                return;
            }

            technicianSearchAbortController?.abort();
            technicianSearchAbortController = new AbortController();
            setTechnicianSearchStatus('Recherche en cours...');

            try {
                const response = await fetch(bookingTechnicianSearchUrl, {
                    method: 'POST',
                    signal: technicianSearchAbortController.signal,
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({
                        ...currentAnalysisPayload,
                        query: normalizedQuery,
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || 'Recherche technicien impossible.');
                }

                technicianSearchStatus.classList.add('hidden');
                renderTechnicianSearchResults(payload.technicians || []);
            } catch (error) {
                if (error.name !== 'AbortError') {
                    setTechnicianSearchStatus(error.message || 'Recherche technicien impossible.', 'error');
                }
            }
        };

        const bindBookingCrmCards = () => {
            bookingCrmCards.forEach((card) => {
                if (card.dataset.bound === '1') return;

                card.dataset.bound = '1';
                card.querySelectorAll('[data-crm-comments-trigger]').forEach((target) => {
                    const showComments = (event) => {
                        hideCrmAppointmentTooltip();
                        const box = target.getBoundingClientRect();
                        showCrmAppointmentTooltip(event.type === 'focus'
                            ? { clientX: box.left + box.width / 2, clientY: box.top }
                            : event, crmAppointmentById(card.dataset.crmId));
                        if (bookingCrmAppointmentTooltip?.style.display === 'block') {
                            bookingCrmCommentTooltipTarget = target;
                            target.setAttribute('aria-describedby', 'booking-crm-comments-tooltip');
                        }
                    };
                    target.addEventListener('mouseenter', showComments);
                    target.addEventListener('focus', showComments);
                    target.addEventListener('mousemove', (event) => {
                        if (bookingCrmAppointmentTooltip?.style.display === 'block') moveCrmAppointmentTooltip(event);
                    });
                    target.addEventListener('mouseleave', hideCrmAppointmentTooltip);
                    target.addEventListener('blur', hideCrmAppointmentTooltip);
                    target.addEventListener('keydown', (event) => {
                        if (event.key === 'Escape') hideCrmAppointmentTooltip();
                        if (['Enter', ' '].includes(event.key)) {
                            event.preventDefault();
                            card.click();
                        }
                    });
                });
                card.addEventListener('mouseleave', hideCrmAppointmentTooltip);
                card.addEventListener('click', (event) => {
                    if (event.target.closest('a, button')) return;

                    hideCrmAppointmentTooltip();

                    if (bookingConnectorsEnabled && card.dataset.hasCoordinates !== '1') {
                        openCrmAppointmentDetail(card.dataset.crmId);
                        setCrmDetailStatus('Coordonnées GPS absentes: corrige l’adresse puis enregistre pour relancer Mapbox.', 'error');
                        return;
                    }

                    analyzeCrmAppointment(card.dataset.crmId);
                });
                card.addEventListener('keydown', (event) => {
                    if (event.target !== card) return;
                    if (!['Enter', ' '].includes(event.key)) return;

                    event.preventDefault();
                    hideCrmAppointmentTooltip();

                    if (bookingConnectorsEnabled && card.dataset.hasCoordinates !== '1') {
                        openCrmAppointmentDetail(card.dataset.crmId);
                        setCrmDetailStatus('Coordonnées GPS absentes: corrige l’adresse puis enregistre pour relancer Mapbox.', 'error');
                        return;
                    }

                    analyzeCrmAppointment(card.dataset.crmId);
                });
            });

            bookingCrmGrid?.querySelectorAll('.crm-appointment-detail-button').forEach((button) => {
                if (button.dataset.bound === '1') return;

                button.dataset.bound = '1';
                button.addEventListener('click', (event) => {
                    event.stopPropagation();
                    hideCrmAppointmentTooltip();
                    openCrmAppointmentDetail(button.dataset.crmDetailId);
                });
            });
        };

        bindBookingCrmCards();
        updateNativeBookingCount();
        window.addEventListener('focus', refreshNativeBookingQueue);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') refreshNativeBookingQueue();
        });

        const bookingLotFilterStoragePrefix = 'techcalendar.planner.book.lot_filters.';
        const bookingLotDefaultStatusFilter = 'pending';
        const bookingLotAllowedStatusFilters = new Set([
            'all',
            bookingLotDefaultStatusFilter,
            'pending_only',
            'problem',
            'cancelled',
            'visited', 'rt_control', 'non_compliant', 'recontrol', 'report',
            'placed',
            'contact_processed',
        ]);

        const normalizeLotFilterValue = (value) => String(value || '').normalize('NFD').replace(/\p{M}/gu, '').trim().toLowerCase();
        const normalizeBookingLotStatusFilter = (value) => {
            const normalized = normalizeLotFilterValue(value);

            return bookingLotAllowedStatusFilters.has(normalized) ? normalized : bookingLotDefaultStatusFilter;
        };

        const bookingLotFilterStorageKey = (lotId) => `${bookingLotFilterStoragePrefix}${lotId}`;

        const readBookingLotFilters = (lotId) => {
            try {
                const parsed = JSON.parse(window.localStorage?.getItem(bookingLotFilterStorageKey(lotId)) || '{}');

                return parsed && typeof parsed === 'object' ? parsed : {};
            } catch (error) {
                return {};
            }
        };

        const writeBookingLotFilters = (lotId, filters) => {
            try {
                window.localStorage?.setItem(bookingLotFilterStorageKey(lotId), JSON.stringify(filters));
            } catch (error) {
                // Le stockage local améliore l'UX mais ne doit jamais bloquer la prise de RDV.
            }
        };

        const clearBookingLotFilters = (lotId) => {
            try {
                window.localStorage?.removeItem(bookingLotFilterStorageKey(lotId));
            } catch (error) {
                // Rien à faire si le stockage local est indisponible.
            }
        };

        const bookingLotFilterControls = (details) => ({
            search: details.querySelector('[data-lot-filter="search"]'),
            department: details.querySelector('[data-lot-filter="department"]'),
            status: details.querySelector('[data-lot-filter="status"]'),
            processing: details.querySelector('[data-lot-filter="processing"]'),
        });

        const currentBookingLotFilters = (details) => {
            const controls = bookingLotFilterControls(details);

            return {
                search: normalizeLotFilterValue(controls.search?.value),
                department: String(controls.department?.value || ''),
                status: normalizeBookingLotStatusFilter(controls.status?.value),
                processing: String(controls.processing?.value || ''),
            };
        };

        const applyBookingLotFilters = (details, { persist = true } = {}) => {
            const lotId = details.dataset.bookingLotId;
            const filters = currentBookingLotFilters(details);
            const rows = Array.from(details.querySelectorAll('.lot-appointment-row'));
            const summary = details.querySelector('.booking-lot-filter-summary');
            const emptyState = details.querySelector('.booking-lot-filter-empty');
            let visibleCount = 0;
            const totals = { department: new Map(), status: new Map(), processing: new Map() };
            const count = (map, key) => map.set(key, (map.get(key) || 0) + 1);

            rows.forEach((row) => {
                const rowSearch = normalizeLotFilterValue(row.dataset.lotFilterSearch);
                const rowDepartment = row.dataset.lotFilterDepartment || '';
                const rowStatus = row.dataset.lotFilterStatus || '';
                const rowProcessing = row.dataset.lotFilterProcessing || '';
                const matchesStatus = filters.status === 'all' || rowStatus === filters.status
                    || (filters.status === bookingLotDefaultStatusFilter && rowStatus === 'problem')
                    || (filters.status === 'pending_only' && rowStatus === 'pending');
                const search = !filters.search || rowSearch.includes(filters.search);
                const department = !filters.department || rowDepartment === filters.department;
                const modes = rowProcessing.split(' ').filter(Boolean);
                const processing = !filters.processing || modes.includes(filters.processing);
                const matches = search && department && matchesStatus && processing;
                if (search && matchesStatus && processing) {
                    count(totals.department, '');
                    if (rowDepartment) count(totals.department, rowDepartment);
                }
                if (search && department && processing) {
                    count(totals.status, 'all');
                    count(totals.status, rowStatus);
                    if (rowStatus === 'problem') count(totals.status, bookingLotDefaultStatusFilter);
                    if (rowStatus === 'pending') count(totals.status, 'pending_only');
                }
                if (search && department && matchesStatus) {
                    count(totals.processing, '');
                    modes.forEach(mode => count(totals.processing, mode));
                }

                row.hidden = !matches;
                row.classList.toggle('hidden', !matches);

                if (matches) {
                    visibleCount++;
                }
            });

            const controls = bookingLotFilterControls(details);
            for (const [field, counts] of Object.entries(totals)) {
                for (const option of controls[field]?.options || []) {
                    option.dataset.baseLabel ??= option.textContent;
                    option.textContent = `${option.dataset.baseLabel} (${counts.get(option.value) || 0})`;
                }
            }
            if (summary) {
                summary.textContent = `${visibleCount} dossier(s) affiché(s) sur ${rows.length}.`;
            }

            emptyState?.classList.toggle('hidden', visibleCount > 0);

            if (persist && lotId) {
                writeBookingLotFilters(lotId, filters);
            }
        };

        const hydrateBookingLotFilters = (details) => {
            const lotId = details.dataset.bookingLotId;
            const controls = bookingLotFilterControls(details);
            const filters = lotId ? readBookingLotFilters(lotId) : {};

            Object.entries(controls).forEach(([key, control]) => {
                if (!control) {
                    return;
                }

                if (key === 'status') {
                    control.value = normalizeBookingLotStatusFilter(filters[key]);

                    return;
                }

                if (filters[key] === undefined) {
                    return;
                }

                control.value = String(filters[key] || '');
            });

            applyBookingLotFilters(details, { persist: false });
        };

        document.querySelectorAll('.booking-lot-details').forEach((details) => {
            hydrateBookingLotFilters(details);

            const lotId = details.dataset.bookingLotId;
            const controls = bookingLotFilterControls(details);

            Object.values(controls).forEach((control) => {
                control?.addEventListener(control.matches('input') ? 'input' : 'change', () => {
                    applyBookingLotFilters(details);
                });
            });

            details.querySelector('.booking-lot-filter-reset')?.addEventListener('click', () => {
                Object.entries(controls).forEach(([key, control]) => {
                    if (control) {
                        control.value = key === 'status' ? bookingLotDefaultStatusFilter : '';
                    }
                });

                if (lotId) {
                    clearBookingLotFilters(lotId);
                }

                applyBookingLotFilters(details, { persist: false });
            });

            details.addEventListener('toggle', () => {
                if (details.open) {
                    applyBookingLotFilters(details, { persist: false });
                }
            });
        });

        document.querySelectorAll('.lot-appointment-book-button').forEach((button) => {
            button.addEventListener('click', () => analyzeLotAppointment(button.dataset.lotAppointmentId));
        });

        const setLotProcessingMode = (lotAppointmentId, mode) => {
            const button = lotBookButtonFor(lotAppointmentId);
            if (!button) return;

            button.dataset.processingMode = mode;
            button.disabled = !canBookLotMode(button, mode);
            button.textContent = mode === 'contact' ? 'Traiter le RDV téléphonique' : 'Placer le RDV';
            button.closest('[data-lot-appointment-row]')?.querySelector('.lot-processing-contact-help')
                ?.classList.toggle('hidden', mode !== 'contact');
        };

        document.querySelectorAll('.lot-processing-mode-select').forEach((select) => {
            setLotProcessingMode(select.dataset.lotAppointmentId, select.value);
            select.addEventListener('change', () => {
                setLotProcessingMode(select.dataset.lotAppointmentId, select.value);
            });
        });

        const lotContactModal = document.getElementById('booking-lot-contact-modal');
        const lotContactForm = document.getElementById('booking-lot-contact-form');
        const lotContactTitle = document.getElementById('booking_lot_contact_title');
        const lotContactSatisfaction = document.getElementById('booking_lot_contact_satisfaction');
        const lotContactComment = document.getElementById('booking_lot_contact_comment');
        const lotContactStatus = document.getElementById('booking_lot_contact_status');
        const lotContactSubmit = document.getElementById('booking-lot-contact-submit');
        let currentLotContactUrl = null;

        const updateLotContactSubmitState = (isSubmitting = false) => {
            if (!lotContactSubmit) return;

            if (isSubmitting) {
                lotContactSubmit.disabled = true;
                return;
            }

            lotContactSubmit.disabled = !currentLotContactUrl
                || !lotContactSatisfaction?.value
                || !lotContactComment?.value.trim();
        };

        const setLotContactStatus = (message, type = 'info') => {
            if (!lotContactStatus) return;

            lotContactStatus.textContent = message;
            lotContactStatus.style.color = type === 'error' ? '#be123c' : (type === 'success' ? '#15803d' : 'var(--gc-text-soft)');
            lotContactStatus.classList.remove('hidden');
        };

        const openLotContactModal = (button) => {
            currentLotContactUrl = button.dataset.contactUrl || null;
            if (lotContactTitle) {
                lotContactTitle.textContent = button.dataset.customerName || 'Dossier du lot';
            }
            if (lotContactSatisfaction) lotContactSatisfaction.value = '';
            if (lotContactComment) lotContactComment.value = '';
            lotContactStatus?.classList.add('hidden');
            updateLotContactSubmitState();
            lotContactModal?.classList.remove('hidden');
            lotContactModal?.classList.add('flex');
        };

        const closeLotContactModal = () => {
            if (lotContactForm.hidden) {
                window.location.reload();
                return;
            }
            if (lotContactSubmit?.dataset.busy) return;
            lotContactModal?.classList.add('hidden');
            lotContactModal?.classList.remove('flex');
            currentLotContactUrl = null;
            updateLotContactSubmitState();
        };

        document.getElementById('booking-lot-contact-close')?.addEventListener('click', closeLotContactModal);
        document.getElementById('booking-lot-contact-cancel')?.addEventListener('click', closeLotContactModal);
        lotContactSatisfaction?.addEventListener('change', () => updateLotContactSubmitState());
        lotContactComment?.addEventListener('input', () => updateLotContactSubmitState());

        lotContactForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (!currentLotContactUrl || lotContactSubmit?.disabled) {
                return;
            }

            if (!lotContactSatisfaction?.value || !lotContactComment?.value.trim()) {
                setLotContactStatus('Sélectionne un résultat et saisis un commentaire.', 'error');
                updateLotContactSubmitState();
                return;
            }

            updateLotContactSubmitState(true);
            lotContactSubmit.dataset.busy = '1';
            lotContactSubmit.textContent = 'Enregistrement...';
            setLotContactStatus('Enregistrement du traitement téléphonique...');

            try {
                const response = await fetch(currentLotContactUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({
                        contact_satisfaction: lotContactSatisfaction.value === '1',
                        contact_comment: lotContactComment.value.trim(),
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || Object.values(payload.errors || {})?.[0]?.[0] || 'Traitement téléphonique impossible.');
                }

                if (payload.global_plus && confirmationGlobalPlusCard) {
                    currentLotContactUrl = null;
                    lotContactForm.hidden = true;
                    document.getElementById('lot-contact-global-intro').textContent = 'Contact enregistré. Affectation Global+ : Samuel. Aucun envoi sans confirmation.';
                    document.getElementById('lot-contact-global').append(confirmationGlobalPlusCard);
                    configureConfirmationGlobalPlus(payload.global_plus);
                    if (payload.global_plus.can_create_global_plus) await openConfirmationGlobalPlusForm();
                    return;
                }
                setLotContactStatus(payload.message || 'Contact enregistré.', 'success');
                window.setTimeout(() => window.location.reload(), 550);
            } catch (error) {
                setLotContactStatus(error.message || 'Erreur réseau pendant l’enregistrement.', 'error');
            } finally {
                delete lotContactSubmit.dataset.busy;
                lotContactSubmit.textContent = 'Enregistrer le contact';
                updateLotContactSubmitState();
            }
        });

        bookingCrmSearch.addEventListener('input', () => {
            bookingCrmPage = 1;
            filterBookingCrmCards();
        });
        [bookingCrmCompany, bookingCrmSort].forEach(field => field.addEventListener('change', () => {
            bookingCrmPage = 1;
            filterBookingCrmCards();
        }));
        document.getElementById('booking-filters-reset').addEventListener('click', () => {
            bookingCrmSearch.value = ''; bookingCrmCompany.value = ''; bookingCrmSort.value = 'recent'; bookingCrmPage = 1;
            filterBookingCrmCards();
        });

        bookingSourceTabs.forEach((tab, index) => {
            tab.addEventListener('click', () => setBookingSourceMode(tab.dataset.bookingSource));
            tab.addEventListener('keydown', (event) => {
                const target = event.key === 'Home' ? 0 : event.key === 'End' ? bookingSourceTabs.length - 1
                    : event.key === 'ArrowRight' ? (index + 1) % bookingSourceTabs.length
                    : event.key === 'ArrowLeft' ? (index + bookingSourceTabs.length - 1) % bookingSourceTabs.length : null;
                if (target === null) return;
                event.preventDefault();
                bookingSourceTabs[target].focus();
                setBookingSourceMode(bookingSourceTabs[target].dataset.bookingSource);
            });
        });

        bookingCrmRefreshButton?.addEventListener('click', refreshBookingCrmAppointments);
        subscribeToExternalApiSync();
        if (bookingCrmRefreshButton?.dataset.apiState === 'syncing') {
            startExternalSyncPolling();
        }

        const initialMarRdv = @json($initialMymarRdvId ?? null);
        const initialLotAppointment = @json($initialLotAppointmentId ?? null);
        const initializeBookingSource = () => {
            window.TechCalendarBookingCompanies.renderOptions(bookingCrmCompany, bookingCrmAppointments);
            const params = new URLSearchParams(window.location?.search);
            setBookingSourceMode(initialMarRdv ? 'mymar' : bookingInitialCrmAppointmentId ? 'crm' : (initialLotAppointment > 0 || params.has('lot_q') || params.has('lot_page') ? 'lot' : storedBookingSourceMode()));
            if (Number.isSafeInteger(initialMarRdv) && initialMarRdv > 0) {
                void analyzeAppointment({ mymar_rdv_id: Number(initialMarRdv) }, 'replacement MAR');
            } else if (!bookingInitialCrmAppointmentId && Number.isSafeInteger(initialLotAppointment) && initialLotAppointment > 0) {
                void analyzeAppointment({ lot_appointment_id: initialLotAppointment }, 'RDV lot');
            }
        };
        // The deferred application module exposes the filtering helpers before DOMContentLoaded.
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeBookingSource, { once: true });
        } else {
            initializeBookingSource();
        }

        if (bookingInitialCrmAppointmentId) {
            const initialCard = Array.from(document.querySelectorAll('.crm-appointment-card'))
                .find((card) => card.dataset.crmId === bookingInitialCrmAppointmentId);

            if (initialCard) {
                initialCard.style.boxShadow = '0 0 0 3px rgba(216,194,122,0.42), 0 18px 40px rgba(49,66,76,0.14)';
                initialCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }

            window.setTimeout(() => analyzeCrmAppointment(bookingInitialCrmAppointmentId), 120);
        }

        bookingReplacementSearchForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            runBookingReplacementSearch();
        });

        bookingReplacementSearchReset?.addEventListener('click', () => {
            bookingReplacementSearchAbortController?.abort();
            if (bookingReplacementSearchQuery) bookingReplacementSearchQuery.value = '';
            if (bookingReplacementSearchDateFrom) bookingReplacementSearchDateFrom.value = '';
            if (bookingReplacementSearchDateTo) bookingReplacementSearchDateTo.value = '';
            if (bookingReplacementSearchStatusFilter) bookingReplacementSearchStatusFilter.value = 'all';
            bookingReplacementSearchResultEvents.clear();
            if (bookingReplacementSearchSummary) bookingReplacementSearchSummary.textContent = 'Aucune recherche lancée.';
            if (bookingReplacementSearchResults) {
                bookingReplacementSearchResults.innerHTML = '<div class="px-4 py-5 text-sm" style="color:var(--gc-text-soft);">Lance une recherche pour afficher les RDV ici.</div>';
            }
            setBookingReplacementSearchStatus('');
            window.TechCalendarForms?.refresh(bookingReplacementSearchForm);
        });

        bookingReplacementSearchResults?.addEventListener('click', (event) => {
            const viewButton = event.target.closest('[data-booking-replacement-view]');
            const replaceButton = event.target.closest('[data-booking-replacement-start]');

            if (!viewButton && !replaceButton) return;

            const appointmentId = viewButton?.dataset.bookingReplacementView || replaceButton?.dataset.bookingReplacementStart;
            const appointmentEvent = bookingReplacementSearchResultEvents.get(String(appointmentId));

            if (!appointmentEvent) return;

            if (viewButton) {
                openBookingAppointmentModal(appointmentEvent);
                return;
            }

            startReplacementWorkflow(appointmentId);
        });

        if (bookingInitialReplaceAppointmentId) {
            window.setTimeout(() => {
                startReplacementWorkflow(bookingInitialReplaceAppointmentId);
            }, 140);
        }

        technicianSearchInput.addEventListener('input', () => {
            window.clearTimeout(technicianSearchTimer);
            technicianSearchTimer = window.setTimeout(() => searchTechnicians(technicianSearchInput.value), 320);
        });

        technicianSelectAllButton.addEventListener('click', async () => {
            currentTechnicians.forEach((technician) => selectedTechnicianIds.add(String(technician.id)));
            await refreshBookingOutputs({ fetchCalendar: true });
        });

        document.getElementById('booking-confirmation-new').addEventListener('click', () => {
            const url = new URL(window.location.href);
            if (url.searchParams.has('lot_appointment_id')) {
                url.searchParams.delete('lot_appointment_id');
                if (!url.searchParams.has('lot_page')) url.searchParams.set('lot_page', '1');
                window.location.assign(url.href);
                return;
            }
            window.location.reload();
        });

        confirmationGlobalPlusOpen?.addEventListener('click', openConfirmationGlobalPlusForm);
        confirmationGlobalPlusInstaller?.addEventListener('change', fillConfirmationGlobalPlusInstallerFieldsFromSelection);
        confirmationGlobalPlusSyncDocuments?.addEventListener('click', syncConfirmationGlobalPlusDocuments);
        confirmationGlobalPlusForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            await submitConfirmationGlobalPlusCreate();
        });
        confirmationGlobalPlusForm?.addEventListener('input', updateConfirmationGlobalPlusSubmit);
        confirmationGlobalPlusForm?.addEventListener('change', updateConfirmationGlobalPlusSubmit);

        confirmationMailToggle?.addEventListener('click', () => {
            const isHidden = confirmationMailPanel?.classList.toggle('hidden');
            confirmationMailToggle.textContent = isHidden ? 'Préparer un mail' : 'Masquer le mail';

            if (!isHidden) {
                updateBookingMailDelivery(confirmationMailAppointmentId);
                confirmationMailRecipient?.focus();
                scheduleConfirmationMailPreview(0);
            }
        });

        confirmationMailTemplate?.addEventListener('change', () => {
            if (confirmationMailSent) return;

            populateConfirmationMailFromTemplate();
        });

        [confirmationMailSubject, confirmationMailBody].forEach((input) => {
            input?.addEventListener('input', () => {
                if (!confirmationMailSent) {
                    scheduleConfirmationMailPreview();
                }
            });
        });

        confirmationMailForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (confirmationMailSent || !confirmationMailAppointmentId) return;

            const recipientEmail = confirmationMailRecipient.value.trim();
            const subject = confirmationMailSubject.value.trim();
            const markdownBody = confirmationMailBody.value.trim();

            if (!recipientEmail || !subject || !markdownBody) {
                setConfirmationMailStatus('Renseigne le destinataire, le sujet et le contenu.', 'error');
                return;
            }

            confirmationMailSend.disabled = true;
            confirmationMailSend.textContent = 'Envoi...';
            setConfirmationMailStatus('Envoi du mail en cours...');

            try {
                const response = await fetch(confirmationMailUrl(bookingMailSendUrlTemplate, confirmationMailAppointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({
                        mail_template_id: confirmationMailTemplate ? Number(confirmationMailTemplate.value || 0) || null : null,
                        recipient_email: recipientEmail,
                        subject,
                        markdown_body: markdownBody,
                    }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : payload?.message;
                    throw new Error(firstError || 'Envoi impossible.');
                }

                confirmationMailSent = true;
                setConfirmationMailFieldsDisabled(true);
                setConfirmationMailStatus(payload.message || 'Demande d’envoi enregistrée.', 'success');
                confirmationMailSend.textContent = 'Demande enregistrée';
                updateBookingMailDelivery(confirmationMailAppointmentId, payload.messages);
            } catch (error) {
                confirmationMailSend.disabled = false;
                confirmationMailSend.textContent = 'Envoyer le mail';
                setConfirmationMailStatus(error.message || 'Envoi impossible.', 'error');
            }
        });

        document.getElementById('manual-booking-toggle').addEventListener('click', () => {
            manualBookingSection.classList.toggle('hidden');
            if (!manualBookingSection.classList.contains('hidden')) {
                initManualAddressAutocomplete();
                document.getElementById('manual_last_name').focus();
            }
        });

        document.getElementById('manual-booking-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            clearManualStatus();

            const submitButton = document.getElementById('manual-booking-submit');
            const manualPayload = manualAppointmentPayload();

            if (!manualPayload.department_code || !manualPayload.latitude || !manualPayload.longitude) {
                setManualStatus('Sélectionne une adresse Mapbox pour récupérer le département et les coordonnées.', 'error');
                return;
            }

            submitButton.disabled = true;
            submitButton.textContent = 'Recherche...';

            try {
                const analyzed = await analyzeAppointment({ manual_appointment: manualPayload }, 'RDV manuel');
                if (analyzed) {
                    setManualStatus('Recherche lancée.');
                }
            } finally {
                submitButton.disabled = false;
                submitButton.textContent = 'Trouver un technicien';
            }
        });

        document.getElementById('booking-modal-close').addEventListener('click', closeBookingAppointmentModal);
        bookingAppointmentModal.addEventListener('click', (event) => {
            if (event.target === bookingAppointmentModal) closeBookingAppointmentModal();
        });
        document.getElementById('booking-crm-detail-close')?.addEventListener('click', closeCrmAppointmentDetail);
        bookingCrmDetailModal?.addEventListener('click', (event) => {
            if (event.target === bookingCrmDetailModal) closeCrmAppointmentDetail();
        });
        bookingCrmDetailForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            await saveCrmAppointmentDetail();
        });
        bookingCrmDetailComment?.addEventListener('input', updateCrmDetailCommentButtonVisibility);
        bookingCrmProblemType?.addEventListener('change', () => syncProblemRecallFields(
            bookingCrmProblemType,
            bookingCrmProblemRecallFields,
            bookingCrmProblemRecallDate,
            bookingCrmProblemRecallTime,
        ));
        bookingProblemType?.addEventListener('change', () => syncProblemRecallFields(
            bookingProblemType,
            bookingProblemRecallFields,
            bookingProblemRecallDate,
            bookingProblemRecallTime,
        ));
        bookingCrmDetailSaveComment?.addEventListener('click', saveCrmAppointmentComment);

        bookingCrmDetailProblem?.addEventListener('click', async () => {
            if (!currentCrmDetailAppointmentId || bookingCrmDetailProblem.disabled) return;

            let problemPayload = null;
            try {
                problemPayload = problemPayloadFromFields(
                    bookingCrmProblemComment,
                    bookingCrmProblemType,
                    bookingCrmProblemRecallDate,
                    bookingCrmProblemRecallTime,
                );
            } catch (error) {
                setCrmDetailStatus(error.message || 'Signalement impossible.', 'error');
                return;
            }

            setCrmDetailProblemSaving(true);
            setCrmDetailStatus('Signalement du problème RDV...');

            try {
                const response = await fetch(
                    bookingCrmProblemUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(currentCrmDetailAppointmentId)),
                    {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': bookingCsrfToken,
                        },
                        body: JSON.stringify(problemPayload),
                    },
                );
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Impossible de déclarer le problème RDV.');
                }

                renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);
                if (currentAppointmentRequest?.id === currentCrmDetailAppointmentId) {
                    clearBookingAnalysisContext();
                }
                resetProblemSection(
                    bookingCrmProblemSection,
                    bookingCrmProblemComment,
                    bookingCrmProblemType,
                    bookingCrmProblemRecallFields,
                    bookingCrmProblemRecallDate,
                    bookingCrmProblemRecallTime,
                );
                updateCrmDetailCommentButtonVisibility();
                setCrmDetailStatus(payload.message || 'Problème RDV déclaré.', 'success');
                window.setTimeout(() => closeCrmAppointmentDetail(), 650);
            } catch (error) {
                setCrmDetailStatus(error.message || 'Impossible de déclarer le problème RDV.', 'error');
            } finally {
                setCrmDetailProblemSaving(false);
            }
        });

        bookingCrmDetailRefreshDocuments?.addEventListener('click', async () => {
            if (!currentCrmDetailAppointmentId || bookingCrmDetailRefreshDocuments.disabled) return;

            bookingCrmDetailRefreshDocuments.disabled = true;
            bookingCrmDetailRefreshDocuments.textContent = 'Mise à jour...';
            setBookingCrmDetailDocumentsStatus('Actualisation du dossier en cours...');

            try {
                const response = await fetch(
                    bookingCrmRefreshOneUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(currentCrmDetailAppointmentId)),
                    {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': bookingCsrfToken,
                        },
                    },
                );
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Mise à jour Cofrac impossible.');
                }

                renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);
                currentCrmDetailAppointmentId = payload.appointment?.id || currentCrmDetailAppointmentId;
                renderExternalComments(payload.appointment?.comments || [], 'booking_crm_detail_comments', 'booking_crm_detail_comments_count');
                renderCrmDetailDocuments(payload.appointment?.documents || []);
                setBookingCrmDetailDocumentsStatus(payload.message || 'Documents mis à jour.', 'success');
            } catch (error) {
                setBookingCrmDetailDocumentsStatus(error.message || 'Mise à jour Cofrac impossible.', 'error');
            } finally {
                bookingCrmDetailRefreshDocuments.disabled = false;
                bookingCrmDetailRefreshDocuments.textContent = 'Mettre à jour';
            }
        });

        bookingDetailRefreshDocuments?.addEventListener('click', async () => {
            const appointmentId = document.getElementById('booking_detail_appointment_id').value;

            if (!appointmentId || bookingDetailRefreshDocuments.disabled) return;

            bookingDetailRefreshDocuments.disabled = true;
            bookingDetailRefreshDocuments.textContent = 'Mise à jour...';
            setBookingDetailDocumentsStatus('Vérification du dossier Cofrac en cours...');

            try {
                const response = await fetch(bookingAppointmentRefreshUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Mise à jour Cofrac impossible.');
                }

                const documents = payload.documents || [];
                const comments = payload.comments || [];
                selectedCalendarEvent?.setExtendedProp('documents', documents);
                selectedCalendarEvent?.setExtendedProp('comments', comments);
                renderExternalComments(comments, 'booking_detail_comments', 'booking_detail_comments_count');
                renderBookingDetailDocuments(documents);
                setBookingDetailDocumentsStatus(payload.message || 'Documents mis à jour.', 'success');
            } catch (error) {
                setBookingDetailDocumentsStatus(error.message || 'Mise à jour Cofrac impossible.', 'error');
            } finally {
                bookingDetailRefreshDocuments.disabled = false;
                bookingDetailRefreshDocuments.textContent = 'Mettre à jour';
            }
        });

        bookingDetailComment?.addEventListener('input', updateBookingDetailCommentButtonVisibility);

        bookingSaveComment?.addEventListener('click', async () => {
            const appointmentId = document.getElementById('booking_detail_appointment_id').value;
            const crmAppointmentId = document.getElementById('booking_detail_crm_id').value;
            const comment = document.getElementById('booking_detail_comment').value;
            const isPendingCoffracComment = !appointmentId && isPendingDossierId(crmAppointmentId);

            if (!appointmentId && !isPendingCoffracComment) return;

            setBookingDetailCommentSaving(true);

            try {
                const commentUrl = isPendingCoffracComment
                    ? bookingCrmUpdateUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(crmAppointmentId))
                    : bookingCommentUrlTemplate.replace('__APPOINTMENT__', appointmentId);
                const response = await fetch(commentUrl, {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify({ comment }),
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors)[0][0] : 'Enregistrement impossible.';
                    throw new Error(firstError);
                }

                const savedComment = payload.comment || payload.appointment?.comment || comment;

                selectedCalendarEvent?.setExtendedProp('comment', savedComment);
                bookingInitialDetailComment = savedComment;

                if (isPendingCoffracComment) {
                    renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);

                    if (currentAppointmentRequest?.id === crmAppointmentId) {
                        currentAppointmentRequest.comment = savedComment;
                    }
                }

                updateBookingDetailCommentButtonVisibility();
                showDetailStatus('Commentaire enregistré.');
            } catch (error) {
                showDetailStatus(error.message || 'Enregistrement impossible.', 'error');
            } finally {
                setBookingDetailCommentSaving(false);
            }
        });

        document.getElementById('booking-problem-appointment-btn').addEventListener('click', async () => {
            const appointmentId = document.getElementById('booking_detail_appointment_id').value;
            const crmAppointmentId = document.getElementById('booking_detail_crm_id').value;
            const button = document.getElementById('booking-problem-appointment-btn');
            const isPendingCoffracProblem = !appointmentId && isPendingDossierId(crmAppointmentId);

            if (!appointmentId && !isPendingCoffracProblem) return;

            let problemPayload = null;
            try {
                problemPayload = problemPayloadFromFields(
                    bookingProblemComment,
                    bookingProblemType,
                    bookingProblemRecallDate,
                    bookingProblemRecallTime,
                );
            } catch (error) {
                showDetailStatus(error.message || 'Signalement impossible.', 'error');
                return;
            }

            button.disabled = true;
            button.textContent = 'Signalement...';

            try {
                const problemUrl = isPendingCoffracProblem
                    ? bookingCrmProblemUrlTemplate.replace('__CRM_APPOINTMENT__', encodeURIComponent(crmAppointmentId))
                    : bookingProblemUrlTemplate.replace('__APPOINTMENT__', appointmentId);
                const response = await fetch(problemUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify(problemPayload),
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors)[0][0] : payload.message || 'Signalement impossible.';
                    throw new Error(firstError);
                }

                if (isPendingCoffracProblem) {
                    renderBookingCrmAppointments(payload.appointments || bookingCrmAppointments, payload.coffrac_api_status || null);

                    if (currentAppointmentRequest?.id === crmAppointmentId) {
                        clearBookingAnalysisContext();
                    }

                    closeBookingAppointmentModal();
                    showFeedback(payload.message || 'Problème RDV déclaré dans Cofrac.');
                    return;
                }

                if (selectedCalendarEvent) {
                    selectedCalendarEvent.setExtendedProp('comment', payload.comment || problemPayload.comment);
                    selectedCalendarEvent.setExtendedProp('status', payload.status || 'problem');
                    selectedCalendarEvent.setExtendedProp('problem_reported_at', payload.problem_reported_at || new Date().toISOString());
                    selectedCalendarEvent.setExtendedProp('problem_type', payload.problem_type || problemPayload.problem_type);
                    selectedCalendarEvent.setExtendedProp('recall_date', payload.recall_date || problemPayload.recall_date);
                    selectedCalendarEvent.setExtendedProp('recall_time', payload.recall_time || problemPayload.recall_time);
                    selectedCalendarEvent.setProp('backgroundColor', '#fff7ed');
                    selectedCalendarEvent.setProp('borderColor', '#f97316');
                    selectedCalendarEvent.setProp('textColor', '#9a3412');
                    if (bookingForcePlacementEnabled) {
                        const removedId = String(selectedCalendarEvent.id);
                        currentCalendarEvents = currentCalendarEvents.filter(event => String(event.id) !== removedId);
                        selectedCalendarEvent.remove();
                        if (lastCalendarDateInfo) void refreshCalendarWindow(lastCalendarDateInfo, { force: true });
                    }
                }

                bookingInitialDetailComment = payload.comment || problemPayload.comment;
                resetProblemSection(
                    bookingProblemSection,
                    bookingProblemComment,
                    bookingProblemType,
                    bookingProblemRecallFields,
                    bookingProblemRecallDate,
                    bookingProblemRecallTime,
                );
                updateBookingDetailCommentButtonVisibility();
                showDetailStatus('Problème RDV déclaré.');
            } catch (error) {
                showDetailStatus(error.message || 'Signalement impossible.', 'error');
            } finally {
                button.disabled = false;
                button.textContent = 'Déclarer le problème RDV';
            }
        });

        document.getElementById('booking-place-alongside-btn')?.addEventListener('click', () => {
            if (!currentAppointmentRequest || !selectedCalendarEvent || selectedCalendarEvent.extendedProps?.is_suggestion) return;
            const technician = technicianById(selectedCalendarEvent.extendedProps?.technician_id);
            if (!technician) return;
            const startsAt = new Date(selectedCalendarEvent.start);
            openBookingAppointmentModal({
                id: `calendar-draft-${Date.now()}`, title: `Placement | ${technician.name}`,
                start: startsAt, end: addMinutes(startsAt, requestDurationMinutes()),
                extendedProps: draftPropsForTechnician(technician, startsAt),
            });
        });

        let bookingPlacementBusy = false;
        const placeSelectedAppointment = async (forced = false, manual = null) => {
            if (bookingPlacementBusy || !(manual?.event || selectedCalendarEvent)?.extendedProps?.is_suggestion) return;
            const button = manual?.button || document.getElementById('booking-confirm-suggestion-btn');
            const forceButton = manual ? null : document.getElementById('booking-force-placement-btn');
            const reportStatus = manual?.status || showDetailStatus;
            const confirmedEvent = manual?.event || selectedCalendarEvent;
            const requestSnapshot = currentAppointmentRequest;
            const serviceSelectWrap = document.getElementById('booking_detail_service_select_wrap');
            const serviceSelect = document.getElementById('booking_detail_service_select');
            const lotAliasSelectWrap = document.getElementById('booking_detail_lot_alias_select_wrap');
            const lotAliasSelect = document.getElementById('booking_detail_lot_alias_select');
            const payload = {
                ...(currentAnalysisPayload || { crm_appointment_id: document.getElementById('booking_detail_crm_id').value }),
                ...(manual?.values || { technician_id: document.getElementById('booking_detail_technician_id').value,
                    starts_at: document.getElementById('booking_detail_starts_at').value,
                    duration_minutes: document.getElementById('booking_detail_duration').value,
                    comment: document.getElementById('booking_detail_comment').value }),
                ...(currentAppointmentRequest?.reschedule_context ? { reschedule_context: currentAppointmentRequest.reschedule_context } : {}),
            };

            if (!manual && !serviceSelectWrap.classList.contains('hidden')) {
                if (!serviceSelect.value) {
                    reportStatus('Choisis une prestation avant de valider ce RDV Cofrac.', 'error');
                    serviceSelect.focus();
                    return;
                }

                payload.crm_service_id = Number(serviceSelect.value);
            }

            if (!manual && !lotAliasSelectWrap?.classList.contains('hidden') && lotAliasSelect?.value) {
                payload.lot_service_alias_id = Number(lotAliasSelect.value);
            }

            // An earlier confirmation must never be reused by a normal placement.
            delete payload.force_placement;
            delete payload.force_confirmed;
            if (!payload.technician_id || !window.TechCalendarDateTime.parseAppointmentDate(payload.starts_at)
                || !Number.isInteger(Number(payload.duration_minutes)) || Number(payload.duration_minutes) < 30 || Number(payload.duration_minutes) > 480) {
                reportStatus('Choisis un technicien, une date et une durée de 30 à 480 minutes.', 'error');
                return;
            }

            payload.starts_at = window.TechCalendarDateTime.serializeAppointmentInput(payload.starts_at);
            bookingPlacementBusy = true;
            button.disabled = true;
            if (forceButton) forceButton.disabled = true;

            try {
                if (requestSnapshot?.is_mymar) {
                    if (forced || !window.CofracMymarActions) return;
                    button.textContent = 'Confirmation MYMAR…';
                    const replacing = Number.isSafeInteger(requestSnapshot.mymar_rdv_id);
                    const result = await window.CofracMymarActions[replacing ? 'reschedule' : 'place']({
                        ...(replacing ? { rdv_id: requestSnapshot.mymar_rdv_id } : {}), dossier_id: requestSnapshot.mymar_dossier_id,
                        expected_revision: requestSnapshot.expected_revision, technician_id: Number(payload.technician_id),
                        starts_at: payload.starts_at, duration_minutes: Number(payload.duration_minutes) });
                    if (manual) manual.close(); else closeBookingAppointmentModal();
                    if (result?.confirmed) {
                        if (replacing) bookingCalendar?.getEventById(`mymar:${requestSnapshot.mymar_rdv_id}`)?.remove();
                        bookingCalendar?.addEvent({ id: `mymar:${result.source_result.rdv_id}`, title: confirmedEvent.title,
                            start: result.source_result.starts_at, end: addMinutes(new Date(result.source_result.starts_at), result.source_result.duration_minutes),
                            editable: false, extendedProps: { ...confirmedEvent.extendedProps, is_suggestion: false, is_mymar: true,
                                source_rdv_id: result.source_result.rdv_id, visit_phase: 'after_works', can_reschedule: true,
                                service_label: 'MAR après travaux', observation_only: true, read_only: true,
                                synced_at: new Date().toISOString(), cache_state: 'observing',
                                availability_guard_enabled: true, duration_minutes: result.source_result.duration_minutes } });
                        showFeedback(result.message);
                    }
                    return;
                }
                if (forced) {
                    if (!bookingForcePlacementEnabled) return;
                    const accepted = await window.TechCalendarBookingForce?.confirm({
                        technician: technicianById(payload.technician_id)?.name || confirmedEvent.extendedProps.technician_name,
                        date: formatDateTimeForConfirmation(payload.starts_at),
                        customer: confirmedEvent.extendedProps.customer_name, address: confirmedEvent.extendedProps.address,
                    });
                    if (!accepted) {
                        reportStatus('Placement forcé annulé. Aucun rendez-vous modifié.');
                        return;
                    }
                    if ((!manual && selectedCalendarEvent !== confirmedEvent) || currentAppointmentRequest !== requestSnapshot) {
                        reportStatus('Le dossier sélectionné a changé. Rouvrez le formulaire.', 'error');
                        return;
                    }
                    payload.force_placement = true;
                    payload.force_confirmed = true;
                }
                button.textContent = 'Validation...';
                const response = await fetch(bookingStoreUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': bookingCsrfToken,
                    },
                    body: JSON.stringify(payload),
                });
                const data = await window.TechCalendarHttp.readJson(response);

                if (!response.ok) {
                    manual?.conflict(data);
                    const firstError = data?.errors ? Object.values(data.errors)[0][0] : data.message || (bookingIsReplacementMode ? 'Replacement impossible.' : 'Création impossible.');
                    throw new Error(firstError);
                }

                if (manual) manual.close(); else closeBookingAppointmentModal();
                if (!bookingConnectorsEnabled && payload.crm_appointment_id) {
                    renderBookingCrmAppointments(bookingCrmAppointments.filter((row) => row.id !== payload.crm_appointment_id), null, { skipCountRefresh: true });
                }
                document.dispatchEvent(new CustomEvent('techcalendar:booking-pending-changed'));
                const paired = await window.TechCalendarLinkedLotBooking?.(data.linked_lot_offer);
                if (paired?.appointment_id) data.linked_appointment_id = paired.appointment_id;
                showPlacementConfirmation(data, payload, confirmedEvent);
            } catch (error) {
                reportStatus(error.message || (bookingIsReplacementMode ? 'Replacement impossible.' : 'Création impossible.'), 'error');
            } finally {
                bookingPlacementBusy = false;
                button.disabled = false;
                if (forceButton) forceButton.disabled = false;
                button.textContent = bookingConfirmSuggestionLabel();
            }
        };
        document.getElementById('booking-confirm-suggestion-btn').addEventListener('click', () => placeSelectedAppointment(false));
        document.getElementById('booking-force-placement-btn')?.addEventListener('click', () => placeSelectedAppointment(true));

        window.addEventListener('techcalendar:layout-resized', () => {
            bookingMap?.resize();
            detailMap?.resize();
            bookingCalendar?.updateSize();
        });
    </script>
</x-layouts.app>
