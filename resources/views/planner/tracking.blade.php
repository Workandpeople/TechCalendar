<x-layouts.app>
    @php
        $coffracSyncStatus = $coffracSyncStatus ?? [
            'state' => 'unavailable',
            'label' => 'Statut Cofrac indisponible',
            'detail' => '',
            'progress' => 100,
            'stage' => '',
        ];
        $coffracSyncIsRunning = ($coffracSyncStatus['state'] ?? null) === 'syncing';
    @endphp

    <div class="space-y-6">
        <x-workspace-heading :title="$title ?? 'Les RDV'" :eyebrow="$section ?? 'Planning'" description="Sélectionnez vos techniciens, puis consultez leurs rendez-vous en calendrier ou en liste. Ouvrez un RDV pour le consulter ou le modifier." />
        @include('planner.partials.absence-block-modal')

        <section class="gc-card p-5">
            <div class="mb-4 flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
                <div>
                    <h2 class="gc-workspace-section-title text-lg font-semibold" style="color:var(--gc-text);"><x-nav-icon name="users" />Techniciens</h2>
                    <p class="text-sm" style="color:var(--gc-text-soft);">Filtre puis coche les techniciens à afficher dans le calendrier.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button id="select-visible-techs" type="button" class="gc-btn-soft">Cocher les visibles</button>
                    <button id="clear-selected-techs" type="button" class="gc-btn-soft">Tout décocher</button>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_220px]">
                <div>
                    <label class="gc-label" for="technician_filter">Recherche</label>
                    <input id="technician_filter" type="search" class="gc-input" placeholder="Nom, prénom, téléphone ou adresse" autocomplete="off" />
                </div>
                <div class="flex h-[42px] items-center justify-between gap-3 self-end rounded-lg border px-4" style="border-color:var(--gc-border);background:var(--gc-accent-soft);">
                    <div class="text-xs uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Sélection</div>
                    <div class="text-xl font-semibold whitespace-nowrap" style="color:var(--gc-text);"><span id="selected-tech-count">0</span> tech(s)</div>
                </div>
            </div>

            <div id="technician-list" class="mt-4 grid max-h-96 grid-cols-1 gap-3 overflow-y-auto pr-1 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($technicians as $technician)
                    @php
                        $departmentCodes = $technician->assigned_department_codes ?: '--';
                        $technicianLabel = $technician->full_name_with_departments;
                    @endphp
                    <label
                        class="technician-card flex cursor-pointer items-center gap-3 rounded-xl border p-3 transition hover:bg-[color:var(--gc-accent-soft)]"
                        style="border-color:var(--gc-border);"
                        data-search="{{ str($technicianLabel.' '.$technician->phone.' '.$technician->address.' '.$departmentCodes)->lower() }}"
                    >
                        <input
                            type="checkbox"
                            class="gc-check technician-checkbox"
                            value="{{ $technician->id }}"
                            data-name="{{ $technicianLabel }}"
                        />
                        <span class="min-w-0 font-medium" style="color:var(--gc-text);">
                            {{ $technicianLabel }}
                        </span>
                    </label>
                @endforeach
            </div>
        </section>

        <section class="gc-card p-5">
            <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="gc-workspace-section-title text-lg font-semibold" style="color:var(--gc-text);"><x-nav-icon name="planning" />Rendez-vous des techniciens sélectionnés</h2>
                    <p id="calendar-helper" class="text-sm" style="color:var(--gc-text-soft);">Coche au moins un technicien pour afficher ses rendez-vous.</p>
                </div>
                @unless(config('crm.v2_enabled'))
                <div class="flex flex-col items-start gap-2 sm:flex-row sm:items-center lg:justify-end">
                    <button
                        id="tracking-coffrac-placed-refresh"
                        type="button"
                        class="gc-btn-primary inline-flex items-center gap-2 whitespace-nowrap"
                        data-refresh-url="{{ $refreshPlacedCoffracUrl }}"
                        data-status-url="{{ $refreshPlacedCoffracStatusUrl }}"
                        @disabled($coffracSyncIsRunning)
                    >
                        <span
                            data-tracking-coffrac-refresh-spinner
                            class="{{ $coffracSyncIsRunning ? '' : 'hidden' }} h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"
                            aria-hidden="true"
                        ></span>
                        <span data-tracking-coffrac-refresh-label>
                            {{ $coffracSyncIsRunning ? 'Synchronisation en cours...' : 'Récupérer les RDV Cofrac placés' }}
                        </span>
                    </button>
                    <span
                        id="tracking-coffrac-placed-refresh-status"
                        class="{{ $coffracSyncIsRunning ? '' : 'hidden' }} text-sm"
                        style="color:var(--gc-text-soft);"
                    >{{ $coffracSyncIsRunning ? ($coffracSyncStatus['stage'] ?? 'Synchronisation Cofrac en cours...') : '' }}</span>
                </div>
                @endunless
            </div>

            <div id="calendar-legend" class="mb-4 flex flex-wrap gap-2"></div>

            <div class="mb-4 rounded-xl border p-4" style="border-color:var(--gc-border);background:var(--gc-accent-soft);">
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(220px,280px)_auto] lg:items-end">
                    <div>
                        <label class="gc-label" for="tracking_service_filter">Prestation</label>
                        <select id="tracking_service_filter" class="gc-input">
                            <option value="">Toutes les prestations</option>
                            @foreach ($services as $service)
                                <option value="{{ $service->id }}" data-type="{{ $service->type }}">{{ $service->display_type }} - {{ $service->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if (!config('crm.v2_enabled'))
                    <div>
                        <label class="gc-label" for="tracking_status_filter">État du RDV</label>
                        <select id="tracking_status_filter" class="gc-input">
                            <option value="all">Tous les RDV</option>
                            <option value="active">RDV planifiés uniquement</option>
                            <option value="problem">Problèmes uniquement</option>
                        </select>
                    </div>
                    @endif
                    <button id="tracking-reset-filters" type="button" class="gc-btn-soft">Réinitialiser</button>
                </div>
            </div>

@if(config('crm.v2_enabled'))
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="inline-flex gap-2" role="group" aria-label="Affichage des rendez-vous">
            <button id="tracking-view-calendar" type="button" class="gc-btn-primary" aria-pressed="true">Calendrier</button>
            <button id="tracking-view-list" type="button" class="gc-btn-soft" aria-pressed="false">Liste</button>
        </div>
        <p class="text-xs text-slate-500">Les RDV historiques restent consultables, sans bloquer les disponibilités.</p>
    </div>
    @include('planner.partials.tracking-list')
@endif
<div id="tracking-calendar-panel" class="relative min-h-[780px]">

                @include('planner.partials.mymar-observation', ['mymarBannerId' => 'tracking-mymar-status'])
                <div id="tracking-calendar"></div>
                <div id="tracking-calendar-loading" class="absolute inset-0 z-10 hidden items-start justify-center rounded-xl bg-white/85 px-4 pt-24 backdrop-blur-sm">
                    <div class="w-full max-w-md rounded-2xl border bg-white p-5 shadow-lg" style="border-color:var(--gc-border);">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <p id="tracking-calendar-loading-title" class="text-sm font-semibold" style="color:var(--gc-text);">Chargement du calendrier</p>
                                <p id="tracking-calendar-loading-detail" class="mt-1 text-xs" style="color:var(--gc-text-soft);">Préparation des paquets...</p>
                            </div>
                            <div class="h-9 w-9 shrink-0 animate-spin rounded-full border-4 border-[color:var(--gc-accent-soft)] border-t-[color:var(--gc-primary)]"></div>
                        </div>
                        <div class="mt-4 h-2 overflow-hidden rounded-full" style="background:var(--gc-accent-soft);">
                            <div id="tracking-calendar-progress-bar" class="h-full rounded-full transition-all duration-200" style="width:0%;background:var(--gc-primary);"></div>
                        </div>
                    </div>
                </div>
            </div>

        </section>
    </div>

    <div id="tracking-appointment-modal" class="gc-modal hidden">
        <div class="gc-modal-panel gc-appointment-modal-panel">
            <div class="gc-appointment-modal-header">
                <div>
                    <p class="text-sm" style="color:var(--gc-text-soft);">Rendez-vous</p>
                    <h2 id="tracking_detail_service" class="text-lg font-semibold" style="color:var(--gc-text);"></h2>
                    @can('viewAny', \App\Models\Dossier::class)
                        <a id="tracking-detail-dossier" class="mt-2 hidden text-sm font-semibold underline">Ouvrir le dossier complet</a>
                        <a id="tracking-detail-post-visit" class="mt-2 ml-3 hidden text-sm font-semibold underline">Documents de visite et rapports</a>
                    @endcan
                </div>
                <div class="gc-appointment-modal-actions">
                    @if(config('crm.v2_enabled'))
                        <button type="button" id="tracking-quick-reschedule" class="gc-btn-warning" hidden>Replacer rapidement</button>
                        <button type="button" id="tracking-delete-appointment" class="gc-btn-danger" hidden>Supprimer le RDV</button>
                        <button type="button" id="tracking-open-edit" class="gc-btn-primary">Modifier le RDV / horaire</button>
                    @endif
                    <button type="button" id="tracking-detail-close" class="gc-btn-secondary">Fermer</button>
                    <p id="tracking-delete-status" role="status" class="text-xs text-rose-700"></p>
                </div>
            </div>

            <div class="gc-appointment-modal-body">
                <section class="gc-appointment-modal-map-pane gc-appointment-section">
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-medium" style="color:var(--gc-text);">Trajet</p>
                            <p id="tracking_route_origin" class="text-xs" style="color:var(--gc-text-soft);"></p>
                        </div>
                    </div>
                    <div id="tracking-detail-map" class="gc-appointment-modal-map overflow-hidden rounded-xl border" style="border-color:var(--gc-border);"></div>
                    <div id="tracking_route_summary" class="mt-3 rounded-lg px-3 py-2 text-sm" style="background:var(--gc-accent-soft);color:var(--gc-text);"></div>
                    <div id="tracking_day_route_summary" class="mt-3 rounded-lg border px-3 py-3 text-sm" style="border-color:var(--gc-border);background:#ffffff;color:var(--gc-text);"></div>
                </section>

                <section class="gc-appointment-modal-info-pane space-y-4">
                    <section class="gc-appointment-section">
                        <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="appointments" />Informations du RDV</h3>
                        <dl class="gc-appointment-info-grid mt-4">
                            <div>
                                <dt>Technicien</dt>
                                <dd id="tracking_detail_technician"></dd>
                            </div>
                            <div>
                                <dt>Client</dt>
                                <dd id="tracking_detail_customer"></dd>
                            </div>
                            <div>
                                <dt>Téléphone client</dt>
                                <dd id="tracking_detail_customer_phone"></dd>
                            </div>
                            <div>
                                <dt>Durée</dt>
                                <dd id="tracking_detail_duration"></dd>
                            </div>
                            <div>
                                <dt>Début</dt>
                                <dd id="tracking_detail_start"></dd>
                            </div>
                            <div>
                                <dt>Fin</dt>
                                <dd id="tracking_detail_end"></dd>
                            </div>
                            <div>
                                <dt>Créé par</dt>
                                <dd id="tracking_detail_created_by"></dd>
                            </div>
                            <div>
                                <dt>Adresse</dt>
                                <dd id="tracking_detail_address"></dd>
                            </div>
                        </dl>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="gc-workspace-section-title gc-appointment-section-title"><x-nav-icon name="services" />Connecteurs</h3>
                                <p id="tracking_connector_summary" class="gc-appointment-section-subtitle"></p>
                            </div>
                            <span id="tracking_connector_badge" class="gc-status-pill gc-status-pill-neutral shrink-0">Local</span>
                        </div>
                        <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                            <div class="rounded-xl border bg-white px-3 py-2" style="border-color:var(--gc-border);">
                                <dt class="text-xs" style="color:var(--gc-text-soft);">Origine</dt>
                                <dd id="tracking_connector_origin" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                            </div>
                            <div class="rounded-xl border bg-white px-3 py-2" style="border-color:var(--gc-border);">
                                <dt class="text-xs" style="color:var(--gc-text-soft);">Référence externe</dt>
                                <dd id="tracking_connector_reference" class="mt-1 font-semibold" style="color:var(--gc-text);"></dd>
                            </div>
                        </dl>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title text-sm font-semibold" style="color:var(--gc-text);"><x-nav-icon name="comment" />Commentaires existants</h3>
                            <span id="tracking_detail_comments_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                        </div>
                        <div id="tracking_detail_comments" class="mt-3 space-y-2"></div>
                    </section>

                    <section class="gc-appointment-section">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="gc-workspace-section-title text-sm font-semibold" style="color:var(--gc-text);"><x-nav-icon name="document" />Documents</h3>
                            <div class="flex items-center gap-2">
                                @unless(config('crm.v2_enabled'))
                                    <button id="tracking-refresh-documents-btn" type="button" class="gc-btn-soft px-3 py-1.5 text-xs">Mettre à jour</button>
                                @endunless
                                <span id="tracking_detail_documents_count" class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);"></span>
                            </div>
                        </div>
                        <p id="tracking_detail_documents_status" class="mt-2 hidden text-xs"></p>
                        <div id="tracking_detail_documents" class="mt-3 space-y-2"></div>
                    </section>

                    <section class="gc-appointment-section gc-appointment-section-muted">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 class="text-sm font-semibold" style="color:var(--gc-text);">Envoyer le mail</h3>
                                <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Prépare un envoi ponctuel sans modifier le template d’origine.</p>
                            </div>
                            <button id="tracking-mail-toggle" type="button" class="gc-btn-soft self-start px-3 py-1.5 text-xs sm:self-auto">
                                Préparer un mail
                            </button>
                        </div>

                        <div id="tracking-mail-panel" class="mt-4 hidden">
                            @if ($mailTemplates->isEmpty())
                                <div class="rounded-xl border bg-white p-3 text-sm" style="border-color:var(--gc-border);color:var(--gc-text-soft);">
                                    Aucun template actif disponible. Ajoute un template depuis la gestion gérant avant d’envoyer un mail depuis ce modal.
                                </div>
                            @else
                                <div class="grid grid-cols-1 gap-4 2xl:grid-cols-2">
                                    <form id="tracking-mail-form" class="space-y-3 rounded-xl border bg-white p-3" style="border-color:var(--gc-border);">
                                        <div>
                                            <label class="gc-label" for="tracking_mail_template">Template</label>
                                            <select id="tracking_mail_template" class="gc-input" required>
                                                @foreach ($mailTemplates as $mailTemplate)
                                                    <option value="{{ $mailTemplate->id }}">{{ $mailTemplate->name }} @if(!config('crm.v2_enabled') && $mailTemplate->sender) — {{ $mailTemplate->sender->name }} @endif</option>
                                                @endforeach
                                            </select>
                                        </div>

                                        <div>
                                            <label class="gc-label" for="tracking_mail_recipient">Destinataire</label>
                                            <input id="tracking_mail_recipient" type="email" class="gc-input" required placeholder="client@example.com">
                                        </div>

                                        <div>
                                            <label class="gc-label" for="tracking_mail_subject">Sujet</label>
                                            <input id="tracking_mail_subject" type="text" maxlength="190" class="gc-input" required>
                                        </div>

                                        <div>
                                            <label class="gc-label" for="tracking_mail_body">Contenu Markdown</label>
                                            <textarea id="tracking_mail_body" rows="10" maxlength="60000" class="gc-input font-mono text-xs leading-relaxed" required></textarea>
                                            <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">Variables : <span class="font-mono">@{{ client_name }}</span>, <span class="font-mono">@{{ service_label }}</span>, <span class="font-mono">@{{ appointment_date }}</span>, <span class="font-mono">@{{ appointment_time }}</span>, <span class="font-mono">@{{ address }}</span>.</p>
                                        </div>

                                        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                            <p id="tracking_mail_status" class="text-sm" style="color:var(--gc-text-soft);"></p>
                                            <button id="tracking-mail-send" type="submit" class="gc-btn-primary">Envoyer le mail</button>
                                        </div>
                                    </form>

                                    <aside class="rounded-xl border bg-white p-3" style="border-color:var(--gc-border);">
                                        <div class="mb-3 flex items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="text-xs uppercase tracking-[0.12em]" style="color:var(--gc-text-soft);">Preview réelle</p>
                                                <h4 id="tracking_mail_preview_subject" class="mt-1 truncate text-sm font-semibold" style="color:var(--gc-text);">Sujet du mail</h4>
                                            </div>
                                            <span id="tracking_mail_preview_status" class="shrink-0 text-xs" style="color:var(--gc-text-soft);">En attente</span>
                                        </div>
                                        <iframe id="tracking_mail_preview_frame" title="Preview du mail du RDV" class="h-[500px] w-full rounded-xl border bg-white" style="border-color:var(--gc-border);"></iframe>
                                    </aside>
                                </div>
                            @endif
                            @include('planner.partials.mail-delivery-status', ['mailStatusId' => 'tracking-mail-delivery'])
                        </div>
                    </section>

                    @unless(config('crm.v2_enabled'))
                    <details class="gc-appointment-action-details">
                        <summary>Modifier le RDV</summary>
                        <form id="tracking-details-form" class="gc-appointment-action-details-body" data-validate-form>
                            <p class="mb-3 text-xs" style="color:var(--gc-text-soft);">Date, heure, durée et adresse peuvent être ajustées en cas de changement de dernière minute.</p>

                            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                <div>
                                    <label class="gc-label" for="tracking_detail_starts_at">Date et heure (heure de Paris)</label>
                                    <input id="tracking_detail_starts_at" type="datetime-local" class="gc-input" required />
                                </div>
                                <div>
                                    <label class="gc-label" for="tracking_detail_duration_minutes">Durée (minutes)</label>
                                    <input id="tracking_detail_duration_minutes" type="number" min="15" max="600" step="5" class="gc-input" required />
                                </div>
                            </div>

                            <div class="relative mt-3">
                                <label class="gc-label" for="tracking_detail_address_input">Adresse</label>
                                <input id="tracking_detail_address_input" type="text" maxlength="255" class="gc-input" required autocomplete="off" />
                                <input id="tracking_detail_latitude" type="hidden" />
                                <input id="tracking_detail_longitude" type="hidden" />
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <button id="tracking-save-details-btn" type="submit" class="gc-btn-primary">Enregistrer</button>
                                    <span class="gc-help-tooltip">
                                        <button type="button" class="gc-help-tooltip-button" aria-label="Aide sur l’enregistrement du RDV">?</button>
                                        <span class="gc-help-tooltip-content" role="tooltip">Sauvegarde les modifications du RDV. Si l’adresse change, les coordonnées Mapbox sélectionnées sont utilisées et la correction est envoyée côté Cofrac quand le RDV vient de Cofrac.</span>
                                    </span>
                                </div>
                            </div>

                            <div id="tracking_details_status" class="mt-2 hidden text-sm"></div>
                        </form>
                    </details>

                    <details class="gc-appointment-action-details">
                        <summary>Réaffecter le RDV</summary>
                        <form id="tracking-reassign-form" class="gc-appointment-action-details-body">
                            <label class="gc-label" for="tracking_reassign_technician_id">Technicien</label>
                            <select id="tracking_reassign_technician_id" class="gc-input">
                                @foreach ($technicians as $technician)
                                    @php
                                        $technicianLabel = $technician->full_name_with_departments;
                                    @endphp
                                    <option
                                        value="{{ $technician->id }}"
                                        data-label="{{ $technicianLabel }}"
                                        data-service-ids="{{ $technician->services->pluck('id')->implode(',') }}"
                                    >
                                        {{ $technicianLabel }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">Les techniciens incompatibles avec la prestation sont désactivés.</p>
                            <div id="tracking_reassign_status" class="mt-2 hidden text-sm"></div>
                            <div class="mt-3 flex justify-end">
                                <button id="tracking-reassign-btn" type="submit" class="gc-btn-primary">Réaffecter</button>
                            </div>
                        </form>
                    </details>
                    @endunless

                    <details class="gc-appointment-action-details">
                        <summary>Commentaire et problème RDV</summary>
                        <form id="tracking-comment-form" class="gc-appointment-action-details-body">
                            <input id="tracking_detail_appointment_id" type="hidden" />
                            <label class="gc-label" for="tracking_detail_comment">Commentaire</label>
                            <x-comment-editor id="tracking_detail_comment" rows="5" placeholder="Ajouter ou modifier le commentaire du RDV" name="comment" />
                            <div id="tracking_comment_status" class="mt-2 hidden text-sm"></div>
                            <div class="mt-3 flex flex-wrap justify-end gap-2">
                                <button id="tracking-save-comment-btn" type="submit" class="gc-btn-primary hidden">Enregistrer mon commentaire</button>
                            </div>
                            <details id="tracking-problem-section" class="gc-appointment-action-details mt-4" data-action-tone="danger">
                                <summary>Problème RDV</summary>
                                <div class="gc-appointment-action-details-body grid grid-cols-1 gap-3">
                                <div>
                                    <label class="gc-label" for="tracking_problem_comment">Commentaire du problème</label>
                                    <x-comment-editor id="tracking_problem_comment" placeholder="Explique le problème rencontré et la suite à donner" name="comment" />
                                </div>
                                <div>
                                    <label class="gc-label" for="tracking_problem_type">Type de problème</label>
                                    <select id="tracking_problem_type" class="gc-input">
                                        <option value="">Sélectionner un type</option>
                                        @foreach (($coffracProblemTypes ?? []) as $problemType)
                                            <option value="{{ $problemType['value'] }}" data-requires-recall="{{ ! empty($problemType['requires_recall']) ? '1' : '0' }}">
                                                {{ $problemType['label'] ?? $problemType['value'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                @if (config('crm.v2_enabled'))
                                    <x-problem-comment-audience id="tracking_problem_audience" />
                                @endif
                                <div id="tracking_problem_recall_fields" class="{{ config('crm.v2_enabled') ? '' : 'hidden' }} grid grid-cols-1 gap-3 md:grid-cols-2">
                                    <div>
                                        <label class="gc-label" for="tracking_problem_recall_date">Date de rappel</label>
                                        <input id="tracking_problem_recall_date" type="date" class="gc-input" />
                                    </div>
                                    <div>
                                        <label class="gc-label" for="tracking_problem_recall_time">Heure de rappel</label>
                                        <input id="tracking_problem_recall_time" type="time" class="gc-input" />
                                    </div>
                                </div>
                                <div class="flex justify-end">
                                    <button id="tracking-problem-appointment-btn" type="button" class="gc-btn-danger">Déclarer le problème RDV</button>
                                </div>
                                </div>
                            </details>
                        </form>
                    </details>
                </section>
            </div>
        </div>
    </div>

    @if(config('crm.v2_enabled'))
        @include('planner.partials.tracking-edit')
    @endif

    @include('planner.partials.calendar-engine')
    <link href="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.css" rel="stylesheet">
    <script src="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.js"></script>

    <script>
        const technicianFilterInput = document.getElementById('technician_filter');
        const technicianCards = Array.from(document.querySelectorAll('.technician-card'));
        const technicianCheckboxes = Array.from(document.querySelectorAll('.technician-checkbox'));
        const selectedTechCount = document.getElementById('selected-tech-count');
        const calendarHelper = document.getElementById('calendar-helper');
        const calendarLegend = document.getElementById('calendar-legend');
        const trackingServiceFilter = document.getElementById('tracking_service_filter');
        const trackingStatusFilter = document.getElementById('tracking_status_filter');
        const trackingResetFilters = document.getElementById('tracking-reset-filters');
        const trackingCoffracPlacedRefreshButton = document.getElementById('tracking-coffrac-placed-refresh');
        const trackingCoffracPlacedRefreshStatus = document.getElementById('tracking-coffrac-placed-refresh-status');
        const trackingCoffracPlacedRefreshSpinner = trackingCoffracPlacedRefreshButton?.querySelector('[data-tracking-coffrac-refresh-spinner]');
        const trackingCoffracPlacedRefreshLabel = trackingCoffracPlacedRefreshButton?.querySelector('[data-tracking-coffrac-refresh-label]');
        const trackingSearchForm = document.getElementById('tracking-search-form');
        const trackingSearchQuery = document.getElementById('tracking_search_query');
        const trackingSearchDateFrom = document.getElementById('tracking_search_date_from');
        const trackingSearchDateTo = document.getElementById('tracking_search_date_to');
        const trackingSearchSubmit = document.getElementById('tracking-search-submit');
        const trackingSearchReset = document.getElementById('tracking-search-reset');
        const trackingSearchSummary = document.getElementById('tracking-search-summary');
        const trackingSearchStatus = document.getElementById('tracking-search-status');
        const trackingSearchResults = document.getElementById('tracking-search-results');
        const trackingAppointmentModal = document.getElementById('tracking-appointment-modal');
        const trackingDetailsForm = document.getElementById('tracking-details-form');
        const trackingCommentForm = document.getElementById('tracking-comment-form');
        const trackingReassignForm = document.getElementById('tracking-reassign-form');
        const trackingReassignSelect = document.getElementById('tracking_reassign_technician_id');
        const trackingReassignStatus = document.getElementById('tracking_reassign_status');
        const trackingReassignButton = document.getElementById('tracking-reassign-btn');
        const trackingRefreshDocumentsButton = document.getElementById('tracking-refresh-documents-btn');
        const trackingRefreshDocumentsStatus = document.getElementById('tracking_detail_documents_status');
        const trackingCommentInput = document.getElementById('tracking_detail_comment');
        const trackingSaveCommentButton = document.getElementById('tracking-save-comment-btn');
        const trackingProblemSection = document.getElementById('tracking-problem-section');
        const trackingProblemComment = document.getElementById('tracking_problem_comment');
        const trackingProblemType = document.getElementById('tracking_problem_type');
        const trackingProblemRecallFields = document.getElementById('tracking_problem_recall_fields');
        const trackingProblemRecallDate = document.getElementById('tracking_problem_recall_date');
        const trackingProblemRecallTime = document.getElementById('tracking_problem_recall_time');
        const trackingMailToggle = document.getElementById('tracking-mail-toggle');
        const trackingMailPanel = document.getElementById('tracking-mail-panel');
        const trackingMailForm = document.getElementById('tracking-mail-form');
        const trackingMailTemplate = document.getElementById('tracking_mail_template');
        const trackingMailRecipient = document.getElementById('tracking_mail_recipient');
        const trackingMailSubject = document.getElementById('tracking_mail_subject');
        const trackingMailBody = document.getElementById('tracking_mail_body');
        const trackingMailStatus = document.getElementById('tracking_mail_status');
        const trackingMailSend = document.getElementById('tracking-mail-send');
        const trackingMailPreviewSubject = document.getElementById('tracking_mail_preview_subject');
        const trackingMailPreviewStatus = document.getElementById('tracking_mail_preview_status');
        const trackingMailPreviewFrame = document.getElementById('tracking_mail_preview_frame');
        const trackingReassignOptions = Array.from(trackingReassignSelect?.querySelectorAll('option') || []);
        const trackingCommentUrlTemplate = @json(route('planner.tracking.appointments.comment', ['appointment' => '__APPOINTMENT__']));
        const trackingProblemUrlTemplate = @json(route('planner.tracking.appointments.problem', ['appointment' => '__APPOINTMENT__']));
        const trackingDetailsUrlTemplate = @json(route('planner.tracking.appointments.details', ['appointment' => '__APPOINTMENT__']));
        const trackingDeleteUrlTemplate = @json(route('planner.tracking.appointments.destroy', ['appointment' => '__APPOINTMENT__']));
        const trackingReassignUrlTemplate = @json(route('planner.tracking.appointments.technician', ['appointment' => '__APPOINTMENT__']));
        const trackingCoffracRefreshUrlTemplate = @json(route('planner.tracking.appointments.coffrac.refresh', ['appointment' => '__APPOINTMENT__']));
        const trackingMailPreviewUrlTemplate = @json(route('planner.book.appointments.mail.preview', ['appointment' => '__APPOINTMENT__']));
        const trackingMailSendUrlTemplate = @json(route('planner.book.appointments.mail.send', ['appointment' => '__APPOINTMENT__']));
        const trackingMailStatusUrlTemplate = @json(route('planner.book.appointments.mail.status', ['appointment' => '__APPOINTMENT__']));
        const updateTrackingMailDelivery = (id, messages) => document.getElementById('tracking-mail-delivery')?.dispatchEvent(new CustomEvent('cofrac:mail-status', {
            detail: { url: id ? trackingMailStatusUrlTemplate.replace('__APPOINTMENT__', id) : '', messages },
        }));
        const trackingEventsUrl = @json(route('planner.tracking.events'));
        const trackingSearchUrl = @json($searchAppointmentsUrl);
        const trackingInitialCoffracSyncStatus = @json($coffracSyncStatus);
        const trackingNativeDossiers = @json((bool) config('crm.v2_enabled'));
        const trackingCsrfToken = document.querySelector('meta[name="csrf-token"]').content;
        const trackingMapboxToken = @json($mapboxToken ?? null);
        const trackingMailTemplates = @json($trackingMailTemplates);
        const trackingCalendarLoading = document.getElementById('tracking-calendar-loading');
        const trackingCalendarLoadingDetail = document.getElementById('tracking-calendar-loading-detail');
        const trackingCalendarProgressBar = document.getElementById('tracking-calendar-progress-bar');
        const trackingEventsBatchSize = 80;
        const routeColors = [
            '#1d4ed8', '#047857', '#b91c1c', '#7e22ce', '#0f766e', '#c2410c', '#4338ca', '#be123c',
            '#0369a1', '#15803d', '#a21caf', '#b45309', '#0e7490', '#6d28d9', '#9f1239', '#166534',
            '#1e40af', '#854d0e', '#0f766e', '#7f1d1d', '#4c1d95', '#155e75', '#365314', '#991b1b',
            '#2563eb', '#059669', '#dc2626', '#9333ea', '#0891b2', '#ea580c', '#4f46e5', '#e11d48',
            '#0284c7', '#16a34a', '#c026d3', '#ca8a04', '#0d9488', '#8b5cf6', '#f43f5e', '#22c55e',
            '#3b82f6', '#10b981', '#ef4444', '#a855f7', '#06b6d4', '#f97316', '#6366f1', '#f59e0b',
            '#1e3a8a', '#064e3b', '#7f1d1d', '#581c87', '#164e63', '#7c2d12', '#312e81', '#881337',
            '#075985', '#14532d', '#701a75', '#713f12', '#134e4a', '#5b21b6', '#9d174d', '#166534',
        ];
        const trackingQueryParams = new URLSearchParams(window.location.search);
        const trackingInitialTechnicianIds = new Set([
            ...trackingQueryParams.getAll('technician_id'),
            ...trackingQueryParams.getAll('technician_ids').flatMap((value) => value.split(',')),
        ]
            .map((value) => String(value).trim())
            .filter((value) => value !== ''));
        const trackingInitialDate = trackingQueryParams.get('date');
        const trackingInitialAppointmentId = trackingQueryParams.get('appointment_id') || '';
        let trackingPendingAppointmentId = /^[1-9]\d*$/.test(trackingInitialAppointmentId) ? trackingInitialAppointmentId : null;
        let trackingCalendar = null;
        let trackingInitialComment = '';
        let trackingDetailMap = null;
        let trackingDetailMarkers = [];
        let trackingDetailMapLayerHandlers = [];
        let trackingDetailMapRenderRequestId = 0;
        let trackingEventsAbortController = null;
        let trackingEventsRequestId = 0;
        let trackingAppointmentTooltip = null;
        let trackingMailAppointmentId = null;
        let trackingMailPreviewTimer = null;
        let trackingMailPreviewAbortController = null;
        let trackingMailSent = false;
        let trackingCurrentDetailEvent = null;
        let trackingSearchAbortController = null;
        let trackingCoffracSyncPollingTimer = null;
        let trackingCoffracSyncSubscription = null;
        let trackingCoffracSyncAwaitingCompletion = false;
        let trackingCoffracLastStatusState = (trackingInitialCoffracSyncStatus || {}).state || null;
        const trackingSearchResultEvents = new Map();

        const formatDateTime = (value) => {
            if (!value) return '-';

            return window.TechCalendarDateTime.formatAppointmentDateTime(value, {
                weekday: 'short',
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            });
        };

        const formatDateTimeLocalInput = (value) => {
            return window.TechCalendarDateTime.formatAppointmentInput(value);
        };

        const setText = (id, value) => {
            const element = document.getElementById(id);
            if (element) element.textContent = value || '-';
        };

        const trackingConnectorMeta = (props = {}) => {
            const source = String(props.external_source || '').toLowerCase();

            if (trackingNativeDossiers && (props.dossier_url || ['coffrac', 'coffrac_archive'].includes(source))) {
                return {
                    badge: props.dossier_url ? 'Dossier local' : 'Historique',
                    className: 'gc-status-pill gc-status-pill-neutral shrink-0',
                    origin: ['coffrac', 'coffrac_archive'].includes(source) ? 'Historique Cofrac repris' : 'TechCalendar',
                    summary: 'Gestion native dans TechCalendar. Aucun échange avec l’ancien CRM Cofrac.',
                };
            }

            if (source === 'coffrac') {
                return {
                    badge: 'Cofrac',
                    className: 'gc-status-pill gc-status-pill-success shrink-0',
                    origin: 'Cofrac',
                    summary: 'Les documents, commentaires et changements importants peuvent être resynchronisés avec Cofrac.',
                };
            }

            if (source === 'global_plus') {
                return {
                    badge: 'Global+',
                    className: 'gc-status-pill gc-status-pill-success shrink-0',
                    origin: 'Global+',
                    summary: 'Ce RDV est lié à Global+ et doit conserver une donnée cohérente avec le CRM externe.',
                };
            }

            return {
                badge: 'Local',
                className: 'gc-status-pill gc-status-pill-neutral shrink-0',
                origin: props.lot_appointment_id ? 'Lot TechCalendar' : 'TechCalendar',
                summary: props.lot_appointment_id
                    ? 'Ce RDV provient d’un lot importé dans TechCalendar.'
                    : 'Ce RDV est géré localement dans TechCalendar.',
            };
        };

        const renderTrackingConnectorSummary = (props = {}) => {
            const meta = trackingConnectorMeta(props);
            const badge = document.getElementById('tracking_connector_badge');

            if (badge) {
                badge.textContent = meta.badge;
                badge.className = meta.className;
            }

            setText('tracking_connector_summary', meta.summary);
            setText('tracking_connector_origin', meta.origin);
            setText('tracking_connector_reference', props.external_reference || props.crm_appointment_id || '-');
        };

        const setTrackingReassignStatus = (message, color = '#0f766e') => {
            if (!trackingReassignStatus) return;

            trackingReassignStatus.style.color = color;
            trackingReassignStatus.textContent = message;
            trackingReassignStatus.classList.toggle('hidden', !message);
        };

        const updateTrackingCommentButtonVisibility = () => {
            if (!trackingSaveCommentButton || !trackingCommentInput) return;

            trackingSaveCommentButton.classList.toggle(
                'hidden',
                trackingCommentInput.value.trim() === trackingInitialComment.trim(),
            );
        };

        const trackingProblemTypeRequiresRecall = () => trackingProblemType?.selectedOptions?.[0]?.dataset.requiresRecall === '1';

        const syncTrackingProblemRecallFields = () => {
            const requiresRecall = trackingProblemTypeRequiresRecall();

            trackingProblemRecallFields?.classList.toggle('hidden', !trackingNativeDossiers && !requiresRecall);

            if (!trackingNativeDossiers && !requiresRecall) {
                if (trackingProblemRecallDate) trackingProblemRecallDate.value = '';
                if (trackingProblemRecallTime) trackingProblemRecallTime.value = '';
            }
        };

        const resetTrackingProblemSection = () => {
            if (trackingProblemSection) trackingProblemSection.open = false;
            const audience = trackingProblemSection?.querySelector('[name="audience"]');
            if (audience) audience.value = 'client';
            if (trackingProblemComment) trackingProblemComment.value = '';
            if (trackingProblemType) trackingProblemType.value = '';
            if (trackingProblemRecallDate) trackingProblemRecallDate.value = '';
            if (trackingProblemRecallTime) trackingProblemRecallTime.value = '';

            syncTrackingProblemRecallFields();
        };

        const trackingProblemPayloadFromFields = () => {
            const comment = trackingProblemComment?.value.trim() || '';
            const problemType = trackingProblemType?.value || '';
            const requiresRecall = trackingProblemTypeRequiresRecall();
            const recallDate = trackingProblemRecallDate?.value || '';
            const recallTime = trackingProblemRecallTime?.value || '';

            if (!comment) {
                throw new Error('Un commentaire de problème est obligatoire avant de déclarer un problème RDV.');
            }

            if (!problemType) {
                throw new Error('Le type de problème RDV est obligatoire.');
            }

            if (trackingNativeDossiers && recallTime && !recallDate) {
                throw new Error('Indiquez la date du rappel.');
            }

            if (requiresRecall && (!recallDate || !recallTime)) {
                throw new Error('La date et l’heure de rappel sont obligatoires pour une demande de rappel.');
            }

            return {
                comment,
                problem_type: problemType,
                recall_date: trackingNativeDossiers || requiresRecall ? (recallDate || null) : null,
                recall_time: trackingNativeDossiers || requiresRecall ? (recallTime || null) : null,
                ...(trackingNativeDossiers ? { audience: trackingProblemSection?.querySelector('[name="audience"]')?.value || 'client' } : {}),
            };
        };

        const trackingEscapeHtml = (value) => String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');

        const trackingSafeExternalDocumentUrl = (url) => {
            const normalizedUrl = String(url || '').trim();

            return /^https?:\/\//i.test(normalizedUrl) ? normalizedUrl : '';
        };

        const trackingFormatExternalCommentDate = (value) => {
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

        const renderTrackingDetailComments = (comments) => {
            const list = document.getElementById('tracking_detail_comments');
            const count = document.getElementById('tracking_detail_comments_count');
            const safeComments = Array.isArray(comments) ? comments : [];

            if (!list || !count) return;

            count.textContent = `${safeComments.length} commentaire(s)`;

            if (safeComments.length === 0) {
                list.innerHTML = '<p class="text-sm" style="color:var(--gc-text-soft);">Aucun commentaire existant récupéré depuis Cofrac.</p>';
                return;
            }

            list.innerHTML = safeComments.map((comment) => {
                const authorName = comment.author_name || 'Cofrac';
                const createdAt = trackingFormatExternalCommentDate(comment.created_at);
                const text = comment.text || comment.comment || comment.body || '';
                const privateBadge = comment.is_private
                    ? '<span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" style="background:#fee2e2;color:#be123c;">Privé</span>'
                    : '';

                return `
                    <article class="rounded-lg border px-3 py-2" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="mb-1 flex flex-wrap items-center gap-2 text-xs" style="color:var(--gc-text-soft);">
                            <span class="font-semibold" style="color:var(--gc-text);">${trackingEscapeHtml(authorName)}</span>
                            ${createdAt ? `<span>${trackingEscapeHtml(createdAt)}</span>` : ''}
                            ${privateBadge}
                        </div>
                        <div class="gc-comment-body text-sm" style="color:var(--gc-text);">${window.TechCalendarComments?.html(text) ?? trackingEscapeHtml(text)}</div>
                    </article>
                `;
            }).join('');
        };

        @include('planner.partials.report-outcome-script')

        const renderTrackingDetailDocuments = (documents) => {
            const list = document.getElementById('tracking_detail_documents');
            const count = document.getElementById('tracking_detail_documents_count');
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
                const url = trackingSafeExternalDocumentUrl(document.url || document.download_url || document.href);

                return `
                    <div class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2" style="border-color:var(--gc-border);background:#ffffff;">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium" style="color:var(--gc-text);">${trackingEscapeHtml(name)}</p>
                            ${renderReportOutcome(document.outcome)}
                            ${scope ? `<p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${trackingEscapeHtml(scope)}</p>` : ''}
                        </div>
                        ${url
                            ? `<a href="${trackingEscapeHtml(url)}" target="_blank" rel="noopener noreferrer" class="gc-link shrink-0">Ouvrir</a>`
                            : '<span class="shrink-0 text-xs" style="color:var(--gc-text-soft);">Lien absent</span>'}
                    </div>
                `;
            }).join('');
        };

        const setTrackingDocumentsStatus = (message = '', color = 'var(--gc-text-soft)') => {
            if (!trackingRefreshDocumentsStatus) return;

            trackingRefreshDocumentsStatus.textContent = message;
            trackingRefreshDocumentsStatus.style.color = color;
            trackingRefreshDocumentsStatus.classList.toggle('hidden', message === '');
        };

        const setTrackingDocumentsRefreshVisible = (event) => {
            if (!trackingRefreshDocumentsButton) return;

            const props = event?.extendedProps || {};
            trackingRefreshDocumentsButton.classList.toggle('hidden', props.external_source !== 'coffrac' || !event?.id);
            trackingRefreshDocumentsButton.disabled = false;
            trackingRefreshDocumentsButton.textContent = 'Mettre à jour';
            setTrackingDocumentsStatus('');
        };

        const ensureTrackingAppointmentTooltip = () => {
            return trackingAppointmentTooltip ||= window.TechCalendarAppointmentTooltip.create();
        };

        const moveTrackingAppointmentTooltip = (event) => {
            ensureTrackingAppointmentTooltip().move(event);
        };

        const trackingAppointmentServiceType = (props) => window.TechCalendarLabels.cofrac(
            props.service_type
            || String(props.service_label || 'RDV').split(' - ')[0]
            || 'RDV'
        );

        const trackingAppointmentPostalCity = (props) => (
            [props.postal_code, props.city]
                .filter(Boolean)
                .join(' ')
                .trim()
        );

        const trackingAppointmentLocationLabel = (props) => {
            const postalCity = trackingAppointmentPostalCity(props);

            return postalCity || props.location_label || props.address || 'Lieu non renseigné';
        };

        const trackingAppointmentFullAddress = (props) => {
            const address = String(props.address || '').trim();
            const postalCity = trackingAppointmentPostalCity(props);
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

        const trackingNormalizeEventPayload = (payload) => ({
            id: String(payload.id),
            title: payload.title || '',
            start: payload.start ? new Date(payload.start) : null,
            end: payload.end ? new Date(payload.end) : null,
            extendedProps: payload.extendedProps || {},
        });

        const trackingCalendarEventById = (appointmentId) => {
            if (!trackingCalendar || !appointmentId) return null;

            return trackingCalendar.getEventById(String(appointmentId))
                || trackingCalendar.getEventById(Number(appointmentId));
        };

        const trackingDetailEventById = (appointmentId) => {
            const calendarEvent = trackingCalendarEventById(appointmentId);

            if (calendarEvent) return calendarEvent;

            return trackingCurrentDetailEvent && String(trackingCurrentDetailEvent.id) === String(appointmentId)
                ? trackingCurrentDetailEvent
                : null;
        };

        const trackingSetEventExtendedProp = (event, key, value) => {
            if (!event) return;

            if (typeof event.setExtendedProp === 'function') {
                event.setExtendedProp(key, value);
                return;
            }

            event.extendedProps = {
                ...(event.extendedProps || {}),
                [key]: value,
            };
        };

        const trackingSetEventStart = (event, value) => {
            if (!event) return;

            if (typeof event.setStart === 'function') {
                event.setStart(value);
                return;
            }

            event.start = value ? new Date(value) : null;
        };

        const trackingSetEventEnd = (event, value) => {
            if (!event) return;

            if (typeof event.setEnd === 'function') {
                event.setEnd(value);
                return;
            }

            event.end = value ? new Date(value) : null;
        };

        const trackingSetEventTitle = (event, value) => {
            if (!event) return;

            if (typeof event.setProp === 'function') {
                event.setProp('title', value);
                return;
            }

            event.title = value;
        };

        const showTrackingAppointmentTooltip = (mouseEvent, calendarEvent, element) => {
            ensureTrackingAppointmentTooltip().show(mouseEvent, calendarEvent, element);
        };

        const hideTrackingAppointmentTooltip = () => {
            trackingAppointmentTooltip?.hide();
        };

        const setTrackingDetailsStatus = (message, color = '#0f766e') => {
            const status = document.getElementById('tracking_details_status');
            if (!status) return;

            status.style.color = color;
            status.textContent = message;
            status.classList.toggle('hidden', !message);
        };

        const setTrackingCoffracPlacedRefreshStatus = (message, color = 'var(--gc-text-soft)') => {
            if (!trackingCoffracPlacedRefreshStatus) return;

            trackingCoffracPlacedRefreshStatus.textContent = message || '';
            trackingCoffracPlacedRefreshStatus.style.color = color;
            trackingCoffracPlacedRefreshStatus.classList.toggle('hidden', !message);
        };

        const trackingCoffracStatusMessage = (status = {}) => {
            const progress = Number(status.progress ?? 0);
            const stage = status.stage || status.detail || status.label || '';
            const processed = Number(status.processed ?? 0);
            const total = Number(status.total ?? 0);
            const calendarAppointmentCount = status.calendar_appointment_count;
            const placedRequestCount = status.placed_request_count;

            if (status.state === 'syncing') {
                const processingSuffix = total > 0 ? ` - ${processed}/${total}` : '';

                return progress > 0 ? `${stage}${processingSuffix} (${progress}%)` : `${stage}${processingSuffix}`;
            }

            if (
                status.state === 'available'
                && calendarAppointmentCount !== null
                && calendarAppointmentCount !== undefined
                && placedRequestCount !== null
                && placedRequestCount !== undefined
            ) {
                return `${stage} ${calendarAppointmentCount}/${placedRequestCount} RDV visible(s) dans le calendrier.`;
            }

            return stage;
        };

        const renderTrackingCoffracPlacedRefreshButton = (status = {}) => {
            const isSyncing = status.state === 'syncing';

            if (trackingCoffracPlacedRefreshButton) {
                trackingCoffracPlacedRefreshButton.disabled = isSyncing;
                trackingCoffracPlacedRefreshButton.classList.toggle('opacity-70', isSyncing);
            }

            trackingCoffracPlacedRefreshSpinner?.classList.toggle('hidden', !isSyncing);

            if (trackingCoffracPlacedRefreshLabel) {
                trackingCoffracPlacedRefreshLabel.textContent = isSyncing
                    ? 'Synchronisation en cours...'
                    : 'Récupérer les RDV Cofrac placés';
            }

            const message = trackingCoffracStatusMessage(status);

            if (isSyncing && message) {
                setTrackingCoffracPlacedRefreshStatus(message, 'var(--gc-text-soft)');
            }
        };

        const stopTrackingCoffracSyncPolling = () => {
            if (trackingCoffracSyncPollingTimer) {
                window.clearInterval(trackingCoffracSyncPollingTimer);
                trackingCoffracSyncPollingTimer = null;
            }
        };

        const refreshTrackingCoffracSyncStatus = async () => {
            const statusUrl = trackingCoffracPlacedRefreshButton?.dataset.statusUrl;

            if (!statusUrl) return;

            try {
                const response = await fetch(statusUrl, {
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    throw new Error(payload.message || 'Statut Cofrac indisponible.');
                }

                const status = payload.coffrac_api_status || {};
                const wasSyncing = trackingCoffracLastStatusState === 'syncing';

                renderTrackingCoffracPlacedRefreshButton(status);
                trackingCoffracLastStatusState = status.state || trackingCoffracLastStatusState;

                if (status.state === 'syncing') {
                    trackingCoffracSyncAwaitingCompletion = true;

                    return status;
                }

                stopTrackingCoffracSyncPolling();

                if (status.state === 'available') {
                    setTrackingCoffracPlacedRefreshStatus(trackingCoffracStatusMessage(status) || 'Synchronisation Cofrac terminée.', '#0f766e');

                    if (trackingCoffracSyncAwaitingCompletion || wasSyncing) {
                        refetchCalendar();
                    }

                    trackingCoffracSyncAwaitingCompletion = false;
                } else {
                    trackingCoffracSyncAwaitingCompletion = false;
                    setTrackingCoffracPlacedRefreshStatus(status.stage || status.detail || 'Synchronisation Cofrac interrompue.', '#9f1239');
                }

                return status;
            } catch (error) {
                setTrackingCoffracPlacedRefreshStatus('Impossible de lire l’état de la synchronisation Cofrac.', '#9f1239');

                if (trackingCoffracSyncAwaitingCompletion) {
                    renderTrackingCoffracPlacedRefreshButton({
                        state: 'syncing',
                        progress: 3,
                        stage: 'Synchronisation Cofrac en cours, nouvelle tentative de lecture du statut...',
                    });
                }

                return null;
            }
        };

        const startTrackingCoffracSyncPolling = () => {
            if (trackingCoffracSyncPollingTimer) return;

            trackingCoffracSyncAwaitingCompletion = true;
            refreshTrackingCoffracSyncStatus();
            trackingCoffracSyncPollingTimer = window.setInterval(refreshTrackingCoffracSyncStatus, 2500);
        };

        const handleTrackingCoffracSyncProgress = (payload = {}) => {
            if (payload.source !== 'coffrac') return;

            renderTrackingCoffracPlacedRefreshButton(payload);
            trackingCoffracLastStatusState = payload.state || trackingCoffracLastStatusState;

            if (payload.state === 'syncing') {
                trackingCoffracSyncAwaitingCompletion = true;
                startTrackingCoffracSyncPolling();
                return;
            }

            refreshTrackingCoffracSyncStatus();
        };

        const subscribeTrackingCoffracSync = () => {
            renderTrackingCoffracPlacedRefreshButton(trackingInitialCoffracSyncStatus || {});

            if ((trackingInitialCoffracSyncStatus || {}).state === 'syncing') {
                trackingCoffracSyncAwaitingCompletion = true;
                startTrackingCoffracSyncPolling();
            }

            if (!window.TechCalendarReverb?.subscribePrivate) {
                return;
            }

            trackingCoffracSyncSubscription?.unsubscribe?.();
            trackingCoffracSyncSubscription = window.TechCalendarReverb.subscribePrivate(
                'external-api-sync.coffrac',
                'external-api-sync.progressed',
                handleTrackingCoffracSyncProgress,
                {
                    onError: () => {
                        if (trackingCoffracPlacedRefreshButton?.disabled) {
                            startTrackingCoffracSyncPolling();
                        }
                    },
                },
            );
        };

        const trackingMailUrl = (template, appointmentId) => template.replace('__APPOINTMENT__', encodeURIComponent(appointmentId));

        const selectedTrackingMailTemplate = () => {
            const selectedId = Number(trackingMailTemplate?.value || 0);

            return trackingMailTemplates.find((template) => Number(template.id) === selectedId) || trackingMailTemplates[0] || null;
        };

        const setTrackingMailStatus = (message = '', type = 'info') => {
            if (!trackingMailStatus) return;

            trackingMailStatus.textContent = message;
            trackingMailStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
        };

        const setTrackingMailPreviewStatus = (message = 'En attente', type = 'info') => {
            if (!trackingMailPreviewStatus) return;

            trackingMailPreviewStatus.textContent = message;
            trackingMailPreviewStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
        };

        const renderTrackingMailFallback = (message) => {
            if (!trackingMailPreviewFrame) return;

            trackingMailPreviewFrame.srcdoc = `<!doctype html><html><body style="font-family:sans-serif;color:#31424c;padding:24px;">${trackingEscapeHtml(message)}</body></html>`;
        };

        const setTrackingMailFieldsDisabled = (disabled) => {
            [
                trackingMailTemplate,
                trackingMailRecipient,
                trackingMailSubject,
                trackingMailBody,
            ].forEach((field) => {
                if (field) field.disabled = disabled;
            });

            if (trackingMailSend) {
                trackingMailSend.disabled = disabled;
            }
        };

        const scheduleTrackingMailPreview = (delay = 300) => {
            window.clearTimeout(trackingMailPreviewTimer);
            trackingMailPreviewTimer = window.setTimeout(updateTrackingMailPreview, delay);
        };

        const populateTrackingMailFromTemplate = () => {
            const template = selectedTrackingMailTemplate();

            if (!template) {
                if (trackingMailSubject) trackingMailSubject.value = '';
                if (trackingMailBody) trackingMailBody.value = '';
                renderTrackingMailFallback('Aucun template actif disponible.');
                setTrackingMailPreviewStatus('Aucun template', 'error');
                return;
            }

            trackingMailSubject.value = template.subject || '';
            trackingMailBody.value = template.markdown_body || '';
            scheduleTrackingMailPreview(0);
        };

        const resetTrackingMailComposer = (event) => {
            trackingMailAppointmentId = event?.id || null;
            updateTrackingMailDelivery(trackingMailAppointmentId);
            trackingMailSent = false;
            trackingMailPreviewAbortController?.abort();
            trackingMailPanel?.classList.add('hidden');
            trackingMailToggle && (trackingMailToggle.textContent = 'Préparer un mail');
            setTrackingMailFieldsDisabled(false);
            setTrackingMailStatus('');
            setTrackingMailPreviewStatus('En attente');

            if (trackingMailSend) {
                trackingMailSend.textContent = 'Envoyer le mail';
            }

            if (trackingMailRecipient) {
                trackingMailRecipient.value = event?.extendedProps?.customer_email || '';
            }

            if (trackingMailTemplate && trackingMailTemplates.length > 0) {
                trackingMailTemplate.value = String(trackingMailTemplates[0].id);
                populateTrackingMailFromTemplate();
            } else {
                renderTrackingMailFallback('Aucun template actif disponible.');
            }
        };

        async function updateTrackingMailPreview() {
            if (!trackingMailAppointmentId || !trackingMailSubject || !trackingMailBody) {
                return;
            }

            if (!trackingMailSubject.value.trim() || !trackingMailBody.value.trim()) {
                renderTrackingMailFallback('Renseigne un sujet et un contenu pour générer la preview.');
                setTrackingMailPreviewStatus('En attente');
                return;
            }

            trackingMailPreviewAbortController?.abort();
            trackingMailPreviewAbortController = new AbortController();
            setTrackingMailPreviewStatus('Génération...');

            try {
                const response = await fetch(trackingMailUrl(trackingMailPreviewUrlTemplate, trackingMailAppointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                    },
                    body: JSON.stringify({
                        mail_template_id: trackingMailTemplate ? Number(trackingMailTemplate.value || 0) || null : null,
                        subject: trackingMailSubject.value,
                        markdown_body: trackingMailBody.value,
                    }),
                    signal: trackingMailPreviewAbortController.signal,
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : payload?.message;
                    throw new Error(firstError || 'Preview impossible.');
                }

                trackingMailPreviewSubject.textContent = payload.subject || 'Sujet du mail';
                trackingMailPreviewFrame.srcdoc = payload.html || '';
                setTrackingMailPreviewStatus('À jour', 'success');
            } catch (error) {
                if (error.name === 'AbortError') return;

                renderTrackingMailFallback(error.message || 'Preview impossible.');
                setTrackingMailPreviewStatus('Erreur', 'error');
            }
        }

        const initTrackingDetailAddressAutocomplete = () => {
            const addressInput = document.getElementById('tracking_detail_address_input');
            const latInput = document.getElementById('tracking_detail_latitude');
            const lngInput = document.getElementById('tracking_detail_longitude');

            if (!addressInput || !latInput || !lngInput || !trackingMapboxToken) return;

            let list = addressInput.parentElement.querySelector('.gc-mapbox-suggestions');
            if (!list) {
                list = document.createElement('div');
                list.className = 'gc-mapbox-suggestions';
                addressInput.parentElement.appendChild(list);
            }

            if (addressInput.dataset.mapboxBound === '1') return;
            addressInput.dataset.mapboxBound = '1';

            let debounceTimer;
            addressInput.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                latInput.value = '';
                lngInput.value = '';

                const query = addressInput.value.trim();
                if (query.length < 3) {
                    list.innerHTML = '';
                    list.classList.add('hidden');
                    return;
                }

                debounceTimer = window.setTimeout(async () => {
                    const url = new URL(`https://api.mapbox.com/geocoding/v5/mapbox.places/${encodeURIComponent(query)}.json`);
                    url.searchParams.set('access_token', trackingMapboxToken);
                    url.searchParams.set('autocomplete', 'true');
                    url.searchParams.set('language', 'fr');
                    url.searchParams.set('country', 'fr');
                    url.searchParams.set('limit', '5');

                    try {
                        const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
                        const payload = await response.json();
                        const features = Array.isArray(payload.features) ? payload.features : [];

                        list.innerHTML = features.map((feature) => `
                            <button type="button" class="gc-mapbox-item" data-address="${trackingEscapeHtml(feature.place_name || '')}" data-lng="${feature.center?.[0] ?? ''}" data-lat="${feature.center?.[1] ?? ''}">
                                ${trackingEscapeHtml(feature.place_name || '')}
                            </button>
                        `).join('');
                        list.classList.toggle('hidden', features.length === 0);

                        list.querySelectorAll('.gc-mapbox-item').forEach((item) => {
                            item.addEventListener('click', () => {
                                addressInput.value = item.dataset.address || '';
                                lngInput.value = item.dataset.lng || '';
                                latInput.value = item.dataset.lat || '';
                                list.innerHTML = '';
                                list.classList.add('hidden');
                                window.TechCalendarForms?.refresh(addressInput.form);
                            });
                        });
                    } catch (error) {
                        list.innerHTML = '';
                        list.classList.add('hidden');
                    }
                }, 250);
            });
        };

        const trackingMarkerElement = (color, label) => {
            const element = document.createElement('div');
            element.style.width = '30px';
            element.style.height = '30px';
            element.style.borderRadius = '9999px';
            element.style.background = color;
            element.style.border = '3px solid #ffffff';
            element.style.boxShadow = '0 8px 20px rgba(49,66,76,0.28)';
            element.style.color = '#ffffff';
            element.style.display = 'flex';
            element.style.alignItems = 'center';
            element.style.justifyContent = 'center';
            element.style.fontSize = '12px';
            element.style.fontWeight = '700';
            element.textContent = label;

            return element;
        };

        const ensureTrackingDetailMap = () => {
            const container = document.getElementById('tracking-detail-map');

            if (!trackingMapboxToken || !window.mapboxgl) {
                container.innerHTML = '<div class="flex h-full items-center justify-center px-4 text-center text-sm" style="color:var(--gc-text-soft);">Carte indisponible: token Mapbox ou librairie manquante.</div>';
                return null;
            }

            window.mapboxgl.accessToken = trackingMapboxToken;

            if (!trackingDetailMap) {
                trackingDetailMap = new window.mapboxgl.Map({
                    container: 'tracking-detail-map',
                    style: 'mapbox://styles/mapbox/light-v11',
                    center: [2.2137, 46.2276],
                    zoom: 5,
                });
                trackingDetailMap.addControl(new window.mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
            }

            return trackingDetailMap;
        };

        const clearTrackingDetailMap = () => {
            trackingDetailMarkers.forEach((marker) => marker.remove());
            trackingDetailMarkers = [];

            if (!trackingDetailMap || !trackingDetailMap.loaded()) return;

            trackingDetailMapLayerHandlers.forEach(({ event, layerId, handler }) => {
                if (trackingDetailMap.getLayer(layerId)) {
                    trackingDetailMap.off(event, layerId, handler);
                }
            });
            trackingDetailMapLayerHandlers = [];

            [...trackingDetailMap.getStyle().layers]
                .filter((layer) => layer.id.startsWith('tracking-detail-route'))
                .forEach((layer) => trackingDetailMap.removeLayer(layer.id));

            Object.keys(trackingDetailMap.getStyle().sources)
                .filter((source) => source.startsWith('tracking-detail-route'))
                .forEach((source) => trackingDetailMap.removeSource(source));
        };

        const fetchTrackingRoute = async (origin, destination) => {
            const fallbackDistanceKm = trackingHaversineDistanceKm(origin.lat, origin.lng, destination.lat, destination.lng);
            const fallback = {
                feature: {
                    type: 'Feature',
                    geometry: {
                        type: 'LineString',
                        coordinates: [[origin.lng, origin.lat], [destination.lng, destination.lat]],
                    },
                    properties: {},
                },
                distance_km: fallbackDistanceKm,
                duration_minutes: Math.max(1, Math.round((fallbackDistanceKm / 65) * 60)),
                source: 'estimation interne',
            };

            if (!trackingMapboxToken) return fallback;

            const url = new URL(`https://api.mapbox.com/directions/v5/mapbox/driving/${origin.lng},${origin.lat};${destination.lng},${destination.lat}`);
            url.searchParams.set('geometries', 'geojson');
            url.searchParams.set('overview', 'full');
            url.searchParams.set('access_token', trackingMapboxToken);

            try {
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });

                if (!response.ok) return fallback;

                const payload = await response.json();
                const route = payload.routes?.[0];

                return route?.geometry ? {
                    feature: {
                        type: 'Feature',
                        geometry: route.geometry,
                        properties: {},
                    },
                    distance_km: Number(route.distance || 0) / 1000,
                    duration_minutes: Math.max(1, Math.round(Number(route.duration || 0) / 60)),
                    source: 'Mapbox voiture',
                } : fallback;
            } catch (error) {
                return fallback;
            }
        };

        const setTrackingRouteSummary = (message) => {
            const summary = document.getElementById('tracking_route_summary');
            if (summary) summary.textContent = message;
        };

        const formatTrackingRouteDuration = (minutes) => {
            const safeMinutes = Math.max(0, Math.round(Number(minutes || 0)));
            const hours = Math.floor(safeMinutes / 60);
            const remainingMinutes = safeMinutes % 60;

            if (hours === 0) return `${remainingMinutes} min`;

            return remainingMinutes > 0 ? `${hours}h${String(remainingMinutes).padStart(2, '0')}` : `${hours}h`;
        };

        const trackingHaversineDistanceKm = (fromLat, fromLng, toLat, toLng) => {
            const earthRadiusKm = 6371;
            const toRadians = (value) => value * Math.PI / 180;
            const latDelta = toRadians(toLat - fromLat);
            const lngDelta = toRadians(toLng - fromLng);
            const a = Math.sin(latDelta / 2) ** 2
                + Math.cos(toRadians(fromLat)) * Math.cos(toRadians(toLat)) * Math.sin(lngDelta / 2) ** 2;

            return earthRadiusKm * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
        };

        const setTrackingDayRouteSummary = (content) => {
            const summary = document.getElementById('tracking_day_route_summary');
            if (summary) summary.innerHTML = content;
        };

        const trackingRouteNumber = (value) => value === null || value === undefined || value === '' ? NaN : Number(value);

        const validTrackingPoint = (point) => Number.isFinite(point?.lat) && Number.isFinite(point?.lng);

        const sameTrackingDay = (leftDate, rightDate) => leftDate?.toDateString?.() === rightDate?.toDateString?.();

        const sameTrackingEvent = (left, right) => {
            if (!left || !right) return false;
            if (left === right) return true;

            return String(left.id || '') !== '' && String(left.id) === String(right.id || '');
        };

        const updateTrackingReassignButtonState = () => {
            if (!trackingReassignButton || !trackingReassignSelect) return;

            const selectedOption = trackingReassignSelect.selectedOptions[0];
            const currentTechnicianId = trackingReassignSelect.dataset.currentTechnicianId || '';
            const selectedTechnicianId = trackingReassignSelect.value || '';

            trackingReassignButton.disabled = !selectedTechnicianId
                || selectedTechnicianId === currentTechnicianId
                || Boolean(selectedOption?.disabled);
        };

        const updateTrackingReassignOptions = (serviceId, currentTechnicianId) => {
            if (!trackingReassignSelect) return;

            const normalizedServiceId = String(serviceId || '');
            const normalizedCurrentTechnicianId = String(currentTechnicianId || '');

            trackingReassignSelect.dataset.currentTechnicianId = normalizedCurrentTechnicianId;
            trackingReassignSelect.dataset.serviceId = normalizedServiceId;

            trackingReassignOptions.forEach((option) => {
                const baseLabel = option.dataset.label || option.textContent;
                const optionServiceIds = String(option.dataset.serviceIds || '')
                    .split(',')
                    .map((value) => value.trim())
                    .filter(Boolean);
                const isCurrentTechnician = option.value === normalizedCurrentTechnicianId;
                const coversService = !normalizedServiceId || optionServiceIds.includes(normalizedServiceId);

                option.disabled = !isCurrentTechnician && !coversService;
                option.textContent = `${baseLabel}${isCurrentTechnician ? ' (actuel)' : (!coversService ? ' (prestation non couverte)' : '')}`;
            });

            trackingReassignSelect.value = normalizedCurrentTechnicianId;
            updateTrackingReassignButtonState();
        };

        const trackingTechnicianHomePoint = (props) => ({
            kind: 'home',
            lat: trackingRouteNumber(props.technician_latitude),
            lng: trackingRouteNumber(props.technician_longitude),
            name: props.technician_address || 'Domicile',
            label: 'Domicile',
        });

        const trackingAppointmentPointFromEvent = (event, currentEvent) => {
            const props = event.extendedProps || {};

            return {
                kind: 'appointment',
                lat: trackingRouteNumber(props.latitude),
                lng: trackingRouteNumber(props.longitude),
                name: props.customer_name || props.service_label || event.title || 'RDV',
                label: 'RDV',
                event,
                isCurrent: sameTrackingEvent(event, currentEvent),
            };
        };

        const sameDayTrackingAppointments = (currentEvent) => {
            const props = currentEvent.extendedProps || {};
            const events = (trackingCalendar ? trackingCalendar.getEvents() : []).filter((event) => {
                const eventProps = event.extendedProps || {};

                return String(eventProps.technician_id || '') === String(props.technician_id || '')
                    && sameTrackingDay(event.start, currentEvent.start)
                    && Number.isFinite(trackingRouteNumber(eventProps.latitude))
                    && Number.isFinite(trackingRouteNumber(eventProps.longitude));
            });

            if (!events.some((event) => sameTrackingEvent(event, currentEvent))) {
                events.push(currentEvent);
            }

            return Array.from(new Map(events.map((event) => [String(event.id), event])).values())
                .filter((event) => event.start)
                .sort((left, right) => left.start - right.start);
        };

        const buildTrackingDayRouteSegments = (event) => {
            const props = event.extendedProps || {};
            const home = trackingTechnicianHomePoint(props);

            if (!validTrackingPoint(home)) return [];

            const appointmentPoints = sameDayTrackingAppointments(event)
                .map((appointmentEvent) => trackingAppointmentPointFromEvent(appointmentEvent, event))
                .filter(validTrackingPoint);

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

        const trackingFallbackCurrentSegment = (event) => {
            const props = event.extendedProps || {};
            const origin = {
                kind: 'origin',
                lat: trackingRouteNumber(props.origin_latitude),
                lng: trackingRouteNumber(props.origin_longitude),
                name: props.origin_name || props.origin_label || 'Origine',
                label: props.origin_label || 'Origine',
            };
            const destination = {
                kind: 'appointment',
                lat: trackingRouteNumber(props.latitude),
                lng: trackingRouteNumber(props.longitude),
                name: props.customer_name || event.title || 'RDV',
                label: 'RDV',
                isCurrent: true,
            };

            return validTrackingPoint(origin) && validTrackingPoint(destination)
                ? [{ from: origin, to: destination, isCurrent: true, badge: 'Trajet vers ce RDV' }]
                : [];
        };

        const enrichTrackingDaySegments = async (segments, renderRequestId) => {
            const enrichedSegments = [];

            for (const segment of segments) {
                const route = await fetchTrackingRoute(segment.from, segment.to);
                if (renderRequestId !== trackingDetailMapRenderRequestId) return null;
                enrichedSegments.push({ ...segment, route });
            }

            return enrichedSegments;
        };

        const trackingSegmentBounds = (segment) => {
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

        const renderTrackingDayRouteSummary = (segments, isLoading = false, activeIndex = null, onSelect = null) => {
            if (isLoading) {
                setTrackingDayRouteSummary(`
                    <div class="flex items-center justify-between gap-3">
                        <span style="color:var(--gc-text-soft);">Calcul de la journée du technicien...</span>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold" style="background:var(--gc-accent-soft);color:var(--gc-text);">En cours</span>
                    </div>
                `);
                return;
            }

            if (!segments || segments.length === 0) {
                setTrackingDayRouteSummary('<span style="color:var(--gc-text-soft);">Journée du technicien indisponible pour ce RDV.</span>');
                return;
            }

            const defaultActiveIndex = segments.findIndex((segment) => segment.isCurrent);
            const safeActiveIndex = Number.isInteger(activeIndex) && activeIndex >= 0 && activeIndex < segments.length
                ? activeIndex
                : Math.max(0, defaultActiveIndex);

            setTrackingDayRouteSummary(`
                <div class="mb-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em]" style="color:var(--gc-text-soft);">Journée du technicien</p>
                    <p class="mt-1 text-xs" style="color:var(--gc-text-soft);">Clique une ligne pour mettre son trajet en couleur. Les autres restent en pointillé.</p>
                </div>
                <div class="space-y-2">
                    ${segments.map((segment, index) => {
                        const isActive = index === safeActiveIndex;

                        return `
                        <button type="button" data-tracking-day-segment-index="${index}" class="flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-left transition hover:shadow-sm" style="border-color:${isActive ? 'var(--gc-accent)' : 'transparent'};background:${isActive ? 'var(--gc-accent-soft)' : '#f8fafc'};">
                            <div class="min-w-0">
                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" style="background:${isActive ? '#ffffff' : 'var(--gc-accent-soft)'};color:var(--gc-text);">${trackingEscapeHtml(segment.badge)}</span>
                                <p class="mt-1 truncate font-medium">${trackingEscapeHtml(segment.from.name)} → ${trackingEscapeHtml(segment.to.name)}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-semibold">${Number(segment.route?.distance_km || 0).toFixed(1)} km</p>
                                <p class="text-xs" style="color:var(--gc-text-soft);">${formatTrackingRouteDuration(segment.route?.duration_minutes)}</p>
                            </div>
                        </button>
                    `;
                    }).join('')}
                </div>
            `);

            document.querySelectorAll('[data-tracking-day-segment-index]').forEach((button) => {
                button.addEventListener('click', () => {
                    onSelect?.(Number(button.dataset.trackingDaySegmentIndex));
                });
            });
        };

        const renderTrackingDetailMap = async (event) => {
            const renderRequestId = ++trackingDetailMapRenderRequestId;
            const props = event.extendedProps;
            const map = ensureTrackingDetailMap();
            let segments = buildTrackingDayRouteSegments(event);

            setText('tracking_route_origin', props.origin_label ? `Depart: ${props.origin_label} - ${props.origin_name || '-'}` : null);

            if (!map) {
                setTrackingRouteSummary('Trajet non affiché.');
                renderTrackingDayRouteSummary([]);
                return;
            }

            if (segments.length === 0) {
                segments = trackingFallbackCurrentSegment(event);
            }

            if (segments.length === 0) {
                clearTrackingDetailMap();
                setTrackingRouteSummary('Coordonnées du RDV indisponibles.');
                renderTrackingDayRouteSummary([]);
                return;
            }

            if (!map.loaded()) {
                map.once('load', () => renderTrackingDetailMap(event));
                return;
            }

            clearTrackingDetailMap();
            setTrackingRouteSummary('Calcul du trajet...');
            renderTrackingDayRouteSummary([], true);

            const enrichedSegments = await enrichTrackingDaySegments(segments, renderRequestId);
            if (!enrichedSegments || renderRequestId !== trackingDetailMapRenderRequestId) return;

            const defaultActiveIndex = Math.max(0, enrichedSegments.findIndex((segment) => segment.isCurrent));

            const renderSelectedSegment = (activeSegmentIndex = defaultActiveIndex) => {
                if (renderRequestId !== trackingDetailMapRenderRequestId) return;

                const safeActiveIndex = Number.isInteger(activeSegmentIndex) && activeSegmentIndex >= 0 && activeSegmentIndex < enrichedSegments.length
                    ? activeSegmentIndex
                    : defaultActiveIndex;
                const activeSegment = enrichedSegments[safeActiveIndex] || enrichedSegments[0];

                setTrackingRouteSummary(`${Number(activeSegment.route?.distance_km || 0).toFixed(1)} km en voiture - environ ${formatTrackingRouteDuration(activeSegment.route?.duration_minutes)}.`);
                renderTrackingDayRouteSummary(enrichedSegments, false, safeActiveIndex, (selectedIndex) => {
                    renderSelectedSegment(selectedIndex);
                });

                clearTrackingDetailMap();

                const colors = selectedTechnicianColorMap();
                const color = colors[Number(props.technician_id)] || '#31424c';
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

                trackingDetailMarkers.push(new window.mapboxgl.Marker({ element: trackingMarkerElement(color, 'D') })
                    .setLngLat([enrichedSegments[0].from.lng, enrichedSegments[0].from.lat])
                    .addTo(map));
                bounds.extend([enrichedSegments[0].from.lng, enrichedSegments[0].from.lat]);

                enrichedSegments.forEach((segment) => {
                    [segment.from, segment.to].forEach((point) => bounds.extend([point.lng, point.lat]));
                    (segment.route?.feature?.geometry?.coordinates || []).forEach((coordinate) => bounds.extend(coordinate));

                    if (segment.to.kind === 'appointment') {
                        const key = segment.to.event?.id ? String(segment.to.event.id) : `${segment.to.lng},${segment.to.lat}`;

                        if (!appointmentMarkerKeys.has(key)) {
                            appointmentMarkerKeys.add(key);
                            trackingDetailMarkers.push(new window.mapboxgl.Marker({
                                element: trackingMarkerElement(segment.to.isCurrent ? '#31424c' : color, segment.to.isCurrent ? 'R' : String(appointmentMarkerKeys.size)),
                            })
                                .setLngLat([segment.to.lng, segment.to.lat])
                                .addTo(map));
                        }
                    }
                });

                orderedSegments.forEach((segment, index) => {
                    const sourceId = `tracking-detail-route-${index}`;
                    const layerId = `tracking-detail-route-${index}`;

                    if (!segment.route?.feature) return;

                    map.addSource(sourceId, { type: 'geojson', data: segment.route.feature });
                    map.addLayer({
                        id: layerId,
                        type: 'line',
                        source: sourceId,
                        layout: {
                            'line-cap': 'round',
                            'line-join': 'round',
                        },
                        paint: {
                            'line-color': segment.isHighlighted ? color : '#64748b',
                            'line-width': segment.isHighlighted ? 5 : 3,
                            'line-opacity': segment.isHighlighted ? 0.9 : 0.5,
                            ...(segment.isHighlighted ? {} : { 'line-dasharray': [1.5, 2.2] }),
                        },
                    });

                    const clickHandler = () => renderSelectedSegment(segment.originalIndex);
                    const enterHandler = () => { map.getCanvas().style.cursor = 'pointer'; };
                    const leaveHandler = () => { map.getCanvas().style.cursor = ''; };

                    map.on('click', layerId, clickHandler);
                    map.on('mouseenter', layerId, enterHandler);
                    map.on('mouseleave', layerId, leaveHandler);
                    trackingDetailMapLayerHandlers.push(
                        { event: 'click', layerId, handler: clickHandler },
                        { event: 'mouseenter', layerId, handler: enterHandler },
                        { event: 'mouseleave', layerId, handler: leaveHandler },
                    );
                });

                map.fitBounds(trackingSegmentBounds(activeSegment), {
                    padding: 64,
                    maxZoom: 14,
                    duration: 450,
                });
                map.resize();
            };

            renderSelectedSegment();
        };

        const closeTrackingAppointmentModal = () => {
            updateTrackingMailDelivery(null);
            trackingDetailMapRenderRequestId++;
            trackingAppointmentModal.classList.add('hidden');
            trackingCurrentDetailEvent = null;
            resetTrackingProblemSection();
            trackingMailPreviewAbortController?.abort();
            trackingMailPanel?.classList.add('hidden');
        };

        const openTrackingAppointmentModal = (event) => {
            trackingCurrentDetailEvent = event;
            const props = event.extendedProps;

            const dossierLink = document.getElementById('tracking-detail-dossier');
            if (dossierLink) {
                dossierLink.classList.toggle('hidden', !props.dossier_url);
                if (props.dossier_url) {
                    dossierLink.href = props.dossier_url;
                } else {
                    dossierLink.removeAttribute('href');
                }
            }

            const editButton = document.getElementById('tracking-open-edit');
            const quickButton = document.getElementById('tracking-quick-reschedule');
            if (quickButton) {
                quickButton.hidden = !props.quick_reschedule_url;
                if (props.quick_reschedule_url) quickButton.dataset.quickRescheduleUrl = props.quick_reschedule_url;
                else delete quickButton.dataset.quickRescheduleUrl;
            }
            const deleteButton = document.getElementById('tracking-delete-appointment');
            if (deleteButton) {
                deleteButton.hidden = props.can_cancel !== true || !event.start || new Date(event.start) <= new Date();
                deleteButton.disabled = false;
            }
            const deleteStatus = document.getElementById('tracking-delete-status');
            if (deleteStatus) deleteStatus.textContent = '';
            const postVisitLink = document.getElementById('tracking-detail-post-visit');
            if (postVisitLink) {
                postVisitLink.classList.toggle('hidden', !props.dossier_url);
                if (props.dossier_url) postVisitLink.href = `${props.dossier_url}#documents`;
                else postVisitLink.removeAttribute('href');
            }
            if (editButton) {
                editButton.disabled = props.can_edit === false || props.post_visit_locked === true;
                editButton.title = props.post_visit_locked ? 'Le contrôle est engagé : utilise le traitement après visite.' : (props.can_edit === false ? 'Ce rendez-vous historique est en lecture seule.' : '');
            }
            ['tracking-reassign-form', 'tracking-comment-form', 'tracking-mail-form'].forEach((id) => {
                document.getElementById(id)?.querySelectorAll('button,input,select,textarea').forEach((field) => {
                    field.disabled = props.can_edit === false;
                });
            });
            const serviceSelect = document.getElementById('tracking_edit_service_id');
            if (serviceSelect) {
                serviceSelect.querySelectorAll('[data-historical-service]').forEach((option) => option.remove());
                if (props.service_id && !Array.from(serviceSelect.options).some((option) => option.value === String(props.service_id))) {
                    const option = new Option(`${props.service_label} (historique)`, String(props.service_id));
                    option.dataset.historicalService = '1';
                    serviceSelect.add(option);
                }
            }
            const editValues = {
                customer_first_name: props.customer_first_name,
                customer_last_name: props.customer_last_name,
                customer_phone: props.customer_phone,
                technician_id: props.technician_id,
                service_id: props.service_id,
                comment: props.comment,
                updated_at: props.updated_at,
            };
            Object.entries(editValues).forEach(([key, value]) => {
                const field = document.getElementById(`tracking_edit_${key}`);
                if (field) field.value = value ?? '';
            });
            document.getElementById('tracking_detail_appointment_id').value = event.id;

            setText('tracking_detail_service', props.service_label);
            setText('tracking_detail_technician', props.technician_name);
            setText('tracking_detail_customer', props.customer_name);
            setText('tracking_detail_customer_phone', props.customer_phone);
            setText('tracking_detail_duration', props.duration_minutes ? `${props.duration_minutes} min` : '-');
            setText('tracking_detail_start', formatDateTime(event.start));
            setText('tracking_detail_end', formatDateTime(event.end));
            setText('tracking_detail_created_by', props.created_by_name);
            setText('tracking_detail_address', props.address);
            renderTrackingConnectorSummary(props);
            renderTrackingDetailComments(props.comments || []);
            renderTrackingDetailDocuments(props.documents || []);
            setTrackingDocumentsRefreshVisible(event);
            document.getElementById('tracking_detail_starts_at').value = formatDateTimeLocalInput(event.start);
            document.getElementById('tracking_detail_duration_minutes').value = props.duration_minutes || '';
            document.getElementById('tracking_detail_address_input').value = props.address || '';
            document.getElementById('tracking_detail_latitude').value = props.latitude || '';
            document.getElementById('tracking_detail_longitude').value = props.longitude || '';
            setTrackingDetailsStatus('');
            updateTrackingReassignOptions(props.service_id, props.technician_id);
            setTrackingReassignStatus('');
            trackingInitialComment = props.comment || '';
            document.getElementById('tracking_detail_comment').value = trackingInitialComment;
            document.getElementById('tracking_comment_status').classList.add('hidden');
            resetTrackingProblemSection();
            updateTrackingCommentButtonVisibility();
            resetTrackingMailComposer(event);
            if (props.can_edit === false) {
                ['tracking-reassign-form', 'tracking-comment-form', 'tracking-mail-form'].forEach((id) => {
                    document.getElementById(id)?.querySelectorAll('button,input,select,textarea').forEach((field) => {
                        field.disabled = true;
                    });
                });
            }
            trackingAppointmentModal.classList.remove('hidden');
            initTrackingDetailAddressAutocomplete();
            window.TechCalendarForms?.refresh(trackingDetailsForm);
            window.setTimeout(() => renderTrackingDetailMap(event), 80);
        };

        const selectedTechnicianIds = () => technicianCheckboxes
            .filter((checkbox) => checkbox.checked)
            .map((checkbox) => Number(checkbox.value));

        const chunkArray = (items, size) => {
            const chunks = [];

            for (let index = 0; index < items.length; index += size) {
                chunks.push(items.slice(index, index + size));
            }

            return chunks;
        };

        const showTrackingCalendarLoader = (chunkCount, technicianCount) => {
            trackingCalendarProgressBar.style.width = '0%';
            trackingCalendarLoadingDetail.textContent = `${technicianCount} technicien(s), ${chunkCount} paquet(s) à chargér.`;
            trackingCalendarLoading.classList.remove('hidden');
            trackingCalendarLoading.classList.add('flex');
        };

        const updateTrackingCalendarLoader = (loadedChunks, chunkCount, eventCount) => {
            const progress = chunkCount > 0 ? Math.round((loadedChunks / chunkCount) * 100) : 100;
            trackingCalendarProgressBar.style.width = `${progress}%`;
            trackingCalendarLoadingDetail.textContent = `Paquet ${loadedChunks}/${chunkCount} chargé - ${eventCount} RDV trouvé(s).`;
        };

        const hideTrackingCalendarLoader = () => {
            trackingCalendarLoading.classList.add('hidden');
            trackingCalendarLoading.classList.remove('flex');
        };

        const trackingCalendarFilters = () => ({
            service_id: trackingServiceFilter?.value || null,
            appointment_status: trackingStatusFilter?.value || 'all',
        });

        const setTrackingSearchStatus = (message = '', type = 'info') => {
            if (!trackingSearchStatus) return;

            trackingSearchStatus.textContent = message;
            trackingSearchStatus.style.color = type === 'error'
                ? '#9f1239'
                : (type === 'success' ? '#0f766e' : 'var(--gc-text-soft)');
            trackingSearchStatus.style.background = type === 'error'
                ? '#fff1f2'
                : (type === 'success' ? '#ecfdf5' : 'var(--gc-accent-soft)');
            trackingSearchStatus.classList.toggle('hidden', message === '');
        };

        const trackingSearchEyeIcon = () => `
            <svg viewBox="0 0 24 24" aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M2.25 12s3.5-6.75 9.75-6.75S21.75 12 21.75 12 18.25 18.75 12 18.75 2.25 12 2.25 12Z" />
                <circle cx="12" cy="12" r="3" />
            </svg>
        `;

        const renderTrackingSearchResults = (appointments) => {
            if (!trackingSearchResults || !trackingSearchSummary) return;

            trackingSearchResultEvents.clear();

            if (!appointments.length) {
                trackingSearchSummary.textContent = '0 RDV trouvé.';
                trackingSearchResults.innerHTML = '<div class="px-4 py-5 text-sm" style="color:var(--gc-text-soft);">Aucun RDV ne correspond à cette recherche.</div>';
                return;
            }

            appointments.forEach((appointment) => {
                const event = trackingNormalizeEventPayload(appointment);
                trackingSearchResultEvents.set(String(event.id), event);
            });

            trackingSearchSummary.textContent = `${appointments.length} RDV trouvé(s), 50 maximum affichés.`;
            trackingSearchResults.innerHTML = appointments.map((appointment) => {
                const event = trackingNormalizeEventPayload(appointment);
                const props = event.extendedProps || {};
                const fullAddress = trackingAppointmentFullAddress(props);
                const serviceLabel = props.service_label || trackingAppointmentServiceType(props);
                const statusLabel = props.is_mymar ? (props.visit_phase === 'after_works' ? 'MAR · Après travaux' : 'MAR · Visite initiale')
                    : (props.is_historical ? 'Historique' : (props.status === 'problem' ? 'Problème RDV' : 'Planifié'));
                const timelineLabel = new Date(event.end).getTime() <= Date.now() ? 'Passé'
                    : new Date(event.start).getTime() <= Date.now() ? 'En cours' : 'À venir';
                const statusStyle = props.is_historical
                    ? 'background:#f1f5f9;color:#334155;border-color:#94a3b8;'
                    : (props.status === 'problem'
                        ? 'background:#fff7ed;color:#9a3412;border-color:#fdba74;'
                        : 'background:#ecfdf5;color:#047857;border-color:#86efac;');

                return `
                    <article data-tracking-search-open="${trackingEscapeHtml(event.id)}" class="cursor-pointer grid grid-cols-1 gap-2 px-4 py-3 text-sm transition hover:bg-[color:var(--gc-accent-soft)] lg:grid-cols-[1.2fr_1fr_1fr_1.4fr_92px] lg:items-center lg:gap-3">
                        <div class="min-w-0">
                            <p class="truncate font-semibold" style="color:var(--gc-text);">${trackingEscapeHtml(props.customer_name || 'Client non renseigné')}</p>
                            <p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${trackingEscapeHtml([props.customer_phone, props.external_reference ? `Ref. ${props.external_reference}` : null].filter(Boolean).join(' · '))}</p>
                        </div>
                        <div class="min-w-0">
                            <p class="truncate font-medium" style="color:var(--gc-text);">${trackingEscapeHtml(props.technician_name || 'Technicien non renseigné')}</p>
                        </div>
                        <div>
                            <p class="font-medium" style="color:var(--gc-text);">${trackingEscapeHtml(formatDateTime(event.start))}</p>
                            <span class="mt-1 inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold" style="${statusStyle}">${trackingEscapeHtml(statusLabel)}</span>
                            <span class="mt-1 inline-flex rounded-full border border-slate-200 px-2 py-0.5 text-[11px] font-semibold">${timelineLabel}</span>
                        </div>
                        <div class="min-w-0">
                            <p class="truncate font-medium" style="color:var(--gc-text);">${trackingEscapeHtml(serviceLabel)}</p>
                            <p class="mt-0.5 truncate text-xs" style="color:var(--gc-text-soft);">${trackingEscapeHtml(fullAddress)}</p>
                        </div>
                        <div class="flex justify-end">
                            <button type="button" class="gc-btn-soft inline-flex items-center gap-2 px-3 py-1.5 text-xs" data-tracking-search-open="${trackingEscapeHtml(event.id)}" aria-label="Voir le RDV">
                                ${trackingSearchEyeIcon()}
                                Voir
                            </button>
                        </div>
                    </article>
                `;
            }).join('');
        };

        const showTrackingCounts = (counts = {}) => {
            const annotate = (select, totals, services = false) => {
                for (const option of select?.options || []) {
                    if (!option.value) continue;
                    option.dataset.baseLabel ??= option.textContent;
                    let total = totals?.[option.value];
                    if (services && totals) {
                        total = (total ?? 0) + (option.dataset.type === 'MAR' ? counts.mar_after_works : 0);
                    }
                    option.textContent = option.dataset.baseLabel + (Number.isSafeInteger(total) ? ' (' + total + ')' : '');
                }
            };
            annotate(trackingServiceFilter, counts.service_id, true);
            annotate(document.getElementById('tracking_search_source'), counts.source);
            annotate(document.getElementById('tracking_search_period'), counts.period);
        };
        let trackingSearchPage = 1;
        const runTrackingAppointmentSearch = async (page = 1) => {
            trackingSearchPage = page;
            if (!trackingSearchUrl || !trackingSearchSubmit) return;

            trackingSearchAbortController?.abort();
            const controller = new AbortController();
            trackingSearchAbortController = controller;
            trackingSearchSubmit.disabled = true;
            trackingSearchSubmit.textContent = 'Recherche...';
            setTrackingSearchStatus('Recherche des RDV en cours...');

            try {
                const response = await fetch(trackingSearchUrl, {
                    method: 'POST',
                    signal: controller.signal,
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        q: trackingSearchQuery?.value.trim() || null,
                        source: document.getElementById('tracking_search_source')?.value || 'all',
                        date_from: trackingSearchDateFrom?.value || null,
                        date_to: trackingSearchDateTo?.value || null,
                        technician_ids: selectedTechnicianIds(),
                        ...trackingCalendarFilters(),
                        period: document.getElementById('tracking_search_period')?.value || 'all',
                        sort: document.getElementById('tracking_search_sort')?.value || 'starts_desc',
                        limit: Number(document.getElementById('tracking_search_limit')?.value || 50),
                        page: trackingSearchPage,
                    }),
                });
                const payload = await response.json();

                if (controller !== trackingSearchAbortController) return;

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : payload?.message;
                    throw new Error(firstError || 'Recherche impossible.');
                }

                renderTrackingSearchResults(payload.appointments || []);
                if (!document.getElementById('tracking-list-panel')?.classList.contains('hidden')) {
                    showTrackingCounts(payload.filter_counts);
                }
                const marCoverage = document.getElementById('tracking-search-mar-coverage');
                if (marCoverage) marCoverage.textContent = payload.mymar?.message || '';
                if (trackingSearchSummary) trackingSearchSummary.textContent = `${payload.total ?? payload.count} RDV · page ${payload.page || 1}/${payload.last_page || 1}`;
                const previousPage = document.getElementById('tracking-list-previous');
                const nextPage = document.getElementById('tracking-list-next');
                if (previousPage) previousPage.disabled = (payload.page || 1) <= 1;
                if (nextPage) nextPage.disabled = (payload.page || 1) >= (payload.last_page || 1);

                setTrackingSearchStatus(payload.count > 0 ? 'Recherche terminée.' : '', 'success');
            } catch (error) {
                if (error.name === 'AbortError' || controller !== trackingSearchAbortController) return;

                setTrackingSearchStatus(error.message || 'Recherche impossible.', 'error');
            } finally {
                if (controller === trackingSearchAbortController) {
                    trackingSearchSubmit.disabled = false;
                    trackingSearchSubmit.textContent = 'Rechercher';
                }
            }
        };

        const fetchTrackingEventsChunk = async (technicianIds, fetchInfo, signal) => {
            const response = await fetch(trackingEventsUrl, {
                method: 'POST',
                signal,
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': trackingCsrfToken,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    technician_ids: technicianIds,
                    start: fetchInfo.startStr,
                    end: fetchInfo.endStr,
                    ...trackingCalendarFilters(),
                }),
            });
            const payload = await response.json();

            if (!response.ok) {
                const firstError = payload?.errors ? Object.values(payload.errors)[0][0] : payload?.message;
                throw new Error(firstError || 'Erreur calendrier.');
            }

            return { events: payload.events || [], mymar: payload.mymar };
        };

        const loadTrackingEventsInBatches = async (technicianIds, fetchInfo) => {
            trackingEventsAbortController?.abort();

            const requestId = ++trackingEventsRequestId;
            const controller = new AbortController();
            trackingEventsAbortController = controller;
            const chunks = chunkArray(technicianIds, trackingEventsBatchSize);
            const events = [];
            const mymarStatuses = [];

            showTrackingCalendarLoader(chunks.length, technicianIds.length);

            try {
                for (const [index, chunk] of chunks.entries()) {
                    const chunkPayload = await fetchTrackingEventsChunk(chunk, fetchInfo, controller.signal);

                    if (requestId !== trackingEventsRequestId) {
                        return null;
                    }

                    events.push(...chunkPayload.events);
                    mymarStatuses.push(chunkPayload.mymar);
                    updateTrackingCalendarLoader(index + 1, chunks.length, events.length);
                }

                window.CofracMymarCalendar?.setStatus('tracking-mymar-status', window.CofracMymarCalendar.combineStatuses(mymarStatuses));
                return events;
            } finally {
                if (requestId === trackingEventsRequestId) {
                    window.setTimeout(hideTrackingCalendarLoader, 220);
                }
            }
        };

        const generatedTechnicianColor = (index) => {
            const hue = Math.round((index * 137.508) % 360);

            return `hsl(${hue} 74% 34%)`;
        };

        const trackingColorToRgb = (color) => {
            if (!color) return null;

            if (color.startsWith('#')) {
                const hex = color.replace('#', '');
                const normalized = hex.length === 3
                    ? hex.split('').map((part) => part + part).join('')
                    : hex;

                return {
                    r: parseInt(normalized.slice(0, 2), 16),
                    g: parseInt(normalized.slice(2, 4), 16),
                    b: parseInt(normalized.slice(4, 6), 16),
                };
            }

            const hslMatch = color.match(/hsl\((\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)%\s+(\d+(?:\.\d+)?)%\)/);
            if (!hslMatch) return null;

            const h = Number(hslMatch[1]) / 360;
            const s = Number(hslMatch[2]) / 100;
            const l = Number(hslMatch[3]) / 100;
            const hueToRgb = (p, q, t) => {
                if (t < 0) t += 1;
                if (t > 1) t -= 1;
                if (t < 1 / 6) return p + (q - p) * 6 * t;
                if (t < 1 / 2) return q;
                if (t < 2 / 3) return p + (q - p) * (2 / 3 - t) * 6;

                return p;
            };

            if (s === 0) {
                const grey = Math.round(l * 255);

                return { r: grey, g: grey, b: grey };
            }

            const q = l < 0.5 ? l * (1 + s) : l + s - l * s;
            const p = 2 * l - q;

            return {
                r: Math.round(hueToRgb(p, q, h + 1 / 3) * 255),
                g: Math.round(hueToRgb(p, q, h) * 255),
                b: Math.round(hueToRgb(p, q, h - 1 / 3) * 255),
            };
        };

        const trackingTextColorForBackground = (backgroundColor) => {
            const rgb = trackingColorToRgb(backgroundColor);
            if (!rgb) return '#ffffff';

            const luminance = ((0.299 * rgb.r) + (0.587 * rgb.g) + (0.114 * rgb.b)) / 255;

            return luminance > 0.58 ? '#17202a' : '#ffffff';
        };

        const trackingTechnicianColorMap = () => {
            const colors = {};
            const usedColors = new Set();

            technicianCheckboxes.forEach((checkbox, index) => {
                let color = routeColors[index] || generatedTechnicianColor(index);
                let fallbackIndex = index;

                while (usedColors.has(color)) {
                    fallbackIndex += routeColors.length;
                    color = generatedTechnicianColor(fallbackIndex);
                }

                usedColors.add(color);
                colors[Number(checkbox.value)] = color;
            });

            return colors;
        };

        const trackingTechnicianThemeMap = () => {
            const colors = trackingTechnicianColorMap();

            return Object.fromEntries(Object.entries(colors).map(([id, backgroundColor]) => [
                id,
                {
                    backgroundColor,
                    borderColor: backgroundColor,
                    textColor: trackingTextColorForBackground(backgroundColor),
                },
            ]));
        };

        const selectedTechnicianColorMap = () => trackingTechnicianColorMap();

        const updateLegend = () => {
            const themes = trackingTechnicianThemeMap();
            const selectedCheckboxes = technicianCheckboxes.filter((checkbox) => checkbox.checked);
            selectedTechCount.textContent = selectedCheckboxes.length;
            calendarHelper.textContent = selectedCheckboxes.length > 0
                ? 'Le calendrier affiche uniquement les techniciens cochés.'
                : 'Coche au moins un technicien pour afficher ses rendez-vous.';

            calendarLegend.innerHTML = selectedCheckboxes.map((checkbox) => `
                <span class="inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-semibold shadow-sm" style="border-color:${themes[Number(checkbox.value)]?.borderColor || 'var(--gc-border)'};background:${themes[Number(checkbox.value)]?.backgroundColor || '#31424c'};color:${themes[Number(checkbox.value)]?.textColor || '#ffffff'};">
                    <span style="display:inline-block;width:8px;height:8px;border-radius:9999px;background:currentColor;opacity:.9;"></span>
                    ${trackingEscapeHtml(checkbox.dataset.name)}
                </span>
            `).join('');
        };

        const styleTrackingEvent = (event) => {
            if (window.CofracMymarCalendar?.isMymar(event)) return event;
            if (event.extendedProps?.is_historical) {
                return {...event, backgroundColor: '#f1f5f9', borderColor: '#64748b', textColor: '#334155', classNames: ['appointment-historical']};
            }
            const isProblem = event.extendedProps?.status === 'problem';
            const themes = trackingTechnicianThemeMap();
            const theme = themes[event.extendedProps?.technician_id] || {
                backgroundColor: '#31424c',
                borderColor: '#31424c',
                textColor: '#ffffff',
            };

            return {
                ...event,
                backgroundColor: isProblem ? '#fff7ed' : theme.backgroundColor,
                borderColor: isProblem ? '#f97316' : theme.borderColor,
                textColor: isProblem ? '#9a3412' : theme.textColor,
                classNames: [
                    ...(isProblem ? ['appointment-problem'] : []),
                ],
            };
        };

        const applyTrackingEventStyle = (event) => {
            if (window.CofracMymarCalendar?.isMymar(event)) return;
            const isProblem = event.extendedProps?.status === 'problem';
            const themes = trackingTechnicianThemeMap();
            const theme = themes[event.extendedProps?.technician_id] || {
                backgroundColor: '#31424c',
                borderColor: '#31424c',
                textColor: '#ffffff',
            };

            event.setProp('backgroundColor', isProblem ? '#fff7ed' : theme.backgroundColor);
            event.setProp('borderColor', isProblem ? '#f97316' : theme.borderColor);
            event.setProp('textColor', isProblem ? '#9a3412' : theme.textColor);
            event.setProp('classNames', [
                ...(isProblem ? ['appointment-problem'] : []),
            ]);
        };

        const refetchCalendar = () => {
            updateLegend();
            if (trackingCalendar) trackingCalendar.refetchEvents();
        };
        document.addEventListener('cofrac:mymar:updated', refetchCalendar);

        document.addEventListener('techcalendar:appointment-rescheduled', () => {
            closeTrackingAppointmentModal();
            refetchCalendar();
            const list = document.getElementById('tracking-list-panel');
            if (list && !list.classList.contains('hidden')) void runTrackingAppointmentSearch(trackingSearchPage);
        });

        const refreshTrackingAfterAbsence = () => {
            hideTrackingAppointmentTooltip();
            refetchCalendar();
            const listPanel = document.getElementById('tracking-list-panel');
            if (listPanel && !listPanel.classList.contains('hidden')) {
                void runTrackingAppointmentSearch(trackingSearchPage);
            }
        };
        window.addEventListener('planning:absences-created', refreshTrackingAfterAbsence);

        const applyTechnicianFilter = () => {
            const query = technicianFilterInput.value.trim().toLowerCase();

            technicianCards.forEach((card) => {
                card.classList.toggle('hidden', query !== '' && !card.dataset.search.includes(query));
            });
        };

        const applyInitialTechnicianSelection = () => {
            if (trackingInitialTechnicianIds.size === 0) return;

            technicianCheckboxes.forEach((checkbox) => {
                checkbox.checked = trackingInitialTechnicianIds.has(String(checkbox.value));
            });
        };

        const openInitialTrackingAppointment = (events) => {
            if (!trackingPendingAppointmentId) return;

            const appointment = events.find((event) => String(event.id) === trackingPendingAppointmentId);
            if (!appointment) return;

            // Open only an authorized event already loaded by the calendar, and only once.
            trackingPendingAppointmentId = null;
            openTrackingAppointmentModal(appointment);
        };

        const initTrackingCalendar = () => {
            const calendarEl = document.getElementById('tracking-calendar');
            const TrackingCalendar = window.CofracNativeCalendar?.Calendar || window.FullCalendar?.Calendar;
            if (!calendarEl || !TrackingCalendar || trackingCalendar) return;

            trackingCalendar = new TrackingCalendar(calendarEl, {
                @can('create', \App\Models\TechnicianAbsence::class)
                customButtons: { blockAbsence: { text: 'Bloquer une demi-journée', click: (event, button) => {
                    window.dispatchEvent(new CustomEvent('planning:absence-open', { detail: {
                        date: window.TechCalendarDateTime.formatAppointmentInput(trackingCalendar.getDate()).slice(0, 10),
                        period: 'morning', technician_ids: technicianCheckboxes.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value), trigger: button,
                    } }));
                } } },
                @endcan
                nativeResources: () => technicianCheckboxes.filter(checkbox => checkbox.checked).map(checkbox => ({ id: checkbox.value, name: checkbox.dataset.name })),
                initialView: 'timeGridWeek',
                initialDate: trackingInitialDate || undefined,
                locale: 'fr',
                firstDay: 1,
                buttonText: {
                    today: "Aujourd'hui",
                    month: 'Mois',
                    week: 'Semaine',
                    day: 'Jour',
                    list: 'Liste',
                },
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: '@can('create', \App\Models\TechnicianAbsence::class)blockAbsence @endcan dayGridMonth,timeGridWeek,timeGridDay,listWeek',
                },
                titleFormat: {
                    year: 'numeric',
                    month: 'long',
                    day: 'numeric',
                },
                dayHeaderFormat: {
                    weekday: 'short',
                    day: 'numeric',
                    month: 'numeric',
                },
                slotLabelFormat: {
                    hour: '2-digit',
                    minute: '2-digit',
                    hour12: false,
                },
                eventTimeFormat: {
                    hour: '2-digit',
                    minute: '2-digit',
                    hour12: false,
                },
                slotMinTime: '07:00:00',
                slotMaxTime: '21:00:00',
                height: 780,
                nowIndicator: true,
                hiddenDays: [0],
                allDaySlot: false,
                eventsSet: openInitialTrackingAppointment,
	                events: async (fetchInfo, succèssCallback, failureCallback) => {
	                    const technicianIds = selectedTechnicianIds();
	
	                    if (technicianIds.length === 0) {
	                        window.CofracMymarCalendar?.setStatus('tracking-mymar-status', null);
	                        trackingEventsAbortController?.abort();
	                        trackingEventsRequestId++;
	                        hideTrackingCalendarLoader();
	                        succèssCallback([]);
	                        return;
	                    }
	
	                    try {
	                        const events = await loadTrackingEventsInBatches(technicianIds, fetchInfo);

	                        if (events === null) {
	                            succèssCallback([]);
	                            return;
	                        }

	                        succèssCallback(events.map(styleTrackingEvent));
	                    } catch (error) {
	                        if (error.name === 'AbortError') {
	                            succèssCallback([]);
	                            return;
	                        }

	                        trackingCalendarLoadingDetail.textContent = error.message || 'Impossible de chargér le calendrier.';
	                        failureCallback(error);
	                    }
	                },
                eventContent: (arg) => {
                    if (window.CofracMymarCalendar?.isMymar(arg.event)) return window.CofracMymarCalendar.content(arg.event);
                    const props = arg.event.extendedProps || {};
                    const time = arg.timeText ? `<span class="font-semibold">${trackingEscapeHtml(arg.timeText)}</span>` : '';
                    const technicianName = props.technician_name || 'Technicien non renseigné';
                    const serviceLabel = props.service_label || trackingAppointmentServiceType(props);
                    const fullAddress = trackingAppointmentFullAddress(props);

                    return {
                        html: `
                            <div class="min-w-0 leading-tight">
                                <div class="truncate text-[11px] font-semibold">${props.is_historical ? 'Historique · ' : ''}${time} ${trackingEscapeHtml(technicianName)}</div>
                                <div class="truncate text-[11px]">${trackingEscapeHtml(serviceLabel)}</div>
                                <div class="truncate text-[10px] opacity-90">${trackingEscapeHtml(fullAddress)}</div>
                            </div>
                        `,
                    };
                },
                eventDidMount: (info) => {
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return window.CofracMymarCalendar.mount(info);
	                    const props = info.event.extendedProps;
                    if (props.status === 'problem') {
                        info.el.style.borderWidth = '2px';
                    }

                    const fullAddress = trackingAppointmentFullAddress(props);
                    const serviceLabel = props.service_label || trackingAppointmentServiceType(props);

                    info.el.setAttribute('aria-label', [
                        props.is_historical ? 'Historique, lecture seule' : null,
                        props.status === 'problem' ? 'Problème RDV' : null,
                        props.technician_name ? `Technicien: ${props.technician_name}` : null,
                        serviceLabel ? `Type de RDV: ${serviceLabel}` : null,
                        fullAddress ? `Adresse: ${fullAddress}` : null,
                        props.customer_name ? `Client: ${props.customer_name}` : null,
                        props.customer_phone ? `Téléphone: ${props.customer_phone}` : null,
                        props.duration_minutes ? `Durée: ${props.duration_minutes} min` : null,
	                        props.created_by_name ? `Créé par: ${props.created_by_name}` : null,
                        props.comment,
                    ].filter(Boolean).join(' - '));
                    info.el.tabIndex = 0;
                    const focus = () => {
                        const box = info.el.getBoundingClientRect();
                        showTrackingAppointmentTooltip({ clientX: box.left + box.width / 2, clientY: box.top }, info.event, info.el);
                    };
                    info.el._trackingAppointmentTooltipFocus = focus;
                    info.el.addEventListener('focus', focus);
                    info.el.addEventListener('blur', hideTrackingAppointmentTooltip);
                },
                eventWillUnmount: (info) => {
                    info.el.removeEventListener('mousemove', info.el._trackingAppointmentTooltipMoveHandler);
                    info.el.removeEventListener('focus', info.el._trackingAppointmentTooltipFocus);
                    info.el.removeEventListener('blur', hideTrackingAppointmentTooltip);
                    hideTrackingAppointmentTooltip();
                },
                eventMouseEnter: (info) => {
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return;
                    const moveHandler = (event) => moveTrackingAppointmentTooltip(event);

                    info.el._trackingAppointmentTooltipMoveHandler = moveHandler;
                    info.el.addEventListener('mousemove', moveHandler);
                    showTrackingAppointmentTooltip(info.jsEvent, info.event, info.el);
                },
                eventMouseLeave: (info) => {
                    const moveHandler = info.el._trackingAppointmentTooltipMoveHandler;

                    if (moveHandler) {
                        info.el.removeEventListener('mousemove', moveHandler);
                        delete info.el._trackingAppointmentTooltipMoveHandler;
                    }

                    hideTrackingAppointmentTooltip();
                },
                eventClick: (info) => {
                    info.jsEvent.preventDefault();
                    hideTrackingAppointmentTooltip();
                    if (window.CofracMymarCalendar?.isMymar(info.event)) return window.CofracMymarCalendar.open(info.event, info.el);
                    openTrackingAppointmentModal(info.event);
                },
            });

            trackingCalendar.render();
        };

        technicianFilterInput.addEventListener('input', applyTechnicianFilter);
        technicianCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', refetchCalendar));
        trackingServiceFilter?.addEventListener('change', refetchCalendar);
        trackingStatusFilter?.addEventListener('change', refetchCalendar);
        trackingResetFilters?.addEventListener('click', () => {
            if (trackingServiceFilter) trackingServiceFilter.value = '';
            if (trackingStatusFilter) trackingStatusFilter.value = 'all';
            refetchCalendar();
        });
        trackingSearchForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            runTrackingAppointmentSearch();
        });
        trackingSearchForm?.querySelectorAll('select').forEach(select => select.addEventListener('change', () => runTrackingAppointmentSearch(1)));
        trackingSearchReset?.addEventListener('click', () => {
            trackingSearchAbortController?.abort();
            if (trackingSearchQuery) trackingSearchQuery.value = '';
            if (trackingSearchDateFrom) trackingSearchDateFrom.value = '';
            if (trackingSearchDateTo) trackingSearchDateTo.value = '';
            const sourceFilter = document.getElementById('tracking_search_source');
            if (sourceFilter) sourceFilter.value = 'all';
            for (const [id, value] of [['period', 'all'], ['sort', 'starts_desc'], ['limit', '50']]) {
                const field = document.getElementById(`tracking_search_${id}`);
                if (field) field.value = value;
            }
            const marCoverage = document.getElementById('tracking-search-mar-coverage');
            if (marCoverage) marCoverage.textContent = '';
            trackingSearchResultEvents.clear();
            if (trackingSearchSummary) trackingSearchSummary.textContent = 'Aucune recherche lancée.';
            if (trackingSearchResults) {
                trackingSearchResults.innerHTML = '<div class="px-4 py-5 text-sm" style="color:var(--gc-text-soft);">Lance une recherche pour afficher les RDV ici.</div>';
            }
            setTrackingSearchStatus('');
            window.TechCalendarForms?.refresh(trackingSearchForm);
        });
        trackingSearchResults?.addEventListener('click', (event) => {
            const button = event.target.closest('[data-tracking-search-open]');
            if (!button) return;

            const appointmentId = button.dataset.trackingSearchOpen;
            const appointmentEvent = trackingSearchResultEvents.get(String(appointmentId));

            if (appointmentEvent) {
                hideTrackingAppointmentTooltip();
                if (window.CofracMymarCalendar?.isMymar(appointmentEvent)) window.CofracMymarCalendar.open(appointmentEvent, button);
                else openTrackingAppointmentModal(appointmentEvent);
            }
        });
        trackingReassignSelect?.addEventListener('change', updateTrackingReassignButtonState);

        trackingCoffracPlacedRefreshButton?.addEventListener('click', async () => {
            const url = trackingCoffracPlacedRefreshButton.dataset.refreshUrl;

            if (!url || trackingCoffracPlacedRefreshButton.disabled) return;

            renderTrackingCoffracPlacedRefreshButton({
                state: 'syncing',
                progress: 3,
                stage: 'Récupération des RDV Cofrac déjà placés lancée...',
            });
            trackingCoffracSyncAwaitingCompletion = true;
            trackingCoffracLastStatusState = 'syncing';
            setTrackingCoffracPlacedRefreshStatus('Synchro Cofrac lancée...', 'var(--gc-text-soft)');
            startTrackingCoffracSyncPolling();

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    if (response.status === 409 && payload.coffrac_api_status) {
                        renderTrackingCoffracPlacedRefreshButton(payload.coffrac_api_status);
                        trackingCoffracLastStatusState = payload.coffrac_api_status.state || trackingCoffracLastStatusState;
                        setTrackingCoffracPlacedRefreshStatus(
                            trackingCoffracStatusMessage(payload.coffrac_api_status) || payload.message || 'Synchronisation Cofrac déjà en cours.',
                            'var(--gc-text-soft)',
                        );
                        startTrackingCoffracSyncPolling();

                        return;
                    }

                    throw new Error(payload.message || 'Récupération Cofrac impossible.');
                }

                renderTrackingCoffracPlacedRefreshButton(payload.coffrac_api_status || {
                    state: 'syncing',
                    progress: 3,
                    stage: payload.message || 'Synchronisation Cofrac en cours...',
                });
                trackingCoffracLastStatusState = (payload.coffrac_api_status || {}).state || trackingCoffracLastStatusState;
                setTrackingCoffracPlacedRefreshStatus(
                    trackingCoffracStatusMessage(payload.coffrac_api_status || {}) || payload.message || 'Récupération lancée.',
                    'var(--gc-text-soft)',
                );
                startTrackingCoffracSyncPolling();
            } catch (error) {
                stopTrackingCoffracSyncPolling();
                trackingCoffracSyncAwaitingCompletion = false;
                trackingCoffracLastStatusState = 'unavailable';
                renderTrackingCoffracPlacedRefreshButton({ state: 'unavailable' });
                setTrackingCoffracPlacedRefreshStatus(error.message || 'Récupération Cofrac impossible.', '#9f1239');
            }
        });

        document.getElementById('select-visible-techs').addEventListener('click', () => {
            technicianCards
                .filter((card) => !card.classList.contains('hidden'))
                .forEach((card) => {
                    const checkbox = card.querySelector('.technician-checkbox');
                    if (checkbox) checkbox.checked = true;
                });
            refetchCalendar();
        });

        document.getElementById('clear-selected-techs').addEventListener('click', () => {
            technicianCheckboxes.forEach((checkbox) => {
                checkbox.checked = false;
            });
            refetchCalendar();
        });

        document.getElementById('tracking-detail-close').addEventListener('click', closeTrackingAppointmentModal);
        trackingAppointmentModal.addEventListener('click', (event) => {
            if (event.target.id === 'tracking-appointment-modal') closeTrackingAppointmentModal();
        });
        trackingProblemType?.addEventListener('change', syncTrackingProblemRecallFields);
        trackingMailToggle?.addEventListener('click', () => {
            const isHidden = trackingMailPanel?.classList.toggle('hidden');
            trackingMailToggle.textContent = isHidden ? 'Préparer un mail' : 'Masquer le mail';

            if (!isHidden) {
                updateTrackingMailDelivery(trackingMailAppointmentId);
                trackingMailRecipient?.focus();
                scheduleTrackingMailPreview(0);
            }
        });

        trackingMailTemplate?.addEventListener('change', () => {
            if (trackingMailSent) return;

            populateTrackingMailFromTemplate();
        });

        [trackingMailSubject, trackingMailBody].forEach((input) => {
            input?.addEventListener('input', () => {
                if (!trackingMailSent) {
                    scheduleTrackingMailPreview();
                }
            });
        });

        trackingMailForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            if (trackingMailSent || !trackingMailAppointmentId) return;

            const recipientEmail = trackingMailRecipient.value.trim();
            const subject = trackingMailSubject.value.trim();
            const markdownBody = trackingMailBody.value.trim();

            if (!recipientEmail || !subject || !markdownBody) {
                setTrackingMailStatus('Renseigne le destinataire, le sujet et le contenu.', 'error');
                return;
            }

            trackingMailSend.disabled = true;
            trackingMailSend.textContent = 'Envoi...';
            setTrackingMailStatus('Envoi du mail en cours...');

            try {
                const response = await fetch(trackingMailUrl(trackingMailSendUrlTemplate, trackingMailAppointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                    },
                    body: JSON.stringify({
                        mail_template_id: trackingMailTemplate ? Number(trackingMailTemplate.value || 0) || null : null,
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

                trackingMailSent = true;
                setTrackingMailFieldsDisabled(true);
                setTrackingMailStatus(payload.message || 'Demande d’envoi enregistrée.', 'success');
                trackingMailSend.textContent = 'Demande enregistrée';
                updateTrackingMailDelivery(trackingMailAppointmentId, payload.messages);
            } catch (error) {
                trackingMailSend.disabled = false;
                trackingMailSend.textContent = 'Envoyer le mail';
                setTrackingMailStatus(error.message || 'Envoi impossible.', 'error');
            }
        });

        trackingRefreshDocumentsButton?.addEventListener('click', async () => {
            const appointmentId = document.getElementById('tracking_detail_appointment_id').value;

            if (!appointmentId || trackingRefreshDocumentsButton.disabled) return;

            trackingRefreshDocumentsButton.disabled = true;
            trackingRefreshDocumentsButton.textContent = 'Mise à jour...';
            setTrackingDocumentsStatus('Vérification du dossier Cofrac en cours...');

            try {
                const response = await fetch(trackingCoffracRefreshUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': trackingCsrfToken,
                    },
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                    throw new Error(firstError || payload.message || 'Mise à jour Cofrac impossible.');
                }

                const documents = payload.documents || [];
                const comments = payload.comments || [];
                const detailEvent = trackingDetailEventById(appointmentId);

                if (detailEvent) {
                    trackingSetEventExtendedProp(detailEvent, 'documents', documents);
                    trackingSetEventExtendedProp(detailEvent, 'comments', comments);
                }

                renderTrackingDetailComments(comments);
                renderTrackingDetailDocuments(documents);
                setTrackingDocumentsStatus(payload.message || 'Documents mis à jour.', '#0f766e');
            } catch (error) {
                setTrackingDocumentsStatus(error.message || 'Mise à jour Cofrac impossible.', '#9f1239');
            } finally {
                trackingRefreshDocumentsButton.disabled = false;
                trackingRefreshDocumentsButton.textContent = 'Mettre à jour';
            }
        });

        document.getElementById('tracking-delete-appointment')?.addEventListener('click', async () => {
            const current = trackingCurrentDetailEvent;
            if (!current?.extendedProps?.can_cancel || !current.start || new Date(current.start) <= new Date()) return;
            const followUp = current.extendedProps.cancel_follow_up === true;
            const approved = await window.TechCalendarAppointments.confirm({
                title: followUp ? 'Annuler le nouveau contrôle ?' : 'Supprimer le rendez-vous ?',
                label: followUp ? 'Libérer le créneau' : 'Supprimer et remettre en prise de RDV',
                messages: [followUp ? 'Seul le nouveau créneau sera retiré. Le contrôle précédent sera conservé.' : 'Le créneau sera libéré et la prestation repassera en prise de RDV.',
                    'Les documents, la facturation et l’historique seront conservés.'],
            });
            if (!approved) return;
            const button = document.getElementById('tracking-delete-appointment');
            const feedback = document.getElementById('tracking-delete-status');
            button.disabled = true;
            try {
                const response = await fetch(trackingDeleteUrlTemplate.replace('__APPOINTMENT__', current.id), {
                    method: 'DELETE', credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': trackingCsrfToken },
                    body: JSON.stringify({ confirmed: true, updated_at: current.extendedProps.updated_at || null }),
                });
                const payload = await response.json();
                if (!response.ok) throw new Error(Object.values(payload.errors || {}).flat()[0] || payload.message || 'Suppression impossible.');
                trackingSearchResultEvents.delete(String(current.id));
                closeTrackingAppointmentModal();
                refetchCalendar();
                if (!document.getElementById('tracking-list-panel')?.classList.contains('hidden')) runTrackingAppointmentSearch(trackingSearchPage);
            } catch (error) { feedback.textContent = error.message || 'Suppression non confirmée. Actualise avant de réessayer.'; }
            finally { button.disabled = false; }
        });

        trackingDetailsForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            const appointmentId = document.getElementById('tracking_detail_appointment_id').value;
            const startsAt = document.getElementById('tracking_detail_starts_at').value;
            const durationMinutes = document.getElementById('tracking_detail_duration_minutes').value;
            const address = document.getElementById('tracking_detail_address_input').value.trim();
            const latitude = document.getElementById('tracking_detail_latitude').value;
            const longitude = document.getElementById('tracking_detail_longitude').value;
            const button = document.getElementById('tracking-save-details-btn');

            if (!appointmentId) return;

            button.disabled = true;
            button.textContent = 'Enregistrement...';
            setTrackingDetailsStatus('');

            try {
                const payload = await window.TechCalendarAppointments.request(trackingDetailsUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    starts_at: window.TechCalendarDateTime.serializeAppointmentInput(startsAt), duration_minutes: Number(durationMinutes), address,
                    latitude: latitude === '' ? null : Number(latitude), longitude: longitude === '' ? null : Number(longitude),
                    ...Object.fromEntries(['customer_first_name', 'customer_last_name', 'customer_phone', 'technician_id', 'service_id', 'comment', 'updated_at']
                        .map(key => [key, document.getElementById(`tracking_edit_${key}`)])
                        .filter(([, field]) => field).map(([key, field]) => [key, field.value])),
                });
                if (!payload) return;

                const updatedAppointment = payload.appointment || {};
                const detailEvent = trackingDetailEventById(appointmentId);

                if (detailEvent) {
                    trackingSetEventStart(detailEvent, updatedAppointment.start);
                    trackingSetEventEnd(detailEvent, updatedAppointment.end);
                    trackingSetEventExtendedProp(detailEvent, 'duration_minutes', updatedAppointment.duration_minutes);
                    trackingSetEventExtendedProp(detailEvent, 'address', updatedAppointment.address);
                    trackingSetEventExtendedProp(detailEvent, 'latitude', updatedAppointment.latitude);
                    trackingSetEventExtendedProp(detailEvent, 'longitude', updatedAppointment.longitude);
                    trackingSetEventExtendedProp(detailEvent, 'postal_code', updatedAppointment.postal_code);
                    trackingSetEventExtendedProp(detailEvent, 'city', updatedAppointment.city);
                    trackingSetEventExtendedProp(detailEvent, 'location_label', updatedAppointment.location_label);
                    window.setTimeout(() => renderTrackingDetailMap(detailEvent), 180);
                }

                setText('tracking_detail_duration', updatedAppointment.duration_minutes ? `${updatedAppointment.duration_minutes} min` : '-');
                setText('tracking_detail_start', formatDateTime(updatedAppointment.start));
                setText('tracking_detail_end', formatDateTime(updatedAppointment.end));
                setText('tracking_detail_address', updatedAppointment.address);
                if (payload.event) {
                    const refreshed = trackingNormalizeEventPayload(payload.event);
                    trackingCurrentDetailEvent = refreshed;
                    trackingSearchResultEvents.set(String(refreshed.id), refreshed);
                    document.getElementById('tracking-edit-modal')?.classList.add('hidden');
                    openTrackingAppointmentModal(refreshed);
                }
                const paired = await window.TechCalendarLinkedLotBooking?.(payload.linked_lot_offer);
                setTrackingDetailsStatus(paired?.message || 'Rendez-vous mis à jour.');

                refetchCalendar();
                if (!document.getElementById('tracking-list-panel')?.classList.contains('hidden')) void runTrackingAppointmentSearch(trackingSearchPage);
            } catch (error) {
                setTrackingDetailsStatus(error.message || 'Impossible de modifier le RDV.', '#9f1239');
            } finally {
                button.disabled = false;
                button.textContent = 'Enregistrer';
            }
        });

        trackingCommentInput?.addEventListener('input', updateTrackingCommentButtonVisibility);

        trackingCommentForm.addEventListener('submit', async (event) => {
            event.preventDefault();

            const appointmentId = document.getElementById('tracking_detail_appointment_id').value;
            const comment = document.getElementById('tracking_detail_comment').value;
            const status = document.getElementById('tracking_comment_status');
            const button = trackingSaveCommentButton;

            if (!appointmentId || !button) return;

            button.disabled = true;
            button.textContent = 'Enregistrement...';
            status.classList.add('hidden');

            try {
                const response = await fetch(trackingCommentUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ comment }),
                });
                const payload = await response.json();

                if (!response.ok) throw new Error(payload?.message || 'Erreur commentaire.');

                const detailEvent = trackingDetailEventById(appointmentId);
                if (detailEvent) trackingSetEventExtendedProp(detailEvent, 'comment', payload.comment || '');
                trackingInitialComment = payload.comment || '';
                updateTrackingCommentButtonVisibility();

                status.style.color = '#0f766e';
                status.textContent = 'Commentaire enregistré.';
                status.classList.remove('hidden');
            } catch (error) {
                status.style.color = '#9f1239';
                status.textContent = 'Impossible d’enregistrer le commentaire.';
                status.classList.remove('hidden');
            } finally {
                button.disabled = false;
                button.textContent = 'Enregistrer mon commentaire';
            }
        });

        trackingReassignForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            const appointmentId = document.getElementById('tracking_detail_appointment_id').value;
            const technicianId = trackingReassignSelect?.value;

            if (!appointmentId || !technicianId || !trackingReassignButton) return;

            trackingReassignButton.disabled = true;
            trackingReassignButton.textContent = 'Reaffectation...';
            setTrackingReassignStatus('');

            try {
                const payload = await window.TechCalendarAppointments.request(trackingReassignUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    technician_id: Number(technicianId), updated_at: trackingCurrentDetailEvent?.extendedProps?.updated_at || null,
                });
                if (!payload) return;

                const technician = payload.technician || {};
                const targetCheckbox = technicianCheckboxes.find((checkbox) => String(checkbox.value) === String(technician.id));

                if (targetCheckbox && !targetCheckbox.checked) {
                    targetCheckbox.checked = true;
                }

                setText('tracking_detail_technician', technician.name);
                updateTrackingReassignOptions(trackingReassignSelect.dataset.serviceId, technician.id);

                const detailEvent = trackingDetailEventById(appointmentId);
                if (detailEvent) {
                    trackingSetEventTitle(detailEvent, `${technician.name || 'Technicien'} | ${detailEvent.extendedProps?.customer_name || ''}`);
                    trackingSetEventExtendedProp(detailEvent, 'technician_id', technician.id);
                    if (payload.updated_at) trackingSetEventExtendedProp(detailEvent, 'updated_at', payload.updated_at);
                    trackingSetEventExtendedProp(detailEvent, 'technician_name', technician.name);
                    trackingSetEventExtendedProp(detailEvent, 'technician_address', technician.address);
                    trackingSetEventExtendedProp(detailEvent, 'technician_latitude', technician.latitude);
                    trackingSetEventExtendedProp(detailEvent, 'technician_longitude', technician.longitude);
                    trackingSetEventExtendedProp(detailEvent, 'origin_latitude', technician.latitude);
                    trackingSetEventExtendedProp(detailEvent, 'origin_longitude', technician.longitude);
                    trackingSetEventExtendedProp(detailEvent, 'origin_name', technician.address || 'Domicile technicien');
                    trackingSetEventExtendedProp(detailEvent, 'origin_label', 'Domicile');
                    if (typeof detailEvent.setProp === 'function') applyTrackingEventStyle(detailEvent);
                }

                const paired = await window.TechCalendarLinkedLotBooking?.(payload.linked_lot_offer);
                setTrackingReassignStatus(paired?.message || 'Rendez-vous réaffecté.');
                refetchCalendar();
                if (!document.getElementById('tracking-list-panel')?.classList.contains('hidden')) void runTrackingAppointmentSearch(trackingSearchPage);

                if (detailEvent) {
                    window.setTimeout(() => renderTrackingDetailMap(detailEvent), 180);
                }
            } catch (error) {
                setTrackingReassignStatus(error.message || 'Impossible de réaffecter le RDV.', '#9f1239');
            } finally {
                trackingReassignButton.textContent = 'Réaffecter';
                updateTrackingReassignButtonState();
            }
        });

        document.getElementById('tracking-problem-appointment-btn').addEventListener('click', async () => {
            const appointmentId = document.getElementById('tracking_detail_appointment_id').value;
            const status = document.getElementById('tracking_comment_status');
            const button = document.getElementById('tracking-problem-appointment-btn');

            if (!appointmentId) return;

            let problemPayload = null;
            try {
                problemPayload = trackingProblemPayloadFromFields();
            } catch (error) {
                status.style.color = '#9f1239';
                status.textContent = error.message || 'Signalement impossible.';
                status.classList.remove('hidden');
                return;
            }

            button.disabled = true;
            button.textContent = 'Signalement...';
            status.classList.add('hidden');

            try {
                const response = await fetch(trackingProblemUrlTemplate.replace('__APPOINTMENT__', appointmentId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(problemPayload),
                });
                const payload = await response.json();

                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors)[0][0] : 'Impossible de déclarer le problème RDV.';
                    throw new Error(firstError);
                }

                const detailEvent = trackingDetailEventById(appointmentId);
                if (detailEvent) {
                    trackingSetEventExtendedProp(detailEvent, 'comment', payload.comment || problemPayload.comment);
                    trackingSetEventExtendedProp(detailEvent, 'status', payload.status || 'problem');
                    trackingSetEventExtendedProp(detailEvent, 'problem_reported_at', payload.problem_reported_at || new Date().toISOString());
                    trackingSetEventExtendedProp(detailEvent, 'problem_type', payload.problem_type || problemPayload.problem_type);
                    trackingSetEventExtendedProp(detailEvent, 'recall_date', payload.recall_date || problemPayload.recall_date);
                    trackingSetEventExtendedProp(detailEvent, 'recall_time', payload.recall_time || problemPayload.recall_time);
                    if (typeof detailEvent.setProp === 'function') applyTrackingEventStyle(detailEvent);
                }

                trackingInitialComment = payload.comment || problemPayload.comment;
                if (trackingNativeDossiers) {
                    trackingCalendarEventById(appointmentId)?.remove();
                    refetchCalendar();
                }
                resetTrackingProblemSection();
                updateTrackingCommentButtonVisibility();
                status.style.color = '#92400e';
                status.textContent = 'Problème RDV déclaré.';
                status.classList.remove('hidden');
            } catch (error) {
                status.style.color = '#9f1239';
                status.textContent = error.message || 'Impossible de déclarer le problème RDV.';
                status.classList.remove('hidden');
            } finally {
                button.disabled = false;
                button.textContent = 'Déclarer le problème RDV';
            }
        });

        applyInitialTechnicianSelection();
        window.addEventListener('cofrac:native-calendar-ready', initTrackingCalendar, { once: true });
        initTrackingCalendar();
        updateLegend();
        if (!@json((bool) config('crm.v2_enabled'))) subscribeTrackingCoffracSync();
        @include('planner.partials.tracking-views-script')

        window.addEventListener('techcalendar:layout-resized', () => {
            trackingCalendar?.updateSize();
        });
    </script>
</x-layouts.app>
