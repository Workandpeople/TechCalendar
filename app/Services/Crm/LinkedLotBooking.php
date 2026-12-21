<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\User;
use App\Services\LotBookingQueue;
use App\Services\LotImportLocation;
use App\Support\LotBeneficiaryName;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LinkedLotBooking
{
    public function offerAfterReplacement(User $actor, Appointment $anchor): ?array
    {
        if (! $anchor->wasRecentlyCreated && ! $anchor->wasChanged(['starts_at', 'ends_at', 'technician_id', 'status'])) {
            return null;
        }

        // A replacement may create a new reservation if the previous slot was withdrawn.
        $move = ! $anchor->wasRecentlyCreated
            || $anchor->dossierOperation?->appointments()->withTrashed()->whereKeyNot($anchor->id)->exists();

        return $this->offer($actor, $anchor, $move);
    }

    public function offer(User $actor, Appointment $anchor, bool $move): ?array
    {
        $pair = $this->pair($actor, $anchor, $move);
        if ($pair === null) {
            return null;
        }
        [$origin, $target] = $pair;
        $rebookProblem = (LotDossierStatus::forRow($target)['key'] ?? null) === 'problem';
        $additional = ! $rebookProblem && $target->appointment === null && ! app(LotBookingQueue::class)->canProcess($target, 'physical');

        return [
            'url' => route('planner.book.lots.pair', absolute: false),
            'token' => Crypt::encryptString(json_encode([$actor->id, $anchor->id, $move, $additional, $target->id,
                $this->proof($origin, $target, $anchor), now()->addMinutes(5)->timestamp], JSON_THROW_ON_ERROR)),
            'move' => $target->appointment !== null,
            'rebook_problem' => $rebookProblem,
            'additional' => $additional,
            'customer' => $target->customer_name,
            'address' => $this->address($target),
            'reference' => $target->internalReference(),
            'service' => ($target->crmOperation?->service ?? $target->service ?? $target->lot->service)?->name,
            'start' => AppointmentDateTime::formatStored($anchor->starts_at),
            'technician' => $anchor->technician?->full_name,
            'previous_start' => AppointmentDateTime::formatStored($target->appointment?->starts_at),
            'previous_technician' => $target->appointment?->technician?->full_name,
            'location_warning' => $this->usesCityLocation($origin, $anchor) || $this->usesCityLocation($target, $target->appointment)
                ? LotImportLocation::CITY_WARNING : null,
        ];
    }

    public function confirm(User $actor, string $token): Appointment
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw $this->stale();
        }
        if (! is_array($data) || count($data) !== 7) {
            throw $this->stale();
        }
        [$userId, $anchorId, $move, $additional, $targetId, $proof, $expires] = $data;
        if ($userId !== $actor->id || now()->timestamp >= $expires) {
            throw $this->stale();
        }

        return DB::transaction(function () use ($actor, $anchorId, $move, $additional, $targetId, $proof): Appointment {
            $anchor = Appointment::query()->lockForUpdate()->find($anchorId);
            $pair = $anchor ? $this->pair($actor, $anchor, $move, lock: true) : null;
            if ($pair === null || $pair[1]->id !== $targetId || ! hash_equals($proof, $this->proof($pair[0], $pair[1], $anchor))) {
                throw $this->stale();
            }
            $target = $pair[1];
            $existing = $target->appointment;
            $operation = $existing?->dossierOperation ?? $target->crmOperation ?? app(LotDossiers::class)->prepare($target);
            if ($operation->id === $anchor->dossier_operation_id
                || ($existing === null && ! in_array(DossierStatusCatalog::describe($operation->legacy_status)['key'], ['pending', 'problem'], true))) {
                throw $this->stale();
            }
            $dossier = $operation->dossier;

            $rescheduler = app(DossierAppointmentRescheduler::class);
            $duration = $existing?->duration_minutes ?? $anchor->duration_minutes;
            if ($existing === null && DossierStatusCatalog::describe($operation->legacy_status)['key'] === 'problem') {
                $duration = $rescheduler->context($actor, $dossier, $operation, includeTechnicians: false)['duration_minutes'];
            }
            $appointment = $rescheduler->reschedule($actor, $dossier, $operation, [
                'version' => $dossier->version, 'appointment_id' => $existing?->id, 'updated_at' => $existing?->updated_at?->toIso8601String(),
                'technician_id' => $anchor->technician_id, 'starts_at' => AppointmentDateTime::formatStored($anchor->starts_at),
                'duration_minutes' => $duration,
            ], allowAdditionalLotRow: $additional, confirmedLotNeighborId: $anchor->id, confirmedLotRow: $target);
            $dossier->activities()->create([
                'author_id' => $actor->id, 'kind' => 'appointment_grouped',
                'body' => 'Créneau de la ligne voisine confirmé avec le RDV #'.$anchor->id,
                'changed_fields' => ['anchor_appointment_id' => $anchor->id, 'appointment_id' => $appointment->id, 'move' => $existing !== null],
                'client_visible' => false, 'delegataire_visible' => false,
            ]);

            return $appointment;
        }, 3);
    }

    public function statusNeighbor(LotAppointment $origin, bool $lock = false): ?LotAppointment
    {
        if (! $origin->row_number || ! $this->participates($origin) || ! $this->confirmedStreet($origin, null)) {
            return null;
        }

        $matches = $this->adjacentRows($origin, $lock)
            ->filter(fn (LotAppointment $row) => $this->participates($row)
                && $this->sameBeneficiary($origin, $row)
                && $this->confirmedStreet($row, null)
                && $this->siteKey($row) === $this->siteKey($origin))->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** @return array{LotAppointment,LotAppointment}|null */
    private function pair(User $actor, Appointment $anchor, bool $move, bool $lock = false): ?array
    {
        if (! config('crm.v2_enabled') || ! $anchor->dossier_operation_id || ! $anchor->starts_at?->isFuture()
            || $anchor->status !== Appointment::STATUS_SCHEDULED || in_array($anchor->external_source, ['mar', 'mymar'], true)
            || ! $anchor->dossierOperation?->dossier || ! Gate::forUser($actor)->allows('update', $anchor->dossierOperation->dossier)) {
            return null;
        }
        $relations = ['lot', 'crmOperation.dossier', 'appointment.dossierOperation.dossier'];
        $originRows = $anchor->lotAppointments()->with($relations)->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        $origin = $originRows->first();
        if ($originRows->count() !== 1 || ! $origin->row_number || ! $this->mutable($origin) || ! $this->confirmedStreet($origin, $anchor)) {
            return null;
        }
        $address = $this->siteKey($origin);
        $name = $this->name($origin);
        if ($name === '') {
            return null;
        }

        $matches = $this->adjacentRows($origin, $lock)
            ->filter(function (LotAppointment $row) use ($anchor, $actor, $move, $address, $origin): bool {
                if (! $this->mutable($row) || $row->appointment_id === $anchor->id) {
                    return false;
                }
                $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;
                if ($operation?->id === $anchor->dossier_operation_id || ($operation && (! $operation->dossier || ! Gate::forUser($actor)->allows('update', $operation->dossier)))) {
                    return false;
                }
                $state = $operation ? DossierStatusCatalog::describe($operation->legacy_status)['key'] : null;
                if ($existing = $row->appointment) {
                    $problemToRebook = $state === 'problem' && $existing->status === Appointment::STATUS_PROBLEM;
                    $scheduledToMove = $move && $state === 'awaiting_visit' && $existing->status === Appointment::STATUS_SCHEDULED
                        && $existing->starts_at?->isFuture()
                        && ($existing->technician_id !== $anchor->technician_id || ! $existing->starts_at->equalTo($anchor->starts_at));
                    if (! $existing->dossierOperation || in_array($existing->external_source, ['mar', 'mymar'], true)
                        || (! $problemToRebook && ! $scheduledToMove)) {
                        return false;
                    }
                } elseif (! LotDossiers::canPrepare($row, $row->lot)
                    || ($operation ? ! in_array($state, ['pending', 'problem'], true) : ! Gate::forUser($actor)->allows('create', Dossier::class))) {
                    return false;
                }
                $serviceId = $operation?->service_id ?? $row->service_id ?? $row->lot->service_id;

                return $this->confirmedStreet($row, $row->appointment) && $this->siteKey($row) === $address && $this->sameBeneficiary($origin, $row)
                    && $serviceId && $anchor->technician?->services()->whereKey($serviceId)->exists();
            })->values();

        return $matches->count() === 1 ? [$origin, $matches->first()] : null;
    }

    /** @return Collection<int, LotAppointment> */
    private function adjacentRows(LotAppointment $origin, bool $lock): Collection
    {
        $rows = $origin->lot->appointments()->whereIn('row_number', [$origin->row_number - 1, $origin->row_number + 1])
            ->with(['lot', 'crmOperation.dossier', 'appointment.dossierOperation.dossier'])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->limit(9)->get();

        return $rows->count() <= 8 ? $rows : new Collection;
    }

    private function participates(LotAppointment $row): bool
    {
        return $row->source !== LotAppointment::SOURCE_CRM_LINK
            && $row->lot && ! Lot::isArchivedStatus($row->lot->status) && ! $row->excluded_from_lot_stats;
    }

    private function mutable(LotAppointment $row): bool
    {
        return $this->participates($row) && $row->lot->supportsPhysicalProcessing() && $row->physical_satisfaction === null
            && $row->contact_satisfaction === null && $row->contact_processed_at === null
            && $row->processing_mode !== LotAppointment::PROCESSING_MODE_CONTACT;
    }

    private function confirmedStreet(LotAppointment $row, ?Appointment $appointment): bool
    {
        $dossier = ($appointment?->dossierOperation ?? $row->crmOperation)?->dossier;
        if ($dossier && ! $dossier->trashed()) {
            LotImportLocation::applyDossierAddress($row, $dossier);
        }
        if (! filled($row->city) || ! preg_match('/^[0-9]{5}$/D', $row->postal_code ?? '')) {
            return false;
        }
        $street = $this->streetKey($row->address ?? '', $row);
        if ($street === '' || ! preg_match('/[a-z]/', $street)
            || ($this->usesCityLocation($row, $appointment) && ! $this->hasAddressIdentifier($street, $row))
            || DossierLocation::point($row->latitude, $row->longitude) === null
            || LotImportLocation::planningMetadata($row)['location_precision'] === 'unverified') {
            return false;
        }
        if ($appointment === null) {
            return true;
        }

        return DossierLocation::point($appointment->latitude, $appointment->longitude) !== null
            && ($appointment->external_payload['location_precision'] ?? null) !== 'unverified'
            && $this->streetKey($appointment->address ?? '', $row) === $street;
    }

    private function hasAddressIdentifier(string $street, LotAppointment $row): bool
    {
        if (preg_match('/^(?:lieu dit|hameau|quartier|quai|zone d activites|zone artisanale|zone industrielle|parc d activites|zac|za|zi)(?: (.*))?$/', $street, $matches)) {
            $name = preg_replace('/^(?:de l |de la |du |des |de |la |le |les |d |l )/', '', trim($matches[1] ?? ''), 1);

            return (bool) preg_match('/[a-z]{3}/', $name)
                && ! in_array($name, ['inconnu', 'non renseigne', 'sans nom', 'sans adresse', 'centre ville', $this->normalized($row->city ?? '')], true);
        }

        return (bool) preg_match('/\b[0-9]+[a-z]?\b/', $street);
    }

    private function address(LotAppointment $row): string
    {
        $locality = trim($row->postal_code.' '.$row->city);
        $address = trim($row->address ?? '');

        return str_ends_with(' '.$this->normalized($address), ' '.$this->normalized($locality))
            ? $address : trim($address.', '.$locality, ', ');
    }

    private function streetKey(string $address, LotAppointment $row): string
    {
        $city = $this->normalized($row->city ?? '');
        $locality = $this->normalized($row->postal_code.' '.$row->city);
        $street = $this->normalized($address);
        while ($locality !== '' && str_ends_with($street, ' '.$locality)) {
            $street = substr($street, 0, -strlen($locality) - 1);
        }

        if (in_array($street, [$city, $row->postal_code, $locality], true)) {
            return '';
        }

        return preg_replace('/^(?:lieu ?dit|l ?d)(?= |$)/', 'lieu dit', $street) ?? $street;
    }

    private function siteKey(LotAppointment $row): string
    {
        return $this->streetKey($row->address ?? '', $row).'|'.$row->postal_code.'|'.$this->normalized($row->city ?? '');
    }

    private function usesCityLocation(LotAppointment $row, ?Appointment $appointment): bool
    {
        return ($appointment?->external_payload['location_precision'] ?? null) === 'city'
            || LotImportLocation::planningMetadata($row)['location_precision'] === 'city';
    }

    private function normalized(string $value): string
    {
        return Str::squish(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value))) ?? '');
    }

    private function name(LotAppointment $row): string
    {
        return $this->normalized(trim($row->customer_first_name.' '.$row->customer_last_name) ?: ($row->customer_name ?? ''));
    }

    private function sameBeneficiary(LotAppointment $origin, LotAppointment $target): bool
    {
        $company = LotBeneficiaryName::normalize($origin->company_name ?? '');
        if ($company !== LotBeneficiaryName::normalize($target->company_name ?? '')) {
            return false;
        }
        if ($this->name($origin) === $this->name($target)) {
            return true;
        }

        [$originSurname, $originNumber] = LotBeneficiaryName::splitNumber($origin->customer_last_name ?? '');
        [$targetSurname, $targetNumber] = LotBeneficiaryName::splitNumber($target->customer_last_name ?? '');
        $firstName = LotBeneficiaryName::normalize($origin->customer_first_name ?? '');

        return $originNumber !== null && $targetNumber !== null && $originNumber !== $targetNumber
            && ($firstName !== '' || $company !== '')
            && $firstName === LotBeneficiaryName::normalize($target->customer_first_name ?? '')
            && LotBeneficiaryName::normalize($originSurname) === LotBeneficiaryName::normalize($targetSurname);
    }

    private function proof(LotAppointment $origin, LotAppointment $target, Appointment $anchor): string
    {
        $slot = fn (?Appointment $appointment) => $appointment ? [
            $appointment->only(['id', 'status', 'technician_id', 'starts_at', 'ends_at', 'updated_at', 'address']),
            $appointment->external_payload['location_precision'] ?? null,
        ] : null;
        $row = function (LotAppointment $row): array {
            $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;

            return [$row->id, $row->row_number, $row->updated_at, $this->address($row), $this->name($row), $operation?->id,
                $operation?->dossier?->version, $operation?->legacy_status, LotImportLocation::planningMetadata($row)['location_precision']];
        };

        return hash('sha256', json_encode([$row($origin), $row($target), $slot($anchor), $slot($target->appointment)], JSON_THROW_ON_ERROR));
    }

    private function stale(): ValidationException
    {
        return ValidationException::withMessages(['pair' => 'Le dossier voisin ou le créneau a changé. Aucun second RDV modifié.']);
    }
}
