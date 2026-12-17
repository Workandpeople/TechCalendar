<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotAppointmentRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PortalLotAppointmentRequests
{
    public function __construct(private ClientAccess $access) {}

    public function forLot(User $actor, Lot $lot): Builder
    {
        return LotAppointmentRequest::query()->where('lot_id', $lot->id)->where('delegataire_id', $actor->external_client_id);
    }

    public function canRequest(User $actor, Lot $lot): bool
    {
        return $actor->externalClient?->kind === 'delegataire' && $this->access->allows($actor, 'request_appointments')
            && (int) $lot->delegataire_id === (int) $actor->external_client_id
            && ! Lot::isArchivedStatus($lot->status) && $lot->supportsPhysicalProcessing();
    }

    public function canRequestCancellation(LotAppointment $row): bool
    {
        $appointment = $row->appointment;
        $operation = $appointment?->dossierOperation;

        return $operation !== null && ($row->dossier_operation_id === null || $row->dossier_operation_id === $operation->id)
            && $operation->legacy_status === 'RDV ATTENTE VISITE'
            && $appointment->status === Appointment::STATUS_SCHEDULED && $appointment->starts_at?->isFuture()
            && ! in_array($appointment->external_source, ['mar', 'mymar'], true);
    }

    public function submit(User $actor, int $lotId, array $data): LotAppointmentRequest
    {
        return DB::transaction(function () use ($actor, $lotId, $data): LotAppointmentRequest {
            $lot = $this->access->lots($actor)->lockForUpdate()->findOrFail($lotId);
            abort_unless($this->canRequest($actor, $lot), 403);
            $appointment = null;
            if ($data['kind'] === 'cancellation') {
                $row = $this->access->lotRows($lot->appointments()->getQuery(), $actor)->lockForUpdate()->findOrFail($data['row_id']);
                $row->load(['appointment' => fn ($query) => $query->lockForUpdate(), 'appointment.dossierOperation']);
                $appointment = $row->appointment;
                abort_unless($appointment?->dossierOperation
                    && $this->access->dossiers($actor)->whereKey($appointment->dossierOperation->dossier_id)->exists(), 404);
                if (! $this->canRequestCancellation($row) || $appointment->id !== (int) $data['appointment_id']
                    || $appointment->starts_at->toIso8601String() !== $data['starts_at']) {
                    throw ValidationException::withMessages(['appointment_id' => 'Ce RDV a changé ou n’est plus à venir. Actualisez le lot.']);
                }
            }

            return $this->forLot($actor, $lot)->whereNull('reviewed_at')->firstOrCreate([
                'kind' => $data['kind'], 'appointment_id' => $appointment?->id, 'requested_starts_at' => $appointment?->starts_at,
            ], ['lot_id' => $lot->id, 'delegataire_id' => $actor->external_client_id, 'requested_by' => $actor->id, 'reason' => $data['reason']]);
        }, 3);
    }

    public function inbox(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);

        return LotAppointmentRequest::query();
    }

    public function markReviewed(User $actor, LotAppointmentRequest $request): void
    {
        $this->inbox($actor)->whereKey($request->id)->whereNull('reviewed_at')
            ->update(['reviewed_at' => now(), 'reviewed_by' => $actor->id]);
    }
}
