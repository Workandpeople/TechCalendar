<?php

namespace App\Services;

use App\Models\Lot;
use App\Models\LotAppointment;
use App\Services\Crm\DossierBooking;
use App\Services\Mymar\MymarPendingBookingCount;
use Throwable;

class BookingPendingCounts
{
    public function __construct(private DossierBooking $dossiers, private MymarPendingBookingCount $mar) {}

    public function snapshot(bool $refreshMar = false): array
    {
        try {
            $mar = config('crm.v2_enabled') ? $this->mar->count(cachedOnly: ! $refreshMar) : 0;
        } catch (Throwable) {
            $mar = null;
        }
        $cofrac = config('crm.v2_enabled')
            ? $this->dossiers->pendingQuery()->count()
            : app(CoffracAppointmentService::class)->pendingCountLocally();
        $sources = ['cofrac' => $cofrac, 'lots' => $this->lotCount(), 'mar' => $mar];

        return ['sources' => $sources, 'total' => array_sum($sources), 'complete' => $mar !== null];
    }

    private function lotCount(): int
    {
        if (! config('crm.v2_enabled')) {
            return LotAppointment::query()->whereNull('appointment_id')
                ->whereIn('status', [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW])
                ->where('excluded_from_lot_stats', false)
                ->whereHas('lot', fn ($query) => $query->where('status', '!=', Lot::STATUS_COMPLETED))
                ->where(fn ($query) => $query->where('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)
                    ->orWhere(fn ($query) => $query->whereNull('processing_mode')->whereNull('contact_satisfaction')))->count();
        }
        $included = fn ($query) => $query->where('excluded_from_lot_stats', false);
        $physical = fn ($query) => $query->where(fn ($query) => $query->whereNull('processing_mode')
            ->orWhere('processing_mode', '!=', LotAppointment::PROCESSING_MODE_CONTACT));
        $candidates = function ($query) use ($included, $physical): void {
            $included($query);
            $physical($query);
            $query->whereNull('appointment_id')->whereIn('status', [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW])
                ->where(fn ($query) => $query->where('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)->orWhereNull('contact_satisfaction'));
        };
        $lots = Lot::query()->select(['id', 'type', 'sampling_percentage', 'physical_sampling_percentage', 'physical_appointment_target_count'])
            ->whereIn('type', [Lot::TYPE_FULL_CONTROL, Lot::TYPE_SAMPLE_CONTROL, Lot::TYPE_HYBRID_LOCATION_CONTACT])
            ->where('status', '!=', Lot::STATUS_COMPLETED)
            ->withCount([
                'appointments as included_count' => $included,
                'appointments as physical_processed_count' => function ($query) use ($included, $physical): void {
                    $included($query);
                    $physical($query);
                    $query->where(fn ($query) => $query->whereNotNull('appointment_id')->orWhere('status', LotAppointment::STATUS_PLACED)
                        ->orWhere('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)
                        ->orWhereNotNull('physical_satisfaction')->orWhereNotNull('physical_satisfaction_synced_at'));
                },
                'appointments as candidate_count' => function ($query) use ($candidates): void {
                    $candidates($query);
                    // A linked operation already shown in the Cofrac queue must not be counted twice.
                    $query->where(fn ($query) => $query->whereNull('dossier_operation_id')
                        ->orWhereNotIn('dossier_operation_id', $this->dossiers->pendingQuery()->select('id')));
                },
                'appointments as native_unprocessed_count' => function ($query) use ($candidates): void {
                    $candidates($query);
                    $query->whereIn('dossier_operation_id', $this->dossiers->pendingQuery()->select('id'))
                        ->whereNull('processing_mode')->whereNull('physical_satisfaction')->whereNull('physical_satisfaction_synced_at');
                },
            ])->get();

        return (int) $lots->sum(function (Lot $lot): int {
            $percentage = $lot->physicalSamplingPercentage();
            $target = (int) $lot->included_count;
            if ($target > 0 && $percentage !== null) {
                $target = max(1, (int) ceil($target * max(0, min(100, $percentage)) / 100));
            }
            $target = $lot->physical_appointment_target_count ?? $target;

            return min((int) $lot->candidate_count, max(0, $target - $lot->physical_processed_count - $lot->native_unprocessed_count));
        });
    }
}
