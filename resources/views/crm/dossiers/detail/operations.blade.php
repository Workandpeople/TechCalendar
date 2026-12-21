<section id="prestations" class="gc-card gc-dossier-panel" aria-labelledby="dossier-status-title">
    <header class="gc-dossier-panel-heading"><h2 id="dossier-status-title"><x-nav-icon name="services" />Statut et fiches <span class="gc-dossier-count">{{ $dossier->operations->count() }}</span></h2></header>
    <div class="gc-dossier-panel-body">
        <p class="text-xs text-slate-500">Quitter « RDV en attente de visite » libère le créneau à venir lorsque la visite ne porte pas déjà une preuve de contrôle. Les documents et les visites déjà traitées restent dans l’historique.</p>
        @if ($dossier->operations->isEmpty())
            <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Aucune fiche/prestation associée à ce dossier. Aucun état métier ne peut être déduit automatiquement : le dossier reste à vérifier, sans créer de visite ni de facturation.</p>
        @endif
        <ul class="mt-3 divide-y divide-slate-100">
            @foreach ($dossier->operations as $operation)
                @php
                    $state = \App\Services\Crm\DossierStatusCatalog::describe($operation->legacy_status)['key'];
                    $linkedAppointment = $operation->appointments->first();
                    $bookingAction = $bookingActions->get($operation->id);
                @endphp
                <li id="fiche-{{ $operation->id }}" class="gc-dossier-operation space-y-3 py-4">
                    <div><p class="font-medium" data-operation-label="{{ $operation->id }}">{{ ($operation->service?->name ?: $operation->legacy_service_name ?: 'Prestation à rapprocher') }}</p>
                        <form data-operation-service data-operation="{{ $operation->id }}" action="{{ route('v2.dossiers.operations.service', [$dossier, $operation]) }}" class="mt-2">
                            @csrf <input type="hidden" name="version" value="{{ $dossier->version }}">
                            <label class="gc-label" for="service-operation-{{ $operation->id }}">Fiche / prestation</label>
                            <select id="service-operation-{{ $operation->id }}" name="service_id" class="gc-input" data-searchable @disabled($operation->report_document_id || $billingSummary['tone'] !== 'slate' || $state === 'report')>
                                <option value="">Choisir une fiche</option>@foreach ($services as $service)
                                    @continue(!$service->coversEngagement($operation->lot_appointments_min_engagement_date) || !$service->coversEngagement($operation->lot_appointments_max_engagement_date))
                                    <option value="{{ $service->id }}" @selected($operation->service_id === $service->id)>{{ $service->name }}</option>@endforeach
                            </select><p class="mt-1 text-xs text-slate-500" role="status" data-service-feedback>Modification immédiate · Les horaires du RDV sont conservés.</p>
                        </form>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span data-operation-state><x-dossier-status :status="$operation->legacy_status" /></span>
                        <x-report-outcome :outcome="$operation->internalReportOutcome()" />
                        <span class="text-sm text-slate-500" data-operation-appointments-count>{{ $operation->appointments_count }} RDV lié(s)</span>
                    </div>
                    <div class="gc-dossier-operation-booking">
                        @if ($linkedAppointment)
                            <a data-operation-planning href="{{ route($planningRoute, ['appointment_id' => $linkedAppointment->id, 'technician_id' => $linkedAppointment->technician_id, 'date' => $linkedAppointment->starts_at?->toDateString()]) }}" target="_top" class="gc-link text-sm">Voir le RDV dans le planning</a>
                        @elseif (! $bookingAction && $state === 'pending' && $operation->lotAppointments->isEmpty())
                            <a data-operation-booking href="{{ route('planner.book', ['crm_appointment_id' => 'dossier-'.$operation->id]) }}" target="_top" class="gc-btn-primary">Planifier le RDV</a>
                        @endif
                        @if ($bookingAction)
                            @include('crm.dossiers.detail.booking-actions')
                            @unless ($linkedAppointment)<a data-operation-planning target="_top" class="gc-link text-sm" hidden>Voir le RDV dans le planning</a>@endunless
                        @endif
                    </div>
                    <p class="text-sm font-semibold text-sky-800" data-rescheduled-summary hidden></p>
                    @if (in_array($state, ['pending', 'problem', 'awaiting_visit']))
                        @include('crm.dossiers.detail.problem')
                    @endif
                    <details id="changer-etat-{{ $operation->id }}" class="gc-operation-workflow" @if (old('_operation') == $operation->id) open @endif>
                        <summary class="gc-btn-success"><x-nav-icon name="edit" />Changer l’état</summary>
                        <div class="mt-3">@include('crm.dossiers.detail.control-actions')</div>
                    </details>
                </li>
            @endforeach
        </ul>
    </div>
</section>
