<?php

namespace App\Services\Crm;

use App\Exceptions\AppointmentPlacementConflict;
use App\Models\Appointment;
use App\Models\User;
use App\Services\Mymar\MymarSlotGuard;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AppointmentSlotAvailability
{
    public const NEARBY_DISTANCE_KM = 1.0;

    public function sameSite(array $location, Appointment $appointment): bool
    {
        // Approximate or unverified points cannot prove co-location or a distance below 1 km.
        if (in_array($location['location_precision'] ?? $location['external_payload']['location_precision'] ?? null, ['city', 'unverified'], true)
            || in_array($appointment->external_payload['location_precision'] ?? null, ['city', 'unverified'], true)) {
            return false;
        }
        $address = $this->normalizeAddress($location['address'] ?? '');
        if ($address !== '' && $address === $this->normalizeAddress($appointment->address ?? '')) {
            return true;
        }
        $from = DossierLocation::point($location['latitude'] ?? null, $location['longitude'] ?? null);
        $to = DossierLocation::point($appointment->latitude, $appointment->longitude);
        if ($from === null || $to === null) {
            return false;
        }
        $deltaLat = deg2rad($to['latitude'] - $from['latitude']);
        $deltaLng = deg2rad($to['longitude'] - $from['longitude']);
        $a = min(1.0, max(0.0, sin($deltaLat / 2) ** 2
            + cos(deg2rad($from['latitude'])) * cos(deg2rad($to['latitude'])) * sin($deltaLng / 2) ** 2));

        return round(6371 * 2 * atan2(sqrt($a), sqrt(1 - $a)), 9) < self::NEARBY_DISTANCE_KM;
    }

    public function overlaps(int $technicianId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreId = null): Collection
    {
        return Appointment::query()->when(config('crm.v2_enabled'), fn ($query) => $query->onPlanning())->where('technician_id', $technicianId)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get(['id', 'address', 'latitude', 'longitude', 'starts_at', 'ends_at', 'external_payload']);
    }

    /** Called after locking the technician, inside the booking/edit transaction. */
    public function assertAvailable(User $technician, CarbonInterface $start, CarbonInterface $end, array $location, ?int $ignoreId = null, bool $forced = false, array $additionalConflicts = [], ?int $confirmedLotNeighborId = null): array
    {
        $checks = $this->inspect($technician, $start, $end, $location, $ignoreId, $confirmedLotNeighborId);
        $checks['conflicts'] = [...$checks['conflicts'], ...$additionalConflicts, ...app(MymarSlotGuard::class)->liveConflicts($technician->id, $start, $end)];
        // An uncertain external COMMIT cannot safely be overridden, even by force.
        if (collect($checks['conflicts'])->contains(fn ($conflict) => in_array($conflict['type'], ['mymar_pending', 'mymar_unknown'], true))) {
            throw AppointmentPlacementConflict::fromConflicts($checks['conflicts'], false);
        }
        if (! $forced && $checks['conflicts'] !== []) {
            throw AppointmentPlacementConflict::fromConflicts($checks['conflicts']);
        }

        return $checks;
    }

    public function inspect(User $technician, CarbonInterface $start, CarbonInterface $end, array $location, ?int $ignoreId = null, ?int $confirmedLotNeighborId = null): array
    {
        $overlaps = $this->overlaps($technician->id, $start, $end, $ignoreId);
        $absences = $technician->absences()->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get(['id']);
        $conflicts = app(MymarSlotGuard::class)->pendingConflicts($technician->id, $start, $end, $location['mymar_request_id'] ?? null);
        if ($absences->isNotEmpty()) {
            $conflicts[] = ['field' => 'starts_at', 'type' => 'absence', 'message' => 'Le technicien est absent sur ce créneau.'];
        }
        // A confirmed lot pair proves only its one neighbor's co-location, not that of other visits.
        if ($overlaps->contains(fn (Appointment $appointment): bool => $appointment->id !== $confirmedLotNeighborId && ! $this->sameSite($location, $appointment))) {
            $conflicts[] = ['field' => 'starts_at', 'type' => 'overlap', 'message' => 'Ce technicien a déjà un RDV sur ce créneau à une autre adresse (distance non vérifiée ou supérieure ou égale à 1 km).'];
        }

        return ['overlapping_appointment_ids' => $overlaps->modelKeys(), 'absence_ids' => $absences->modelKeys(), 'conflicts' => $conflicts];
    }

    public function recordForcedPlacement(User $actor, Appointment $appointment, array $checks): void
    {
        $dossier = $appointment->dossierOperation?->dossier;
        if (! $dossier) {
            throw ValidationException::withMessages(['force_placement' => 'Impossible de tracer ce placement forcé sur le dossier. Aucun placement effectué.']);
        }
        $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'appointment_forced',
            'body' => 'Placement forcé du RDV #'.$appointment->id.' confirmé pour le '.$appointment->starts_at->format('d/m/Y H:i').'. Contraintes de planning outrepassées.',
            'changed_fields' => ['appointment_id' => $appointment->id, 'technician_id' => $appointment->technician_id,
                'starts_at' => $appointment->starts_at->toIso8601String(), 'ends_at' => $appointment->ends_at->toIso8601String(),
                'forced_placement' => true, 'confirmed_at' => now()->toIso8601String(), ...$checks],
            'client_visible' => false, 'delegataire_visible' => false]);
    }

    private function normalizeAddress(string $address): string
    {
        $normalized = Str::squish(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($address))) ?? '');

        // A city name, empty label or placeholder alone is not proof of an identical address.
        return strlen($normalized) >= 8 && str_contains($normalized, ' ')
            && preg_match('/[a-z]/', $normalized) && preg_match('/[0-9]/', $normalized) ? $normalized : '';
    }
}
