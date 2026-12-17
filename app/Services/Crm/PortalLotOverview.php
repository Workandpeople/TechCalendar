<?php

namespace App\Services\Crm;

use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\User;
use App\Services\LotAutoCompletionCalculator;
use Illuminate\Support\Collection;

final class PortalLotOverview
{
    public function __construct(private ClientAccess $access, private LotAutoCompletionCalculator $calculator) {}

    public function canSeeTotals(User $actor, Lot $lot): bool
    {
        return (int) $lot->delegataire_id === (int) $actor->external_client_id
            && ($actor->portal_parent_id === null || $this->access->allows($actor, 'view_reports'))
            && count($this->access->categoryKeys($actor)) === count(PortalCategoryAccess::catalogue());
    }

    public function statistics(User $actor, Collection $lots): array
    {
        $allowed = $lots->filter(fn (Lot $lot): bool => $this->canSeeTotals($actor, $lot));
        if ($allowed->isEmpty()) {
            return [];
        }

        $rows = $this->access->lotRows(LotAppointment::query()->whereIn('lot_id', $allowed->pluck('id')), $actor)
            ->where('excluded_from_lot_stats', false)->get([
                'id', 'lot_id', 'appointment_id', 'status', 'processing_mode', 'excluded_from_lot_stats',
                'physical_satisfaction', 'contact_satisfaction',
            ])->groupBy('lot_id');

        return $allowed->mapWithKeys(function (Lot $lot) use ($rows): array {
            $stats = $this->calculator->calculate($lot, $rows->get($lot->id, collect()));
            foreach (['physical', 'contact'] as $channel) {
                if ($stats[$channel] === null) {
                    continue;
                }
                $data = $stats[$channel];
                $manualTarget = $lot->{$channel.'_appointment_target_count'};
                $stats[$channel] = [...$data,
                    'completed_count' => $data['dissatisfaction_processed_count'],
                    'target_count' => $manualTarget ?? $data['target_count'],
                    'control_target_percentage' => $data['is_sampling'] ? $data['sampling_percentage'] : 100.0,
                    'satisfied_share' => $data['total_count'] > 0 ? round($data['raw_satisfied_count'] * 100 / $data['total_count'], 2) : null,
                ];
            }

            return [$lot->id => $stats];
        })->all();
    }
}
