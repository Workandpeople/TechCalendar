@php($lotRow = $booking?->lotAppointments->first() ?? $booking?->dossierOperation?->lotAppointments->first())
@if ($lotRow)
    @if (auth()->user()->admin || auth()->user()->role === 0)
        <a class="gc-btn-secondary" href="{{ route('manager.lots.show', [$lotRow->lot_id, 'focus_row' => $lotRow->id]) }}">Voir le lot</a>
    @else
        <a class="gc-btn-secondary" href="{{ route('planner.book.lots.show', $lotRow->lot_id) }}">Voir le lot</a>
    @endif
@endif
