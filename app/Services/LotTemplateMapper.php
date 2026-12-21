<?php

namespace App\Services;

use App\Support\LotBeneficiaryName;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

class LotTemplateMapper
{
    public const ENGAGEMENT_HEADER = "Date d'engagement";

    public const HEADERS = [
        "REFERENCE interne de l'opération",
        "NOM du bénéficiaire de l'opération",
        "PRENOM du bénéficiaire de l'opération",
        "ADRESSE de l'opération",
        'CODE POSTAL (sans cedex)',
        'VILLE',
        'numéro de téléphone du bénéficiaire',
        'Adresse de courriel du bénéficiaire',
        "RAISON SOCIALE du bénéficiaire de l'opération",
        "ADRESSE du siège social du bénéficiaire de l'opération",
        'CODE POSTAL (sans cedex) 2',
        'VILLE 2',
        'SIREN du professionnel',
        'RAISON SOCIALE du professionnel',
    ];

    public function normalize(Collection $rows, ?string $requestedLotName = null, ?string $lotType = null): array
    {
        if ($rows->isEmpty()) {
            throw new RuntimeException('Le fichier ne contient aucun dossier.');
        }

        $headers = array_keys($rows->first()['data']);
        $this->validateHeaders($headers);

        $appointments = $rows->map(function (array $row) use ($headers): array {
            if (array_keys($row['data']) !== $headers) {
                throw new RuntimeException('Les colonnes du fichier changent en cours de lecture. Utilise le modèle TechCalendar.');
            }

            $values = array_values($row['data']);
            $text = static fn (int $index): ?string => trim((string) ($values[$index] ?? '')) ?: null;
            $postalCode = $this->normalizePostalCode($text(4), restoreLeadingZeros: true);
            $phone = preg_replace('/[\s.()-]+/', '', $text(6) ?? '');
            if (preg_match('/^[1-9]\d{8}$/', $phone)) {
                $phone = '0'.$phone;
            }
            $siren = preg_replace('/\s+/', '', $text(12) ?? '');
            $name = $text(8) ?: trim(implode(' ', array_filter([$text(2), $text(1)])));
            $mapped = [
                'row_number' => (int) $row['row_number'],
                'external_reference' => $text(0),
                'internal_reference' => $text(0),
                'customer_last_name' => $text(1),
                'customer_first_name' => $text(2),
                'customer_name' => $name ?: 'Client à qualifier',
                'address' => $text(3),
                'address_line' => $text(3),
                'postal_code' => $postalCode,
                'city' => $text(5),
                'customer_phone' => $phone ?: null,
                'customer_email' => $text(7),
                'company_name' => $text(8),
                'beneficiary_address' => $text(9),
                'beneficiary_postal_code' => $this->normalizePostalCode($text(10), restoreLeadingZeros: true),
                'beneficiary_city' => $text(11),
                'installer_siren' => $siren ?: null,
                'installer_name' => $text(13),
                'engagement_date' => $this->engagementDate($values[14] ?? null, (int) $row['row_number'], $row['excel_1904'] ?? false),
                'site_name' => null,
                'department_code' => $postalCode ? (str_starts_with($postalCode, '97') ? substr($postalCode, 0, 3) : substr($postalCode, 0, 2)) : null,
                'confidence' => null,
                'raw_payload' => $row['data'],
                'import_format' => 'techcalendar_v1',
            ];
            $mapped['warnings'] = $this->warningsFor($mapped);

            return $mapped;
        })->values()->all();

        return [
            'lot_name' => $requestedLotName,
            'appointments' => $this->numberBeneficiaryPairs($appointments),
            'rejected_rows' => [],
            'summary' => 'Import du modèle TechCalendar : correspondance fixe des colonnes.',
        ];
    }

    private function numberBeneficiaryPairs(array $appointments): array
    {
        $groups = [];
        foreach ($appointments as $index => $appointment) {
            [$surname, $number] = LotBeneficiaryName::splitNumber($appointment['customer_last_name'] ?? '');
            $firstName = $appointment['customer_first_name'];
            $company = $appointment['company_name'];
            $address = $appointment['address'];
            $postalCode = $appointment['postal_code'];
            $city = $appointment['city'];
            if ($surname === '' || (! $firstName && ! $company) || ! $address || ! $city
                || ! preg_match('/^[0-9]{5}$/D', $postalCode ?? '')
                || in_array(LotBeneficiaryName::normalize($address), array_map(LotBeneficiaryName::normalize(...), [$city, $postalCode, $postalCode.' '.$city]), true)
                || ($number === null && mb_strlen($surname) > 118)) {
                continue;
            }
            $key = serialize(array_map(LotBeneficiaryName::normalize(...), [$surname, $firstName ?? '', $company ?? '', $address, $postalCode, $city]));
            $groups[$key][] = [$index, $surname, $number];
        }

        foreach ($groups as $rows) {
            if (count($rows) !== 2) {
                continue;
            }
            foreach ($rows as $position => [$index, $surname, $number]) {
                if ($number !== null) {
                    continue;
                }
                $otherNumber = $rows[1 - $position][2];
                $surname .= ' '.($otherNumber === null ? $position + 1 : 3 - $otherNumber);
                $appointments[$index]['customer_last_name'] = $surname;
                if (! $appointments[$index]['company_name']) {
                    $appointments[$index]['customer_name'] = trim($appointments[$index]['customer_first_name'].' '.$surname);
                }
            }
        }

        return $appointments;
    }

