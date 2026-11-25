<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\TechnicianDailyRouteMetric;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class DossierTechnicianAssignment
{
    public function update(User $actor, Dossier $dossier, int $appointmentId, array $data): Appointment
    {
        Gate::forUser($actor)->authorize('update', $dossier);

        return DB::transaction(function () use ($actor, $dossier, $appointmentId, $data): Appointment {
            $dossier = Dossier::query()->lockForUpdate()->findOrFail($dossier->id);
            if ($dossier->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'Le dossier a changé. Recharge la fiche avant de modifier le technicien.']);
            }
            $appointment = $dossier->appointments()->lockForUpdate()->findOrFail($appointmentId);
            $operation = $appointment->dossierOperation;
            if ($operation && DossierStatusCatalog::describe($operation->legacy_status)['key'] === 'visited'
                && ! PostVisitWorkflow::isFollowUp($operation, $appointment)) {
                return $this->correctVisitedTechnician($actor, $dossier, $appointment, $data);
            }

            return app(AppointmentEditor::class)->update($appointment->id, [
                'technician_id' => $data['technician_id'], 'updated_at' => $data['updated_at'],
                'address' => $appointment->address, 'starts_at' => $appointment->starts_at->toDateTimeString(),
                'duration_minutes' => $appointment->duration_minutes,
                'force_placement' => $data['force_placement'] ?? false,
                'force_confirmed' => $data['force_confirmed'] ?? false,
            ], $actor);
        }, 3);
    }

    private function correctVisitedTechnician(User $actor, Dossier $dossier, Appointment $appointment, array $data): Appointment
    {
        Gate::forUser(User::query()->findOrFail($actor->id))->authorize('update', $dossier);
        $operation = $dossier->operations()->lockForUpdate()->findOrFail($appointment->dossier_operation_id);
        if ($operation->control_submitted_at || $operation->control_validated_at || $operation->report_document_id || $operation->capceeReports()->exists()
            || ($operation->visit_appointment_id && $operation->visit_appointment_id !== $appointment->id)
            || in_array($appointment->external_source, ['mymar', 'mar'], true) || $appointment->status === Appointment::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['technician_id' => 'Ce contrôle possède un rapport engagé ou une autre visite de référence. Son technicien ne peut pas être corrigé ici.']);
        }
        if ($appointment->updated_at === null ? $data['updated_at'] !== null
            : ($data['updated_at'] === null || ! $appointment->updated_at->equalTo(Carbon::parse($data['updated_at'])))) {
            throw ValidationException::withMessages(['updated_at' => 'Le rendez-vous a changé. Rechargez sa fiche.']);
        }
        validator($data, ['historical_confirmed' => ['required', 'accepted'], 'correction_reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        $technician = User::query()->internal()->where('role', 2)->where('admin', false)->lockForUpdate()->findOrFail($data['technician_id']);
        if (! $technician->services()->whereKey($appointment->service_id)->exists()) {
            throw ValidationException::withMessages(['technician_id' => 'Choisissez un technicien habilité pour cette prestation.']);
        }
        if ($technician->id === $appointment->technician_id) {
            return $appointment;
        }
        $previous = $appointment->technician_id;
        $appointment->update(['technician_id' => $technician->id]);
        $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'visit_technician_corrected',
            'body' => 'Technicien de la visite #'.$appointment->id.' corrigé : '.trim($data['correction_reason']),
            'client_visible' => false, 'delegataire_visible' => false,
            'changed_fields' => ['appointment_id' => $appointment->id, 'operation_id' => $operation->id,
                'previous_technician_id' => $previous, 'technician_id' => $technician->id,
                'inspected_on' => $operation->inspected_on?->toDateString(), 'legacy_status' => $operation->legacy_status]]);
        TechnicianDailyRouteMetric::query()->whereIn('technician_id', [$previous, $technician->id])
            ->whereDate('service_date', $appointment->starts_at->toDateString())->delete();
        $dossier->increment('version');

        return $appointment;
    }
}
