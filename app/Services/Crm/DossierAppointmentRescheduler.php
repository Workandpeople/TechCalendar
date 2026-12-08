<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\TechnicianDailyRouteMetric;
use App\Models\User;
use App\Services\LotBookingQueue;
use App\Services\LotImportLocation;
use App\Support\CommentContent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class DossierAppointmentRescheduler
{
    public function availableActions(User $actor, Dossier $dossier): Collection
    {
        if (! $actor->can('update', $dossier)) {
            return collect();
        }

        $operations = $dossier->operations->filter(fn (DossierOperation $operation) => $operation->service);
        $lotIds = $operations->flatMap(fn (DossierOperation $operation) => $operation->lotAppointments->pluck('lot_id'))->unique();
        $openLots = $lotIds->isEmpty() ? collect()
            : app(LotBookingQueue::class)->eligible(Lot::query()->whereKey($lotIds->all()), 'physical')->pluck('id');

        return $operations->mapWithKeys(function (DossierOperation $operation) use ($dossier, $openLots): array {
            $state = DossierStatusCatalog::describe($operation->legacy_status)['key'];
            $firstLotBooking = $state !== 'problem' && $operation->appointments->isEmpty() && $operation->lotAppointments->isNotEmpty();
            $row = $operation->lotAppointments->count() === 1 ? $operation->lotAppointments->first() : null;
            if ($firstLotBooking && ($state !== 'pending' || ! $row?->lot || ! LotDossiers::canPrepare($row, $row->lot))) {
                return [];
            }

            $openLot = $firstLotBooking && $openLots->contains($row->lot_id);
            $rebookUrl = route('planner.book', ['crm_appointment_id' => 'rebook-'.$operation->id]);

            return [$operation->id => [
                'quick_url' => route('v2.dossiers.appointments.reschedule', [$dossier, $operation], absolute: false),
                'planning_url' => $openLot ? route('planner.book', ['lot_appointment_id' => $row->id]) : $rebookUrl,
                'first_lot_operation_id' => $openLot ? $operation->id : null,
                'rebook_url' => $rebookUrl,
                'additional_lot_booking' => $firstLotBooking && ! $openLot,
            ]];
        });
    }

    public function context(User $actor, Dossier $dossier, DossierOperation $operation, bool $includeTechnicians = true): array
    {
        $this->authorize($actor, $dossier, $operation);
        $appointment = $this->current($operation);
        $previous = $appointment ?? $operation->appointments()->withTrashed()->latest('starts_at')->latest('id')->first();

        return [
            'version' => $dossier->version,
            'appointment_id' => $appointment?->id,
            'updated_at' => $appointment?->updated_at?->toIso8601String(),
            'customer' => $dossier->beneficiaryLabel(),
            'service' => $operation->service->name,
            'address' => $appointment?->address ?: DossierLocation::address($dossier),
            'location_warning' => $appointment ? DossierLocation::appointmentWarning($appointment)
                : (DossierLocation::coordinates($dossier) === null
                    ? 'La localisation sera vérifiée à la validation. Si elle reste impossible, vous pourrez confirmer un placement avec position et trajet à vérifier manuellement.' : null),
            'starts_at' => AppointmentDateTime::formatStored($previous?->starts_at),
            'duration_minutes' => $previous?->duration_minutes ?: $operation->service->average_duration_minutes,
            'technician_id' => $previous?->technician_id,
            'preserves_previous_visit' => $appointment === null && $previous !== null,
            'technicians' => $includeTechnicians ? User::query()->internal()->where('role', 2)->where('admin', false)
                ->withExists(['services as qualified' => fn ($query) => $query->where('services.id', $operation->service_id)])
                ->with('departments:code,name')->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'phone', 'department_code'])
                ->map(fn ($tech) => ['id' => $tech->id, 'name' => $tech->full_name, 'qualified' => (bool) $tech->qualified,
                    'search_label' => trim(implode(' · ', array_filter([$tech->phone, $tech->departments->pluck('code')->join(', ') ?: $tech->department_code])))])->all() : [],
        ];
    }

    public function reschedule(User $actor, Dossier $dossier, DossierOperation $operation, array $data, bool $allowAdditionalLotRow = false,
        ?int $confirmedLotNeighborId = null, ?LotAppointment $confirmedLotRow = null): Appointment
    {
        $this->authorize($actor, $dossier, $operation);
        $forced = (bool) ($data['force_placement'] ?? false);
        if ($forced && ! in_array($data['force_confirmed'] ?? null, [true, 1, '1', 'yes', 'on', 'true'], true)) {
            throw ValidationException::withMessages(['force_confirmed' => 'Confirme explicitement le placement forcé.']);
        }
        $start = AppointmentDateTime::parse($data['starts_at']);
        $end = $start->copy()->addMinutes($data['duration_minutes']);
        AppointmentDateTime::assertStorableRange($start, $end);
        if ($start->lte(now(AppointmentDateTime::TIMEZONE))) {
            throw ValidationException::withMessages(['starts_at' => 'Choisis un créneau à venir.']);
        }

        // Only a new reservation may need geocoding; never hold SQL locks during this lookup.
        $location = empty($data['appointment_id']) && $confirmedLotRow === null
            ? app(DossierMapPreview::class)->coordinates($actor, $dossier, forPlanning: true) : null;

        return DB::transaction(function () use ($actor, $dossier, $operation, $data, $forced, $start, $end, $location, $allowAdditionalLotRow,
            $confirmedLotNeighborId, $confirmedLotRow): Appointment {
            $dossier = Dossier::query()->lockForUpdate()->findOrFail($dossier->id);
            $operation = $dossier->operations()->lockForUpdate()->findOrFail($operation->id);
            $this->authorize($actor, $dossier, $operation);
            $appointment = $this->current($operation, lock: true);
            if ($dossier->version !== (int) $data['version'] || $appointment?->id !== (isset($data['appointment_id']) ? (int) $data['appointment_id'] : null)
                || ($appointment?->updated_at === null ? $data['updated_at'] !== null
                    : ($data['updated_at'] === null || ! $appointment->updated_at->equalTo(Carbon::parse($data['updated_at']))))) {
                throw ValidationException::withMessages(['version' => 'Le dossier ou le RDV a changé. Ferme puis rouvre le replacement rapide.']);
            }
            $technician = User::query()->internal()->where('role', 2)->where('admin', false)
                ->lockForUpdate()->findOrFail($data['technician_id']);
            $address = $appointment?->address ?: DossierLocation::address($dossier);
            $point = $appointment ? DossierLocation::point($appointment->latitude, $appointment->longitude) : ($location['coordinates'] ?? null);
            if ($appointment === null && $confirmedLotRow !== null) {
                $fields = ['address', 'city', 'postal_code'];
                if ($dossier->only($fields) !== $confirmedLotRow->only($fields)) {
                    throw ValidationException::withMessages(['address' => 'L’adresse du dossier voisin a changé. Aucun second RDV placé.']);
                }
                $point = DossierLocation::point($confirmedLotRow->latitude, $confirmedLotRow->longitude);
                $location = ['precision' => LotImportLocation::planningMetadata($confirmedLotRow)['location_precision']];
            }
            if ((! $appointment && blank($dossier->address)) || blank($address)) {
                throw ValidationException::withMessages(['address' => 'Renseigne l’adresse du lieu d’inspection dans le dossier avant de placer ce RDV.']);
            }
            $precision = $point === null ? 'unverified' : ($appointment?->external_payload['location_precision'] ?? $location['precision'] ?? 'address');
            $conflicts = $point === null ? [['field' => 'address', 'type' => 'location_unverified',
                'message' => DossierLocation::UNVERIFIED_APPOINTMENT_WARNING.' Confirmez que vous avez vérifié l’adresse auprès du client et la faisabilité du déplacement avant de forcer le placement.']] : [];
            if (! $technician->services()->whereKey($operation->service_id)->exists()) {
                $conflicts[] = ['field' => 'technician_id', 'type' => 'qualification', 'message' => 'Ce technicien ne couvre pas cette prestation.'];
            }
            $rows = $this->lotRows($operation, $appointment);
            if ($confirmedLotRow !== null && ($rows->count() !== 1 || ! $rows->first()->is($confirmedLotRow))) {
                throw ValidationException::withMessages(['pair' => 'Le rattachement du dossier voisin a changé. Aucun second RDV modifié.']);
            }
            if (! $allowAdditionalLotRow && $appointment === null && $rows->isNotEmpty()
                && ! $operation->appointments()->withTrashed()->exists()
                && DossierStatusCatalog::describe($operation->legacy_status)['key'] === 'pending'
                && ! app(LotBookingQueue::class)->canProcess($rows->first(), 'physical')) {
                $conflicts[] = ['field' => 'starts_at', 'type' => 'lot_target',
                    'message' => 'L’objectif physique du lot est déjà atteint. Confirmez le placement de cette ligne supplémentaire.'];
            }
            // Present every overridable constraint together; uncertain MAR writes remain non-overridable.
            $checks = app(AppointmentSlotAvailability::class)->assertAvailable($technician, $start, $end,
                ['address' => $address, ...($point ?? []), 'location_precision' => $precision], $appointment?->id, $forced, $conflicts,
                confirmedLotNeighborId: $confirmedLotNeighborId);
            if ($appointment) {
                $appointment = app(AppointmentEditor::class)->update($appointment->id, [
                    'technician_id' => $technician->id, 'updated_at' => $data['updated_at'],
                    'starts_at' => $data['starts_at'], 'duration_minutes' => $data['duration_minutes'],
                    'force_placement' => $forced, 'force_confirmed' => $data['force_confirmed'] ?? false,
                    'address' => $address, 'service_id' => $operation->service_id,
                    'status' => Appointment::STATUS_SCHEDULED, 'problem_reported_at' => null,
                    ...($point === null ? ['latitude' => null, 'longitude' => null,
                        'external_payload' => [...($appointment->external_payload ?? []), 'location_precision' => 'unverified']] : []),
                ], $actor, $checks);
            } else {
                $appointment = Appointment::forceCreate([
                    'dossier_operation_id' => $operation->id, 'service_id' => $operation->service_id,
                    'technician_id' => $technician->id, 'created_by' => $actor->id,
                    'customer_first_name' => $dossier->company_name ? '' : ($dossier->first_name ?? ''),
                    'customer_last_name' => $dossier->company_name ?: ($dossier->last_name ?: $dossier->beneficiaryLabel()),
                    'customer_phone' => $dossier->phone ?? '', 'address' => $address,
                    'latitude' => $point['latitude'] ?? null, 'longitude' => $point['longitude'] ?? null,
                    'starts_at' => $start, 'ends_at' => $end, 'duration_minutes' => $data['duration_minutes'],
                    'external_source' => 'native', 'external_payload' => ['location_precision' => $precision,
                        'quick_reschedule_control' => PostVisitWorkflow::planningEvidence($operation),
                        'quick_reschedule_previous_status' => $operation->legacy_status],
                    'status' => Appointment::STATUS_SCHEDULED,
                ]);
                if ($forced) {
                    app(AppointmentSlotAvailability::class)->recordForcedPlacement($actor, $appointment, $checks);
                }
                TechnicianDailyRouteMetric::query()->where('technician_id', $technician->id)
                    ->whereDate('service_date', $start->toDateString())->delete();
                $dossier->increment('version');
            }
            foreach ($rows as $row) {
                if ($row->appointment_id === null && $appointment->wasRecentlyCreated) {
                    LotDossiers::applyVerifiedInspectionAddress($row, $dossier);
                }
                $row->forceFill(['appointment_id' => $appointment->id, 'dossier_operation_id' => $operation->id,
                    'status' => LotAppointment::STATUS_PLACED, 'processing_mode' => LotAppointment::PROCESSING_MODE_PHYSICAL])->save();
            }
            if (filled($data['comment'] ?? null)) {
                $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'comment',
                    'body' => CommentContent::forStorage($data['comment'], 'comment'),
                    'client_visible' => false, 'delegataire_visible' => false]);
            }
            $dossier->refresh();
            app(DossierWorkflow::class)->changeStatus($actor, $dossier, $operation,
                ['version' => $dossier->version, 'status' => 'awaiting_visit']);
            if ($appointment->wasRecentlyCreated) {
                app(AppointmentConfirmation::class)->schedule($appointment, $actor);
            }
            $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'appointment_rescheduled',
                'body' => 'RDV #'.$appointment->id.' replacé le '.$start->format('d/m/Y H:i').' (replacement rapide).',
                'client_visible' => false, 'delegataire_visible' => false,
                'changed_fields' => ['appointment_id' => $appointment->id, 'operation_id' => $operation->id,
                    'starts_at' => AppointmentDateTime::formatStored($start), 'technician_id' => $technician->id]]);

            return $appointment;
        }, 3);
    }

    private function authorize(User $actor, Dossier $dossier, DossierOperation $operation): void
    {
        Gate::forUser($actor)->authorize('update', $dossier);
        abort_unless($operation->dossier_id === $dossier->id, 404);
        if (! $operation->service) {
            throw ValidationException::withMessages(['appointment' => 'Renseigne la prestation du dossier avant de replacer le RDV.']);
        }
    }

    private function current(DossierOperation $operation, bool $lock = false): ?Appointment
    {
        $appointments = $operation->appointments()->where('status', '!=', Appointment::STATUS_CANCELLED)
            ->with('lotAppointments.lot:id,status')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()
            ->reject(fn (Appointment $appointment) => (PostVisitWorkflow::planningEvidence($operation) !== []
                && ! PostVisitWorkflow::isFollowUp($operation, $appointment))
                || $appointment->lotAppointments->contains(fn ($row) => $this->isLotProof($row)));
        if ($appointments->count() > 1) {
            throw ValidationException::withMessages(['appointment' => 'Plusieurs RDV sont liés à cette fiche. Utilise le planning pour choisir le RDV à déplacer.']);
        }

        return $appointments->first();
    }

    private function lotRows(DossierOperation $operation, ?Appointment $appointment)
    {
        $rows = LotAppointment::query()->where(function ($query) use ($operation, $appointment): void {
            $query->whereRaw('1 = 0');
            $query->orWhere('dossier_operation_id', $operation->id);
            if ($appointment) {
                $query->orWhere('appointment_id', $appointment->id);
            }
            if ($operation->source === 'lot' && ctype_digit((string) $operation->source_reference)) {
                $query->orWhere('id', (int) $operation->source_reference);
            }
        })->with(['appointment' => fn ($query) => $query->withTrashed()])->lockForUpdate()->get();
        $firstBooking = $appointment === null && $rows->isNotEmpty()
            && DossierStatusCatalog::describe($operation->legacy_status)['key'] === 'pending'
            && ! $operation->appointments()->withTrashed()->exists();
        $mutable = collect();
        foreach ($rows as $row) {
            $lot = Lot::query()->lockForUpdate()->findOrFail($row->lot_id);
            $row->setRelation('lot', $lot);
            if ($firstBooking && ($rows->count() !== 1 || (int) $row->dossier_operation_id !== (int) $operation->id
                || ! LotDossiers::canPrepare($row, $lot))) {
                throw ValidationException::withMessages([
                    'lot_appointment_id' => 'Cette ligne du lot ne peut plus être placée. Vérifie son état et son rattachement.',
                ]);
            }
            if ($this->isLotProof($row)) {
                if ($appointment && $row->appointment_id === $appointment->id) {
                    throw ValidationException::withMessages(['version' => 'Le lot a été traité depuis l’ouverture du formulaire. Ferme puis rouvre le replacement rapide.']);
                }

                // Preserve processed lot results and their original appointment; the new visit is independent.
                continue;
            }
            if ($row->appointment_id !== $appointment?->id && $row->appointment?->dossier_operation_id === $operation->id
                && PostVisitWorkflow::planningEvidence($operation) !== []
                && ! PostVisitWorkflow::isFollowUp($operation, $row->appointment)) {
                continue;
            }
            if ($appointment === null && $row->appointment?->dossier_operation_id === $operation->id
                && ($row->appointment->trashed() || $row->appointment->status === Appointment::STATUS_CANCELLED)) {
                $mutable->push($row);

                continue;
            }
            if ($row->appointment_id !== null && $row->appointment_id !== $appointment?->id) {
                throw ValidationException::withMessages(['appointment' => 'Le lot est déjà traité ou rattaché à un autre RDV. Le replacement rapide ne peut pas modifier cette preuve.']);
            }
            $mutable->push($row);
        }

        return $mutable;
    }

    private function isLotProof(LotAppointment $row): bool
    {
        return ! $row->lot || Lot::isArchivedStatus($row->lot->status)
            || $row->physical_satisfaction !== null || $row->contact_satisfaction !== null
            || $row->contact_processed_at !== null || $row->excluded_from_lot_stats;
    }
}
