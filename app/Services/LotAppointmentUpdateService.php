<?php

namespace App\Services;

use App\Models\Dossier;
use App\Models\LotAppointment;
use App\Models\User;
use App\Services\Crm\DossierLocation;
use App\Services\Crm\LotDossiers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LotAppointmentUpdateService
{
    public function __construct(
        private readonly ImportedAddressCleaner $addressCleaner,
        private readonly MapboxAddressGeocoder $geocoder,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(LotAppointment $appointment, array $attributes, ?User $actor = null): LotAppointment
    {
        $snapshot = $appointment->getRawOriginal();
        if (isset($attributes['edit_version']) && ! hash_equals(hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), $attributes['edit_version'])) {
            throw ValidationException::withMessages(['edit_version' => 'Cette ligne a changé. Rouvrez le formulaire avant de modifier ses informations.']);
        }
        $attributes = array_replace($appointment->getAttributes(), $attributes);
        $cleanAddress = $this->addressCleaner->clean($this->nullableString($attributes['address'] ?? null));
        $postalCode = (new LotTemplateMapper)->normalizePostalCode($this->nullableString($attributes['postal_code'] ?? null));
        $city = $this->nullableString($attributes['city'] ?? null);
        $departmentCode = $this->departmentFromPostalCode($postalCode)
            ?: $this->nullableString($attributes['department_code'] ?? null);
        $rawPayload = $appointment->raw_payload ?? [];
        $forceGeocode = (bool) ($attributes['force_geocode'] ?? false);
        $addressChanged = $this->fullAddress($appointment->address, $appointment->postal_code, $appointment->city)
            !== $this->fullAddress($cleanAddress, $postalCode, $city);
        $hasAcceptedLocation = LotImportLocation::acceptedMode(LotImportLocation::appointmentRow($appointment)) !== null;
        $geocoding = $forceGeocode || $addressChanged || (! $hasAcceptedLocation && ($appointment->latitude === null || $appointment->longitude === null))
            ? $this->geocoder->geocode($this->fullAddress($cleanAddress, $postalCode, $city))
            : null;

        $rawPayload = array_merge($rawPayload, [
            'company_name' => $this->nullableString($attributes['company_name'] ?? null),
            'site_name' => $this->nullableString($attributes['site_name'] ?? null),
            'installer_name' => $this->nullableString($attributes['installer_name'] ?? null),
            'postal_code' => $postalCode,
            'city' => $city,
            'edited_manually' => true,
            'edited_at' => now()->toIso8601String(),
        ]);

        if ($geocoding !== null) {
            $rawPayload = array_merge($rawPayload, [
                'mapbox_address' => $geocoding['formatted_address'] ?? null,
                'mapbox_id' => $geocoding['mapbox_id'] ?? null,
                'mapbox_confidence' => $geocoding['mapbox_confidence'] ?? null,
                'location_review' => null,
                'location_auto_city_hash' => null,
            ]);
        }

        $updatePayload = [
            'external_reference' => $this->nullableString($attributes['external_reference'] ?? null),
            'customer_name' => $this->customerName($attributes),
            'company_name' => $this->nullableString($attributes['company_name'] ?? null),
            'site_name' => $this->nullableString($attributes['site_name'] ?? null),
            'installer_name' => $this->nullableString($attributes['installer_name'] ?? null),
            'customer_first_name' => $this->nullableString($attributes['customer_first_name'] ?? null),
            'customer_last_name' => $this->nullableString($attributes['customer_last_name'] ?? null),
            'customer_phone' => $this->phoneString($attributes['customer_phone'] ?? null),
            'address' => $cleanAddress,
            'postal_code' => $postalCode,
            'city' => $city,
            'department_code' => $departmentCode,
            'latitude' => $geocoding !== null ? ($geocoding['latitude'] ?? null) : $appointment->latitude,
            'longitude' => $geocoding !== null ? ($geocoding['longitude'] ?? null) : $appointment->longitude,
            'ai_warnings' => $geocoding !== null ? collect($geocoding['warnings'] ?? [])->filter()->values()->all() : $appointment->ai_warnings,
            'raw_payload' => $rawPayload,
            'comment' => $this->nullableString($attributes['comment'] ?? null),
        ];

        if (array_key_exists('unsuccessful_visits_count', $attributes)) {
            $updatePayload['unsuccessful_visits_count'] = max(0, (int) $attributes['unsuccessful_visits_count']);
        }

        foreach (['internal_reference', 'customer_email', 'installer_siren', 'beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $updatePayload[$field] = $field === 'beneficiary_postal_code'
                    ? (new LotTemplateMapper)->normalizePostalCode($this->nullableString($attributes[$field]))
                    : $this->nullableString($attributes[$field]);
            }
        }

        DB::transaction(function () use ($appointment, $updatePayload, $snapshot, $actor, $attributes): void {
            $locked = LotAppointment::query()->lockForUpdate()->findOrFail($appointment->id);
            if (json_encode($locked->getRawOriginal()) !== json_encode($snapshot)) {
                throw ValidationException::withMessages(['version' => 'Cette ligne a été modifiée. Rouvrez son détail avant de réessayer.']);
            }
            $locked->fill($updatePayload);
            if ($locked->isDirty(['installer_name', 'installer_siren'])) {
                $locked->forceFill(['tracking_client_id' => null, 'tracking_access_enabled' => false]);
            }
            $locked->save();
            if (config('crm.v2_enabled') && $actor) {
                $operation = $locked->appointment?->dossierOperation ?? $locked->crmOperation;
                if ($operation) {
                    $dossier = Dossier::query()->lockForUpdate()->findOrFail($operation->dossier_id);
                    Gate::forUser($actor)->authorize('update', $dossier);
                    if (isset($attributes['dossier_version']) && (int) $attributes['dossier_version'] !== $dossier->version) {
                        throw ValidationException::withMessages(['dossier_version' => 'Le dossier CRM a changé. Rouvrez le formulaire avant de réessayer.']);
                    }
                    $dossier->fill(app(LotDossiers::class)->attributes($locked));
                    $dossier->forceFill(['inspection_geocode' => DossierLocation::metadata($dossier, [
                        'latitude' => $locked->latitude, 'longitude' => $locked->longitude,
                        'precision' => LotImportLocation::planningMetadata($locked)['location_precision']])])->save();
                    $dossier->increment('version');
                    $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'lot_details_updated',
                        'body' => 'Informations mises à jour depuis le lot. Horaires et preuves des rendez-vous conservés.',
                        'client_visible' => false, 'delegataire_visible' => false]);
                }
            }
        }, 3);

        return $appointment->refresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function customerName(array $payload): string
    {
        $companyName = $this->nullableString($payload['company_name'] ?? null);

        if ($companyName) {
            return $companyName;
        }

        $customerName = $this->nullableString($payload['customer_name'] ?? null);

        if ($customerName) {
            return $customerName;
        }

        $individualName = trim(implode(' ', array_filter([
            $this->nullableString($payload['customer_first_name'] ?? null),
            $this->nullableString($payload['customer_last_name'] ?? null),
        ])));

        if ($individualName !== '') {
            return $individualName;
        }

        return $this->nullableString($payload['site_name'] ?? null) ?: 'Client à qualifier';
    }

    private function fullAddress(?string $address, ?string $postalCode, ?string $city): ?string
    {
        return trim(implode(' ', array_filter([$address, $postalCode, $city]))) ?: null;
    }

    private function departmentFromPostalCode(?string $postalCode): ?string
    {
        if (! $postalCode || ! preg_match('/\b(\d{2})\d{3}\b/', $postalCode, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function phoneString(mixed $value): ?string
    {
        $phone = $this->nullableString($value);

        return $phone === null ? null : Str::limit($phone, 255, '');
    }
}
