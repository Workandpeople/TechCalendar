<div class="gc-dossier-booking-actions" role="group" aria-label="Planification du rendez-vous">
    <button type="button" class="gc-btn-warning" data-quick-reschedule-url="{{ $bookingAction['quick_url'] }}"><x-nav-icon name="planning" />Replacer rapidement</button>
    <a class="gc-btn-secondary" href="{{ $bookingAction['planning_url'] }}" target="_top"
        @if ($bookingAction['first_lot_operation_id']) data-first-lot-planning="{{ $bookingAction['first_lot_operation_id'] }}" data-rebook-url="{{ $bookingAction['rebook_url'] }}" @endif><x-nav-icon name="planning" />Replanifier avec le planning</a>
</div>
@if ($bookingAction['additional_lot_booking'])
    <p class="text-xs text-slate-600">Objectif physique atteint : confirmez le placement supplémentaire avant de l’enregistrer.</p>
@endif
