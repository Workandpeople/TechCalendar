<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LotListFilters
{
    /** Rows and operations are already loaded for the lot indicators. */
    public function detailCounts(Collection $rows, array $filters): array
    {
        $counts = [];
        $selected = [];
        foreach ($filters as $key => $value) {
            $selected[str_replace('appointment_', '', $key)] = $value;
        }
        foreach ($rows as $row) {
            $values = [
                'status' => [$row->status],
                'dossier_status' => config('crm.v2_enabled') ? array_filter([LotDossierStatus::forRow($row)['key'] ?? null]) : [],
                'processing' => array_keys(array_filter([
                    'physical' => $row->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL || $row->appointment_id || $row->status === LotAppointment::STATUS_PLACED,
                    'contact' => $row->processing_mode === LotAppointment::PROCESSING_MODE_CONTACT || $row->status === LotAppointment::STATUS_CONTACT_PROCESSED || $row->contact_satisfaction !== null,
                    'excluded' => $row->excluded_from_lot_stats,
                ])),
                'satisfaction' => array_keys(array_filter([
                    'satisfied' => $row->physical_satisfaction === true || $row->contact_satisfaction === true,
                    'unsatisfied' => $row->physical_satisfaction === false || $row->contact_satisfaction === false,
                ])),
                'global_plus' => [(string) (int) $row->added_to_global_plus],
            ];
            GroupedFilterCounts::accumulate($counts, $values, $selected);
        }

        return $counts;
    }

    /** One grouped read for all facets, before pagination. Each facet ignores its own selection. */
    public function apply(Builder $query, array $filters, bool $flat = false): array
    {
        $base = (clone $query)->withoutEagerLoads()->reorder();
        if ($flat) {
            $groups = DB::query()->fromSub($base->select(['lot_id', 'service_id', 'appointment_id', 'dossier_operation_id']), 'r')
                ->join('lots as l', 'l.id', '=', 'r.lot_id')
                ->leftJoin('appointments as a', fn ($join) => $join->on('a.id', '=', 'r.appointment_id')->whereNull('a.deleted_at'))
                ->leftJoin('dossier_operations as op', 'op.id', '=', DB::raw('COALESCE(a.dossier_operation_id, r.dossier_operation_id)'))
                ->selectRaw('op.legacy_status, a.status as appointment_state, COUNT(*) as amount')
                ->groupBy('op.legacy_status', 'a.status');
        } else {
            $groups = DB::query()->fromSub($base->select(['id', 'name', 'status', 'type', 'delegataire_id', 'delegataire', 'service_id']), 'l')
                ->leftJoin('lot_appointments as r', 'r.lot_id', '=', 'l.id');
        }
        $groups->selectRaw('l.id, l.name, l.status, l.type, l.delegataire_id, l.delegataire, COALESCE(r.service_id, l.service_id) as sheet')
            ->groupBy('l.id', 'l.name', 'l.status', 'l.type', 'l.delegataire_id', 'l.delegataire', 'r.service_id', 'l.service_id');

        $selected = [
            'delegates' => $filters['delegates'] ?? [],
            'sheets' => array_map('intval', $filters['sheets'] ?? []),
            'status' => ($filters['status'] ?? '') === 'all' ? [] : array_filter([$filters['status'] ?? null]),
            'type' => array_filter([$filters['type'] ?? null]),
            'lots' => array_filter([(int) ($filters['lot_id'] ?? 0)]),
            'states' => array_filter([$filters['dossier_status'] ?? null]),
        ];
        $counts = $labels = $seen = $ids = [];
        foreach ($groups->get() as $row) {
            $id = (int) $row->id;
            $delegate = $row->delegataire_id ? (string) $row->delegataire_id : (filled($row->delegataire) ? 'name:'.$row->delegataire : null);
            $state = null;
            if ($flat) {
                $state = $row->legacy_status !== null ? DossierStatusCatalog::describe($row->legacy_status)['key']
                    : ($row->appointment_state === Appointment::STATUS_PROBLEM ? 'problem' : null);
            }
            $values = ['delegates' => $delegate, 'sheets' => $row->sheet ? (int) $row->sheet : null,
                'status' => Lot::normalizedStatus($row->status), 'type' => $row->type, 'lots' => $id, 'states' => $state];
            $mismatches = [];
            foreach ($values as $key => $value) {
                if ($selected[$key] && ! in_array($value, $selected[$key], true)) {
                    $mismatches[] = $key;
                }
            }
            if (! $mismatches) {
                $ids[$id] = true;
            }
            if ($delegate !== null) {
                $labels['delegates'][$delegate] = $row->delegataire ?: 'Délégataire '.$delegate;
            }
            $labels['lots'][$id] = $row->name;
            foreach ($values as $key => $value) {
                if ($value === null || ($mismatches && $mismatches !== [$key])) {
                    continue;
                }
                if (! $flat && isset($seen[$key][$value][$id])) {
                    continue;
                }
                $seen[$key][$value][$id] = true;
                $counts[$key][$value] = ($counts[$key][$value] ?? 0) + ($flat ? $row->amount : 1);
            }
        }

        $query->whereIntegerInRaw($flat ? 'lot_appointments.lot_id' : 'lots.id', array_keys($ids));
        if ($flat) {
            if ($selected['states']) {
                LotDossierStatus::filter($query, $selected['states'][0]);
            }
            if ($selected['sheets']) {
                $query->where(fn ($rows) => $rows->whereIn('service_id', $selected['sheets'])
                    ->orWhere(fn ($fallback) => $fallback->whereNull('service_id')
                        ->whereHas('lot', fn ($lot) => $lot->whereIn('service_id', $selected['sheets']))));
            }
        }
        $sheetIds = array_merge(array_keys($counts['sheets'] ?? []), $selected['sheets']);
        $labels['sheets'] = Service::query()->whereIntegerInRaw('id', $sheetIds)->orderBy('name')->pluck('name', 'id')->all();
        foreach (['delegates', 'lots'] as $key) {
            $labels[$key] = array_intersect_key($labels[$key] ?? [], ($counts[$key] ?? []) + array_flip($selected[$key]));
            natcasesort($labels[$key]);
        }

        return compact('counts', 'labels');
    }
}
