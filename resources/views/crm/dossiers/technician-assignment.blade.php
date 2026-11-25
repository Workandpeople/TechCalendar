<form method="POST" action="{{ route('v2.dossiers.appointments.technician', [$dossier, $appointment->id]) }}"
      data-appointment-editor="{{ $appointment->id }}" data-operation="{{ $appointment->dossier_operation_id }}"
      data-dossier-id="{{ $dossier->id }}" data-technician-id="{{ $appointment->technician_id }}"
      @if($auto ?? false) data-technician-auto @endif class="gc-technician-assignment space-y-2">
    @csrf @method('PATCH')
    <input type="hidden" name="version" value="{{ $dossier->version }}">
    <input type="hidden" name="updated_at" value="{{ $appointment->updated_at?->toIso8601String() }}">
    <label class="sr-only" for="appointment-tech-{{ $appointment->id }}">Technicien du rendez-vous #{{ $appointment->id }}</label>
    <select class="gc-input" id="appointment-tech-{{ $appointment->id }}" name="technician_id" required>
        @if (! $technicians->contains('id', $appointment->technician_id))<option value="{{ $appointment->technician_id }}" selected disabled>Technicien actuel indisponible</option>@endif
        @foreach ($technicians as $technician)
            <option value="{{ $technician->id }}" @selected($technician->id === $appointment->technician_id)>{{ $technician->full_name }}{{ $technician->services->contains('id', $appointment->service_id) ? '' : ' · Non habilité' }}</option>
        @endforeach
    </select>
    @if ($visitedCorrection ?? false)
        <label class="gc-label">Motif de la correction<textarea name="correction_reason" required minlength="5" maxlength="1000" class="gc-input mt-1" rows="2"></textarea></label>
        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="historical_confirmed" value="1" required class="mt-1">Je confirme la correction du technicien d’une visite déjà effectuée.</label>
    @endif
    @unless($auto ?? false)<button type="submit" class="gc-btn-warning">Enregistrer le technicien</button>@endunless
    <p role="status" class="text-xs text-slate-600" data-technician-status></p>
</form>
