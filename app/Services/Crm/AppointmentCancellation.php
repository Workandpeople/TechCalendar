<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\TechnicianDailyRouteMetric;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AppointmentCancellation
{
    public function cancel(User $actor, int $id, ?string $updatedAt): string
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $reference = Appointment::query()->with('dossierOperation')->findOrFail($id);
        if (! $reference->dossierOperation) {
            throw ValidationException::withMessages(['appointment' => 'Rattache ce rendez-vous à sa fiche dossier avant de le remettre en prise de RDV.']);
        }
        return DB::transaction(function () use ($actor, $reference, $updatedAt): string {
            $dossier = Dossier::query()->lockForUpdate()->findOrFail($reference->dossierOperation->dossier_id);
            Gate::forUser($actor)->authorize('update', $dossier);
            $operation = $dossier->operations()->lockForUpdate()->findOrFail($reference->dossier_operation_id);
            $appointment = $operation->appointments()->lockForUpdate()->findOrFail($reference->id);
            if ($appointment->updated_at === null ? $updatedAt !== null
                : ($updatedAt === null || ! $appointment->updated_at->equalTo(Carbon::parse($updatedAt)))) {
                throw ValidationException::withMessages(['appointment' => 'Ce RDV a changé. Ferme puis rouvre la fiche avant de le supprimer.']);
            }
            if (! $appointment->starts_at || $appointment->starts_at->lte(now())) {
                throw ValidationException::withMessages(['appointment' => 'Un rendez-vous déjà commencé ou passé ne peut pas être supprimé.']);
            }
            if (! self::isLocalReservation($appointment)) {
                throw ValidationException::withMessages(['appointment' => 'Ce créneau ne peut pas être retiré du planning Cofrac.']);
            }
            PostVisitWorkflow::assertPlanningMutable($operation, $appointment);
            if ($operation->appointments()->whereKeyNot($appointment->id)->where('status', Appointment::STATUS_SCHEDULED)
                ->where('starts_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['appointment' => 'Cette fiche possède un autre rendez-vous futur. Vérifie ses rendez-vous avant de la remettre en prise de RDV.']);
            }
            $rows = $appointment->lotAppointments()->orderBy('id')->lockForUpdate()->get();
            if (! $this->canReleaseLotRows($operation, $rows)) {
                throw ValidationException::withMessages(['appointment' => 'Ce rendez-vous appartient à un lot déjà traité, exclu, archivé ou lié à une autre fiche. Sa preuve de traitement est conservée.']);
            }
            $status = $this->statusAfterCancellation($dossier, $operation, $appointment);
            $released = $this->release($operation, $appointment, $rows);
            $changed = app(DossierWorkflow::class)->changeStatus($actor, $dossier, $operation,
                ['status' => $status, 'version' => $dossier->version], releaseReservations: false);
            if (! $changed) {
                $dossier->increment('version');
            }
            $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'appointment_cancelled',
                'body' => 'RDV #'.$appointment->id.' retiré du planning. État de la prestation : '.DossierStatusCatalog::STATUSES[$status]['label'].' ; historique conservé.',
                'changed_fields' => $released, 'client_visible' => false, 'delegataire_visible' => false]);

            return $status;
        }, 3);
    }

    public static function canCancel(Appointment $appointment): bool
    {
        return ! $appointment->trashed() && $appointment->starts_at?->isFuture()
            && self::isLocalReservation($appointment) && $appointment->dossierOperation
            && PostVisitWorkflow::canChangePlanning($appointment->dossierOperation, $appointment);
    }

    /** The caller holds the dossier and operation locks inside the status transaction. */
    public function releaseForStatus(DossierOperation $operation, string $next): array
    {
        if ($next === 'awaiting_visit') {
            return [];
        }

        $leavesPlanning = DossierStatusCatalog::describe($operation->legacy_status)['key'] === 'awaiting_visit';
        $canReopenLot = in_array($next, ['pending', 'cancelled'], true);
        $released = [];
        $candidates = $operation->appointments()
            ->whereIn('status', $canReopenLot ? [Appointment::STATUS_SCHEDULED, Appointment::STATUS_PROBLEM] : [Appointment::STATUS_SCHEDULED])
            ->where('starts_at', '>', now())->orderByDesc('starts_at')->orderByDesc('id')->lockForUpdate()->get();
        foreach ($candidates as $appointment) {
            if (! self::isLocalReservation($appointment) || ! PostVisitWorkflow::canChangePlanning($operation, $appointment)) {
                continue;
            }
            $mustRelease = $appointment->status === Appointment::STATUS_SCHEDULED
                && ($leavesPlanning || PostVisitWorkflow::isFollowUp($operation, $appointment));
            if (! $mustRelease && ! $canReopenLot) {
                continue;
            }
            $rows = $appointment->lotAppointments()->orderBy('id')->lockForUpdate()->get();
            if (($mustRelease || $rows->isNotEmpty()) && $this->canReleaseLotRows($operation, $rows)) {
                $released[] = $this->release($operation, $appointment, $rows);
            }
        }

        return $released;
    }

    private static function isLocalReservation(Appointment $appointment): bool
    {
        return ! in_array($appointment->external_source, ['mar', 'mymar'], true)
            && in_array($appointment->status, [Appointment::STATUS_SCHEDULED, Appointment::STATUS_PROBLEM], true);
    }

    private function statusAfterCancellation(Dossier $dossier, DossierOperation $operation, Appointment $appointment): string
    {
        if (! PostVisitWorkflow::isFollowUp($operation, $appointment)) {
            return 'pending';
        }

        $current = DossierStatusCatalog::describe($operation->legacy_status)['key'];
        if ($current !== 'awaiting_visit' && isset(DossierStatusCatalog::manualStates()[$current])) {
            return $current;
        }

        $before = $appointment->external_payload['quick_reschedule_previous_status'] ?? null;
        if (! is_string($before) && $appointment->created_at) {
            $firstPlacement = $dossier->activities()->where('kind', 'appointment_rescheduled')
                ->where('changed_fields->appointment_id', $appointment->id)->orderBy('id')->first();
            $transition = $firstPlacement ? $dossier->activities()->where('kind', 'status_changed')
                ->where('created_at', '>=', $appointment->created_at)->where('id', '<', $firstPlacement->id)
                ->where('changed_fields->operation_id', $operation->id)->where('changed_fields->status', 'RDV ATTENTE VISITE')
                ->latest('id')->first() : null;
            $before = $transition?->changed_fields['previous_status'] ?? null;
        }
        $previous = DossierStatusCatalog::describe(is_string($before) ? $before : null)['key'];

        return $previous !== 'awaiting_visit' && isset(DossierStatusCatalog::manualStates()[$previous])
            ? $previous : ($operation->report_document_id ? 'report' : 'recontrol');
    }

    private function canReleaseLotRows(DossierOperation $operation, Collection $rows): bool
    {
        if ($rows->isEmpty()) {
            return true;
        }
        $lots = Lot::query()->whereKey($rows->pluck('lot_id')->unique()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return $rows->every(fn (LotAppointment $row) => $lots->has($row->lot_id)
            && ! Lot::isArchivedStatus($lots[$row->lot_id]->status)
            && ($row->dossier_operation_id === null || (int) $row->dossier_operation_id === $operation->id)
            && $row->physical_satisfaction === null && $row->physical_satisfaction_synced_at === null
            && $row->contact_satisfaction === null && $row->contact_processed_at === null
            && $row->status !== LotAppointment::STATUS_CONTACT_PROCESSED && ! $row->excluded_from_lot_stats);
    }

    private function release(DossierOperation $operation, Appointment $appointment, Collection $rows): array
    {
        $previousStatus = $appointment->status;
        foreach ($rows as $row) {
            $row->forceFill(['appointment_id' => null, 'dossier_operation_id' => $operation->id,
                'status' => LotAppointment::STATUS_PENDING, 'processing_mode' => null])->save();
        }
        $appointment->forceFill(['status' => Appointment::STATUS_CANCELLED])->save();
        $appointment->delete();
        TechnicianDailyRouteMetric::query()->where('technician_id', $appointment->technician_id)
            ->whereDate('service_date', $appointment->starts_at->toDateString())->delete();

        return ['appointment_id' => $appointment->id, 'operation_id' => $operation->id,
            'technician_id' => $appointment->technician_id, 'starts_at' => $appointment->starts_at->toIso8601String(),
            'previous_appointment_status' => $previousStatus, 'lot_row_ids' => $rows->modelKeys()];
    }
}
