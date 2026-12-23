<?php

namespace App\Observers;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Services\PlanningCounterCache;
use Illuminate\Database\Eloquent\Model;

final class PlanningCounterObserver
{
    public function __construct(private PlanningCounterCache $cache) {}

    public function created(Model $model): void
    {
        if ($model instanceof Appointment && $model->global_plus_review_pending) {
            $this->cache->invalidateIncidents();
        }
        if (! ($model instanceof Dossier || $model instanceof Lot)) {
            $this->cache->invalidate(PlanningCounterCache::bookingScope());
        }
    }

    public function updated(Model $model): void
    {
        if (($model instanceof Appointment && $model->wasChanged(['global_plus_review_pending', 'global_plus_review_version', 'dossier_operation_id']))
            || ($model instanceof Dossier && $model->wasChanged('deleted_at'))
            || ($model instanceof DossierOperation && $model->wasChanged('dossier_id'))) {
            $this->cache->invalidateIncidents();
        }

        $fields = match ($model::class) {
            Appointment::class => ['dossier_operation_id', 'status', 'deleted_at'],
            Dossier::class => ['deleted_at'],
            DossierOperation::class => ['legacy_status', 'source', 'dossier_id'],
            Lot::class => ['type', 'status', 'sampling_percentage', 'physical_sampling_percentage', 'physical_appointment_target_count'],
            LotAppointment::class => ['lot_id', 'appointment_id', 'dossier_operation_id', 'status', 'processing_mode',
                'excluded_from_lot_stats', 'contact_satisfaction', 'physical_satisfaction', 'physical_satisfaction_synced_at'],
        };
        if ($model->wasChanged($fields)) {
            $this->cache->invalidate(PlanningCounterCache::bookingScope());
        }
    }

    public function deleted(Model $model): void
    {
        $this->cache->invalidate(PlanningCounterCache::bookingScope());
        if ($model instanceof Appointment || $model instanceof Dossier || $model instanceof DossierOperation) {
            $this->cache->invalidateIncidents();
        }
    }
}
