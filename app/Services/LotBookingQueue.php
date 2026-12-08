<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Services\Crm\LotDossierStatus;
use App\Services\Crm\DossierStatusCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LotBookingQueue
{
    private const PHYSICAL_WORKFLOW_STATES = ['awaiting_visit', 'visited', 'rt_control', 'non_compliant', 'recontrol', 'report'];

    public function eligible(Builder $lots, ?string $channel = null): Builder
    {
        $lots->where('lots.status', '!=', Lot::STATUS_ARCHIVED)->whereHas('appointments', $this->pendingRows(...));
        if (! config('crm.v2_enabled')) {
            return $lots;
        }

        $progress = Lot::query()->select(['id', 'type', 'sampling_percentage', 'physical_sampling_percentage',
            'contact_sampling_percentage', 'physical_appointment_target_count', 'contact_appointment_target_count'])
            ->where('status', '!=', Lot::STATUS_ARCHIVED)
            ->withCount([
                'appointments as included_count' => fn (Builder $rows) => $rows->where('excluded_from_lot_stats', false),
                'appointments as physical_done' => $this->physicalProcessedRows(...),
                'appointments as contact_done' => $this->contactProcessedRows(...),
            ]);

        return $lots->whereIn('lots.id', DB::query()->fromSub($progress, 'lot_progress')->select('id')
            ->where(function ($query) use ($channel): void {
                if ($channel !== 'contact') {
                    $query->where(fn ($physical) => $this->openChannel($physical, 'physical',
                        Lot::TYPE_FULL_CONTROL, Lot::TYPE_SAMPLE_CONTROL));
                }
                if ($channel !== 'physical') {
                    $query->orWhere(fn ($contact) => $this->openChannel($contact, 'contact',
                        Lot::TYPE_FULL_CONTACT_CONTROL, Lot::TYPE_SAMPLE_CONTACT_CONTROL));
                }
            }));
    }

    public function pendingRows(Builder $rows): void
    {
        $rows->whereNull('appointment_id')->whereIn('status', [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW])
            ->where('excluded_from_lot_stats', false);
        if (config('crm.v2_enabled')) {
            $rows->whereNull('contact_satisfaction')
                ->where(fn (Builder $mode) => $mode->whereNull('processing_mode')->orWhere('processing_mode', '!=', LotAppointment::PROCESSING_MODE_CONTACT))
                ->whereDoesntHave('crmOperation', fn (Builder $operation) => $operation->where(fn (Builder $state) => $state
                    ->whereNull('legacy_status')->orWhereNotIn('legacy_status', DossierStatusCatalog::STATUSES['pending']['values'])));
        }
    }

    public function rowCanBeQueued(LotAppointment $row): bool
    {
        $status = config('crm.v2_enabled') ? LotDossierStatus::forRow($row)['key'] ?? null : null;

        return ! $row->excluded_from_lot_stats && $row->appointment_id === null
            && in_array($row->status, [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW], true)
            && $row->processing_mode !== LotAppointment::PROCESSING_MODE_CONTACT && $row->contact_satisfaction === null
            && in_array($status, [null, 'pending'], true);
    }

    public function filterStatus(LotAppointment $row): string
    {
        $status = config('crm.v2_enabled') ? LotDossierStatus::forRow($row)['key'] ?? null : null;

        return match (true) {
            $status !== null && $status !== 'pending' && $status !== 'awaiting_visit' => $status,
            $row->appointment?->status === Appointment::STATUS_CANCELLED => 'cancelled',
            $status === 'awaiting_visit', $row->appointment_id !== null, $row->status === LotAppointment::STATUS_PLACED => 'placed',
            $row->processing_mode === LotAppointment::PROCESSING_MODE_CONTACT, $row->status === LotAppointment::STATUS_CONTACT_PROCESSED,
                $row->contact_satisfaction !== null => 'contact_processed',
            $this->rowCanBeQueued($row) => 'pending',
            default => 'other',
        };
    }

    public function canProcess(LotAppointment $row, string $channel): bool
    {
        return $this->eligible(Lot::query()->whereKey($row->lot_id), $channel)
            ->whereHas('appointments', function (Builder $rows) use ($row): void {
                $rows->whereKey($row->id);
                $this->pendingRows($rows);
            })->exists();
    }

    public function rowCountsAsPhysical(LotAppointment $row): bool
    {
        return $row->processing_mode !== LotAppointment::PROCESSING_MODE_CONTACT
            && ($row->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL || $row->appointment_id !== null
                || $row->status === LotAppointment::STATUS_PLACED || $row->physical_satisfaction !== null
                || $row->physical_satisfaction_synced_at !== null
                || (config('crm.v2_enabled') && in_array(LotDossierStatus::forRow($row)['key'] ?? null, self::PHYSICAL_WORKFLOW_STATES, true)));
    }

    public function physicalProcessedRows(Builder $rows): void
    {
        $rows->where('excluded_from_lot_stats', false)
            ->where(fn (Builder $mode) => $mode->whereNull('processing_mode')->orWhere('processing_mode', '!=', LotAppointment::PROCESSING_MODE_CONTACT))
            ->where(fn (Builder $done) => $done->whereNotNull('appointment_id')->orWhere('status', LotAppointment::STATUS_PLACED)
                ->orWhere('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)
                ->orWhereNotNull('physical_satisfaction')->orWhereNotNull('physical_satisfaction_synced_at')
                ->when(config('crm.v2_enabled'), fn (Builder $done) => $done->orWhereHas('crmOperation',
                    fn (Builder $operation) => $operation->whereIn('legacy_status', array_merge(...array_map(
                        fn (string $state) => DossierStatusCatalog::STATUSES[$state]['values'], self::PHYSICAL_WORKFLOW_STATES,
                    ))))));
    }

    private function contactProcessedRows(Builder $rows): void
    {
        $rows->where('excluded_from_lot_stats', false)
            ->where(fn (Builder $mode) => $mode->whereNull('processing_mode')->orWhere('processing_mode', '!=', LotAppointment::PROCESSING_MODE_PHYSICAL))
            ->where(fn (Builder $done) => $done->where('processing_mode', LotAppointment::PROCESSING_MODE_CONTACT)
                ->orWhere('status', LotAppointment::STATUS_CONTACT_PROCESSED)->orWhereNotNull('contact_satisfaction'));
    }

    private function openChannel(\Illuminate\Database\Query\Builder $lots, string $channel, string $fullType, string $sampleType): void
    {
        // Compare an integer processed count to the unrounded target: reaching it is equivalent to reaching its ceiling.
        $percentage = "CASE WHEN type = ? THEN sampling_percentage WHEN type = ? THEN {$channel}_sampling_percentage END";
        $percentageBindings = [$sampleType, Lot::TYPE_HYBRID_LOCATION_CONTACT];
        $target = "CASE WHEN included_count = 0 THEN 0 WHEN ({$percentage}) IS NULL THEN included_count
            WHEN {$channel}_done = 0 THEN 1 WHEN ({$percentage}) > 100 THEN included_count
            ELSE included_count * ({$percentage}) / 100.0 END";
        $lots->whereIn('type', [$fullType, $sampleType, Lot::TYPE_HYBRID_LOCATION_CONTACT])
            ->whereRaw("{$channel}_done < COALESCE({$channel}_appointment_target_count, $target)",
                [...$percentageBindings, ...$percentageBindings, ...$percentageBindings]);
    }

    public function explainMissing(string $search): Collection
    {
        if ($search === '') {
            return collect();
        }

        $matches = Lot::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(5)->get(['id', 'name', 'status']);
        if ($matches->isEmpty()) {
            return collect();
        }
        $withPendingRows = Lot::query()->whereKey($matches->modelKeys())->whereHas('appointments', $this->pendingRows(...))->pluck('id');

        return $matches->map(fn (Lot $lot) => [
            'id' => $lot->id,
            'name' => $lot->name,
            'reason' => match (true) {
                Lot::isArchivedStatus($lot->status) => 'Lot archivé',
                config('crm.v2_enabled') && $withPendingRows->contains($lot->id) => 'Objectif de placement ou de contact atteint',
                default => 'Aucune ligne à placer (les problèmes RDV sont suivis hors de cette file)',
            },
        ]);
    }
}
