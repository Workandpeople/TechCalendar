<?php

namespace App\Services;

use App\Models\Dossier;
use App\Models\LotAppointment;
use App\Services\Crm\DossierLocation;
use Illuminate\Validation\ValidationException;

final class LotImportLocation
{
    public const CITY_WARNING = 'Position approximative : centre de la commune. Adresse exacte à confirmer avant la visite.';

    public const UNVERIFIED_WARNING = DossierLocation::UNVERIFIED_APPOINTMENT_WARNING;

    public const FAILED_WARNING = 'Adresse et commune non localisées. Vérifiez la rue, le code postal et la ville.';

    public function __construct(private readonly MapboxAddressGeocoder $geocoder) {}

    public function resolveRow(array $row, string $mode = 'address', ?int $authorId = null, array &$cache = []): array
    {
        $address = $row['address'] ?? null;
        $postalCode = $row['postal_code'] ?? null;
        $city = $row['city'] ?? null;
        $result = $this->geocode($address, $postalCode, $city, $mode, $cache);
        $automaticCity = $mode === 'address' && ($result['precision'] ?? null) === 'city';

        if ($automaticCity && blank($address)) {
            $address = $postalCode.' '.$city;
        }
        $row['address'] = $address;

        return [
            'address' => $address,
            'latitude' => $result['latitude'] ?? null,
            'longitude' => $result['longitude'] ?? null,
            'mapbox_address' => $result['formatted_address'] ?? null,
            'mapbox_id' => $result['mapbox_id'] ?? null,
            'mapbox_confidence' => $result['mapbox_confidence'] ?? null,
            'location_warnings' => $result['warnings'],
            'location_auto_city_hash' => $automaticCity ? self::addressHash($row) : null,
            'location_review' => $authorId !== null ? self::review($mode, $row, $authorId) : null,
        ];
    }

    private function geocode(?string $address, ?string $postalCode, ?string $city, string $mode, array &$cache): array
    {
        $hasLocality = filled($city) && preg_match('/^[0-9]{5}$/D', $postalCode ?? '');
        $locality = $hasLocality ? $postalCode.' '.$city : null;
        if ($mode === 'address') {
            if (filled($address) && $address !== $locality && $address !== $city) {
                $query = trim(implode(' ', array_filter([$address, $postalCode, $city])));
                $precise = $cache['address'][$query] ??= $this->geocoder->geocode($query);
                if (self::hasPoint($precise)) {
                    return $precise;
                }
            }
            if ($locality !== null) {
                $commune = $cache['city'][$locality] ??= $this->geocoder->geocodeCity($locality);
                if (($commune['precision'] ?? null) === 'city' && self::hasPoint($commune)) {
                    return [...$commune, 'warnings' => []];
                }
            }

            return ['warnings' => [self::FAILED_WARNING]];
        }
        if (! in_array($mode, ['city', 'unverified'], true) || blank($address) || $locality === null) {
            throw ValidationException::withMessages(['geocoding_mode' => 'Renseignez l’adresse, un code postal à 5 chiffres et la ville avant de choisir ce repli.']);
        }
        if ($mode === 'unverified') {
            return ['latitude' => null, 'longitude' => null, 'precision' => 'unverified', 'provider' => null,
                'warnings' => [self::UNVERIFIED_WARNING]];
        }
        $result = $this->geocoder->geocodeCity($locality);
        if (($result['precision'] ?? null) !== 'city' || ! self::hasPoint($result)) {
            throw ValidationException::withMessages(['geocoding_mode' => 'Commune non confirmée : vérifiez le code postal et la ville, ou choisissez de conserver l’adresse sans GPS.']);
        }

        return [...$result, 'warnings' => [self::CITY_WARNING]];
    }

    public static function review(string $mode, array $row, int $authorId): ?array
    {
        return in_array($mode, ['city', 'unverified'], true) ? ['version' => 1, 'mode' => $mode,
            'address_hash' => self::addressHash($row), 'reviewed_by' => $authorId, 'reviewed_at' => now()->toIso8601String()] : null;
    }

