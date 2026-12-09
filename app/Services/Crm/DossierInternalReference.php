<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\LotAppointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class DossierInternalReference
{
    public const GENERATED_PATTERN = '/\ADOS-(?:[0-7][0-9A-HJKMNP-TV-Z]{25}|(?:LOT|NATIVE|MANUAL|COFFRAC|RDV|CLIENT)-.+)\z/i';

    public static function businessValue(?string $reference): ?string
    {
        $reference = trim((string) $reference);

        return $reference === '' || preg_match(self::GENERATED_PATTERN, $reference) ? null : $reference;
    }

    public static function select(Builder $dossiers): Builder
    {
        // Different lot references on a single dossier are ambiguous: don't pick one arbitrarily.
        $reference = "NULLIF(TRIM(lot_appointments.internal_reference), '')";
        $rows = DB::table('lot_appointments')
            ->join('dossier_operations', 'dossier_operations.id', '=', 'lot_appointments.dossier_operation_id')
            ->whereColumn('dossier_operations.dossier_id', 'dossiers.id')
            ->where(fn ($query) => $query->whereNull('lot_appointments.source')
                ->orWhere('lot_appointments.source', '!=', LotAppointment::SOURCE_CRM_LINK))
            ->selectRaw("CASE WHEN MIN($reference) = MAX($reference) THEN MIN($reference) END");

        return $dossiers->selectRaw("COALESCE(NULLIF(TRIM(dossiers.legacy_reference), ''), (".$rows->toSql().')) AS listing_internal_reference', $rows->getBindings());
    }

    public static function value(Dossier $dossier): ?string
    {
        return self::select(Dossier::query()->whereKey($dossier->id)->select('dossiers.id'))->value('listing_internal_reference');
    }
}
