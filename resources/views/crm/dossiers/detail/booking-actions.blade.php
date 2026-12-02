@if ($bookingOperation->appointments->isEmpty() && $bookingOperation->lotAppointments->isNotEmpty())
    @php
        $lotRow = $bookingOperation->lotAppointments->count() === 1 ? $bookingOperation->lotAppointments->first() : null;
        $bookingState = \App\Services\Crm\DossierStatusCatalog::describe($bookingOperation->legacy_status)['key'];
    @endphp
    @if (in_array($bookingState, ['pending', 'problem'], true) && $lotRow?->lot && \App\Services\Crm\LotDossiers::canPrepare($lotRow, $lotRow->lot))
        <a data-operation-booking class="gc-btn-primary" href="{{ route('planner.book', ['lot_appointment_id' => $lotRow->id]) }}" target="_top"><x-nav-icon name="planning" />Planifier le RDV</a>
    @endif
@else
    <div class="gc-dossier-booking-actions" role="group" aria-label="Planification du rendez-vous">
        <button type="button" class="gc-btn-warning" data-quick-reschedule-url="{{ route('v2.dossiers.appointments.reschedule', [$dossier, $bookingOperation], absolute: false) }}"><x-nav-icon name="planning" />Replacer rapidement</button>
        <a class="gc-btn-secondary" href="{{ route('planner.book', ['crm_appointment_id' => 'rebook-'.$bookingOperation->id]) }}" target="_top"><x-nav-icon name="planning" />Replanifier avec le planning</a>
    </div>
@endif