    public static function acceptedMode(array $row): ?string
    {
        if (self::automaticCity($row)) {
            return 'city';
        }

        $review = $row['location_review'] ?? null;
        if (! is_array($review) || ($review['version'] ?? null) !== 1 || ! in_array($review['mode'] ?? null, ['city', 'unverified'], true)
            || ! is_int($review['reviewed_by'] ?? null) || $review['reviewed_by'] < 1 || ! is_string($review['reviewed_at'] ?? null)
            || ! is_string($review['address_hash'] ?? null) || ! hash_equals(self::addressHash($row), $review['address_hash'])
            || blank($row['address'] ?? null) || blank($row['city'] ?? null) || ! preg_match('/^[0-9]{5}$/D', $row['postal_code'] ?? '')) {
            return null;
        }
        return ($review['mode'] === 'city') === self::hasPoint($row) ? $review['mode'] : null;
    }

    public static function automaticCity(array $row): bool
    {
        $hash = $row['location_auto_city_hash'] ?? null;

        return is_string($hash) && hash_equals(self::addressHash($row), $hash) && self::hasPoint($row);
    }

    public static function blockingWarnings(array $row): array
    {
        $accepted = match (self::acceptedMode($row)) {
            'city' => self::CITY_WARNING, 'unverified' => self::UNVERIFIED_WARNING, default => null,
        };

        return array_values(array_filter($row['warnings'] ?? [], fn ($warning) => filled($warning) && $warning !== $accepted));
    }

    public static function geocodingWarnings(array $row): array
    {
        // Older previews did not distinguish location warnings from business validation errors.
        return $row['location_warnings'] ?? ['Adresse absente.', 'Token Mapbox absent.', 'Mapbox n’a pas pu géocoder l’adresse.',
            'Adresse non localisée avec suffisamment de précision. Vérifiez la rue, le code postal et la ville ; aucune position approximative n’est utilisée pour le planning.',
            'Erreur pendant le géocodage Mapbox.', 'Erreur pendant le géocodage.', self::FAILED_WARNING, self::CITY_WARNING, self::UNVERIFIED_WARNING];
    }

    public static function appointmentRow(LotAppointment $appointment): array
    {
        return [...($appointment->raw_payload ?? []), ...$appointment->only(['address', 'postal_code', 'city', 'latitude', 'longitude'])];
    }

    public static function applyDossierAddress(LotAppointment $row, Dossier $dossier): void
    {
        $address = $dossier->only(['address', 'postal_code', 'city']);
        $point = DossierLocation::coordinates($dossier);
        if ($point === null && $row->only(array_keys($address)) === $address) {
            return;
        }

        $row->forceFill([...$address,
            'department_code' => DossierLocation::departmentCode($dossier->postal_code) ?: null,
            'latitude' => $point['latitude'] ?? null,
            'longitude' => $point['longitude'] ?? null,
            'raw_payload' => [...($row->raw_payload ?? []), ...$address,
                'location_review' => null,
                'mapbox_id' => $point ? ($dossier->inspection_geocode['mapbox_id'] ?? null) : null,
                'location_auto_city_hash' => $point && ($dossier->inspection_geocode['precision'] ?? null) === 'city'
                    ? self::addressHash($address) : null,
            ],
        ]);
    }

    public static function canPlan(LotAppointment $appointment): bool
    {
        return DossierLocation::point($appointment->latitude, $appointment->longitude) !== null
            || (config('crm.v2_enabled') && self::acceptedMode(self::appointmentRow($appointment)) === 'unverified');
    }

    public static function planningMetadata(LotAppointment $appointment): array
    {
        $mode = self::acceptedMode(self::appointmentRow($appointment));

        return ['location_precision' => $mode ?? (DossierLocation::point($appointment->latitude, $appointment->longitude) ? 'address' : 'unverified'),
            'location_warning' => match ($mode) {
                'city' => self::CITY_WARNING, 'unverified' => self::UNVERIFIED_WARNING, default => null
            }];
    }

    private static function addressHash(array $row): string
    {
        return hash('sha256', json_encode(array_map(fn ($key) => trim((string) ($row[$key] ?? '')), ['address', 'postal_code', 'city']), JSON_THROW_ON_ERROR));
    }

    private static function hasPoint(array $result): bool
    {
        return DossierLocation::point($result['latitude'] ?? null, $result['longitude'] ?? null) !== null;
    }
}
