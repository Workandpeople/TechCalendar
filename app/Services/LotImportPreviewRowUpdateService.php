<?php

namespace App\Services;

use App\Models\LotImportPreview;
use App\Services\Crm\DossierLocation;
use Illuminate\Support\Str;
use RuntimeException;

class LotImportPreviewRowUpdateService
{
    public function __construct(
        private readonly ImportedAddressCleaner $addressCleaner,
        private readonly LotImportLocation $location,
        private readonly LotTemplateMapper $templateMapper = new LotTemplateMapper,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(LotImportPreview $preview, int $rowNumber, array $attributes, int $authorId): LotImportPreview
    {
        if ($preview->status !== LotImportPreview::STATUS_COMPLETED) {
            throw new RuntimeException('La preview doit être terminée avant modification.');
        }

        $payload = $preview->payload ?? [];
        $appointments = collect($payload['appointments'] ?? [])->values();
        $appointmentIndex = $appointments->search(fn (array $appointment): bool => (int) ($appointment['row_number'] ?? 0) === $rowNumber);

        if ($appointmentIndex === false) {
            throw new RuntimeException('Ligne introuvable dans la preview.');
        }

        $appointment = $appointments->get($appointmentIndex);
        $attributes = array_replace($appointment, $attributes);
        $cleanAddress = $this->addressCleaner->clean($this->nullableString($attributes['address'] ?? null));
        $postalCode = $this->templateMapper->normalizePostalCode($this->nullableString($attributes['postal_code'] ?? null));
        $city = $this->nullableString($attributes['city'] ?? null);
        $departmentCode = DossierLocation::departmentCode($postalCode) ?: $this->nullableString($attributes['department_code'] ?? null);
        $mode = $attributes['geocoding_mode'] ?? 'address';
        $geocoding = $this->location->geocode($cleanAddress, $postalCode, $city, $mode);
        $businessWarnings = array_values(array_diff($appointment['warnings'] ?? [], LotImportLocation::geocodingWarnings($appointment)));

        $appointment = array_merge($appointment, [
            'customer_name' => $this->customerName($attributes),
            'company_name' => $this->nullableString($attributes['company_name'] ?? null),
            'site_name' => $this->nullableString($attributes['site_name'] ?? null),
            'installer_name' => $this->nullableString($attributes['installer_name'] ?? null),
            'customer_first_name' => $this->nullableString($attributes['customer_first_name'] ?? null),
            'customer_last_name' => $this->nullableString($attributes['customer_last_name'] ?? null),
            'customer_phone' => $this->phoneString($attributes['customer_phone'] ?? null),
            'address' => $cleanAddress,
            'address_line' => $cleanAddress,
            'postal_code' => $postalCode,
            'city' => $city,
            'department_code' => $departmentCode,
            'latitude' => $geocoding['latitude'] ?? null,
            'longitude' => $geocoding['longitude'] ?? null,
            'mapbox_address' => $geocoding['formatted_address'] ?? null,
            'mapbox_id' => $geocoding['mapbox_id'] ?? null,
            'mapbox_confidence' => $geocoding['mapbox_confidence'] ?? null,
            'comment' => $this->nullableString($attributes['comment'] ?? null),
            'warnings' => collect($geocoding['warnings'] ?? [])->filter()->values()->all(),
            'location_warnings' => collect($geocoding['warnings'] ?? [])->filter()->values()->all(),
            'edited_manually' => true,
            'edited_at' => now()->toIso8601String(),
        ]);

        foreach (['internal_reference', 'customer_email', 'installer_siren', 'beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $appointment[$field] = $field === 'beneficiary_postal_code'
                    ? $this->templateMapper->normalizePostalCode($this->nullableString($attributes[$field]))
                    : $this->nullableString($attributes[$field]);
            }
        }

        if (($appointment['import_format'] ?? null) === 'techcalendar_v1') {
            $businessWarnings = $this->templateMapper->warningsFor($appointment);
        }
        $appointment['warnings'] = array_values(array_unique([...$businessWarnings, ...$appointment['warnings']]));
        $appointment['location_review'] = LotImportLocation::review($mode, $appointment, $authorId);

        $appointments->put($appointmentIndex, $appointment);

        $payload['appointments'] = $appointments->values()->all();

        $preview->update([
            'payload' => $payload,
            'normalized_rows' => $appointments->count(),
            'rejected_rows' => count($payload['rejected_rows'] ?? []),
            'stage' => sprintf('Ligne %d modifiée.', $rowNumber),
            'error_message' => null,
        ]);

        return $preview->refresh();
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
