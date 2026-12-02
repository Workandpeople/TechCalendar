<?php

namespace App\Services\Crm;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class PortalDossierProfessional
{
    public static function select(Builder $dossiers, int $organisationId): void
    {
        [$sql, $bindings] = self::expression($organisationId);
        $dossiers->selectRaw($sql.' AS listing_professional', $bindings);
    }

    public static function filter(Builder $dossiers, int $organisationId, string $term): void
    {
        [$sql, $bindings] = self::expression($organisationId);
        $dossiers->whereRaw($sql." LIKE ? ESCAPE '!'", [...$bindings, self::pattern($term)]);
    }

    public static function filterLotRows(Builder $rows, string $term): void
    {
        $rows->whereRaw("lot_appointments.installer_name LIKE ? ESCAPE '!'", [self::pattern($term)]);
    }

    /** Use column N from an owned lot when unambiguous, otherwise use the dossier's own installer. */
    private static function expression(int $organisationId): array
    {
        $linked = self::linked($organisationId);
        $legacy = self::linked($organisationId, legacy: true);

        return ["COALESCE((".$linked->toSql().'), ('.$legacy->toSql()."), NULLIF(TRIM(dossiers.installer_name), ''))",
            [...$linked->getBindings(), ...$legacy->getBindings()]];
    }

    private static function linked(int $organisationId, bool $legacy = false): QueryBuilder
    {
        $rows = DB::table('dossier_operations')->whereColumn('dossier_operations.dossier_id', 'dossiers.id');
        if ($legacy) {
            $rows->join('appointments', 'appointments.dossier_operation_id', '=', 'dossier_operations.id')
                ->join('lot_appointments', 'lot_appointments.appointment_id', '=', 'appointments.id')
                ->whereNull('lot_appointments.dossier_operation_id');
        } else {
            $rows->join('lot_appointments', 'lot_appointments.dossier_operation_id', '=', 'dossier_operations.id');
        }
        $name = "NULLIF(TRIM(lot_appointments.installer_name), '')";

        return $rows->join('lots', 'lots.id', '=', 'lot_appointments.lot_id')
            ->where('lots.delegataire_id', $organisationId)
            ->selectRaw("CASE WHEN MIN($name) = MAX($name) THEN MIN($name) END");
    }

    private static function pattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)).'%';
    }
}
