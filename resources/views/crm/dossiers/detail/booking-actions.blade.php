@php
    $bookingState = \App\Services\Crm\DossierStatusCatalog::describe($bookingOperation->legacy_status)['key'];
    $lotRow = $bookingOperation->lotAppointments->count() === 1 ? $bookingOperation->lotAppointments->first() : null;
    $firstLotBooking = $bookingState !== 'problem' && $bookingOperation->appointments->isEmpty() && $bookingOperation->lotAppointments->isNotEmpty();
    $canBookLotRow = $firstLotBooking && $bookingState === 'pending' && $lotRow?->lot && \App\Services\Crm\LotDossiers::canPrepare($lotRow, $lotRow->lot);
    $lotOpen = $canBookLotRow && $openPhysicalLotIds->contains($lotRow->lot_id);
    $firstSampleBooking = $lotOpen && $lotRow->lot->type === \App\Models\Lot::TYPE_SAMPLE_CONTROL;
    $rebookUrl = route('planner.book', ['crm_appointment_id' => 'rebook-'.$bookingOperation->id]);
@endphp
@if (! $firstLotBooking || $firstSampleBooking)
    <div class="gc-dossier-booking-actions" role="group" aria-label="Planification du rendez-vous">
        <button type="button" class="gc-btn-warning" data-quick-reschedule-url="{{ route('v2.dossiers.appointments.reschedule', [$dossier, $bookingOperation], absolute: false) }}"><x-nav-icon name="planning" />Replacer rapidement</button>
        <a class="gc-btn-secondary" href="{{ $firstSampleBooking ? route('planner.book', ['lot_appointment_id' => $lotRow->id]) : $rebookUrl }}" target="_top"
            @if ($firstSampleBooking) data-first-lot-planning="{{ $bookingOperation->id }}" data-rebook-url="{{ $rebookUrl }}" @endif><x-nav-icon name="planning" />Replanifier avec le planning</a>
    </div>
@elseif ($lotOpen)
    <a data-operation-booking class="gc-btn-primary" href="{{ route('planner.book', ['lot_appointment_id' => $lotRow->id]) }}" target="_top"><x-nav-icon name="planning" />Planifier le RDV</a>
@elseif ($canBookLotRow)
    <p class="text-sm text-slate-600">Objectif physique du lot atteint. Pour placer une nouvelle ligne, fais ajuster l’objectif depuis le lot.</p>
@endif