    public function warningsFor(array $appointment): array
    {
        $warnings = [];
        if (blank($appointment['company_name'] ?? null) && blank($appointment['customer_first_name'] ?? null) && blank($appointment['customer_last_name'] ?? null)) {
            $warnings[] = 'Nom ou raison sociale du bénéficiaire absent.';
        }
        if (blank($appointment['address'] ?? null)) {
            $warnings[] = 'Adresse de l’inspection absente.';
        }
        foreach (['postal_code' => 'inspection', 'beneficiary_postal_code' => 'siège'] as $field => $label) {
            if (filled($appointment[$field] ?? null) && ! preg_match('/^\d{5}$/', $appointment[$field])) {
                $warnings[] = 'Code postal '.$label.' invalide.';
            }
        }
        if (filled($appointment['installer_siren'] ?? null) && ! preg_match('/^\d{9}$/', $appointment['installer_siren'])) {
            $warnings[] = 'Le SIREN de l’installateur doit contenir 9 chiffres.';
        }
        if (filled($appointment['customer_email'] ?? null) && ! filter_var($appointment['customer_email'], FILTER_VALIDATE_EMAIL)) {
            $warnings[] = 'Adresse email du bénéficiaire invalide.';
        }
        $limits = [
            'internal_reference' => [255, 'référence interne'],
            'customer_first_name' => [120, 'prénom du bénéficiaire'],
            'customer_last_name' => [120, 'nom du bénéficiaire'],
            'company_name' => [255, 'raison sociale du bénéficiaire'],
            'installer_name' => [255, 'raison sociale de l’installateur'],
            'customer_email' => [255, 'email du bénéficiaire'],
            'address' => [255, 'adresse de l’inspection'],
            'beneficiary_address' => [500, 'adresse du siège'],
            'city' => [120, 'ville de l’inspection'],
            'beneficiary_city' => [120, 'ville du siège'],
        ];
        foreach ($limits as $field => [$max, $label]) {
            if (mb_strlen((string) ($appointment[$field] ?? '')) > $max) {
                $warnings[] = 'Valeur trop longue pour « '.$label.' » (maximum '.$max.' caractères).';
            }
        }

        return $warnings;
    }

    private function validateHeaders(array $headers): void
    {
        foreach (self::HEADERS as $index => $expected) {
            if ($this->headerKey($headers[$index] ?? '') !== $this->headerKey($expected)) {
                throw new RuntimeException(sprintf(
                    'Le fichier ne respecte pas le modèle TechCalendar. Colonne %s attendue : « %s » ; reçue : « %s ». Conserve l’ordre des 14 colonnes du modèle.',
                    chr(65 + $index), preg_replace('/ 2$/', '', $expected), $headers[$index] ?? '(absente)',
                ));
            }
        }
        if (count($headers) !== count(self::HEADERS) && (count($headers) !== 15
            || $this->headerKey($headers[14]) !== $this->headerKey(self::ENGAGEMENT_HEADER))) {
            throw new RuntimeException('Le modèle attend les 14 colonnes A à N, puis éventuellement « Date d’engagement » en O.');
        }
    }

    private function engagementDate(?string $value, int $line, bool $excel1904): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{5}(?:\.\d+)?$/D', $value)) {
            $epoch = new \DateTimeImmutable($excel1904 ? '1904-01-01' : '1899-12-30');

            return $epoch->modify('+'.(int) $value.' days')->format('Y-m-d');
        }
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($parsed && $parsed->format($format) === $value && (int) $parsed->format('Y') >= 1900) {
                return $parsed->format('Y-m-d');
            }
        }

        throw new RuntimeException("Ligne $line, colonne O : date d’engagement invalide (JJ/MM/AAAA).");
    }

    private function headerKey(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($value)));
    }

    public function normalizePostalCode(?string $value, bool $restoreLeadingZeros = false): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/[\s\p{Z}]+/u', '', $value) ?? $value;
        if ($value === '') {
            return null;
        }

        // Only file imports restore leading zeroes lost by numeric spreadsheet cells.
        return $restoreLeadingZeros && preg_match('/^[0-9]{1,5}$/D', $value) ? str_pad($value, 5, '0', STR_PAD_LEFT) : $value;
    }
}
