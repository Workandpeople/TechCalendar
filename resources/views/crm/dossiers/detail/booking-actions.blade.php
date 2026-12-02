@php
    $bookingState = \App\Services\Crm\DossierStatusCatalog::describe($bookingOperation->legacy_status)['key'];
    $lotRow = $bookingOperation->lotAppointments->count() === 1 ? $bookingOperation->lotAppointments->first() : null;
@endphp
@if ($bookingState !== 'problem' && $bookingOperation->appointments->isEmpty() && $bookingOperation->lotAppointments->isNotEmpty())
    @if ($bookingState === 'pending' && $lotRow?->lot && \App\Services\Crm\LotDossiers::canPrepare($lotRow, $lotRow->lot))
        @if ($openPhysicalLotIds->contains($lotRow->lot_id))
            <a data-operation-booking class="gc-btn-primary" href="{{ route('planner.book', ['lot_appointment_id' => $lotRow->id]) }}" target="_top"><x-nav-icon name="planning" />Planifier le RDV</a>
        @else
            <p class="text-sm text-slate-600">Objectif physique du lot atteint. Pour placer une nouvelle ligne, fais ajuster l’objectif depuis le lot.</p>
        @endif
    @endif
@else
    <div class="gc-dossier-booking-actions" role="group" aria-label="Planification du rendez-vous">
        <button type="button" class="gc-btn-warning" data-quick-reschedule-url="{{ route('v2.dossiers.appointments.reschedule', [$dossier, $bookingOperation], absolute: false) }}"><x-nav-icon name="planning" />Replacer rapidement</button>
        <a class="gc-btn-secondary" href="{{ route('planner.book', ['crm_appointment_id' => 'rebook-'.$bookingOperation->id]) }}" target="_top"><x-nav-icon name="planning" />Replanifier avec le planning</a>
    </div>
@endif
