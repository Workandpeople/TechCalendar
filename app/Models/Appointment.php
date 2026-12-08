<?php

namespace App\Models;

use App\Services\Crm\DossierStatusCatalog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'service_id',
    'technician_id',
    'created_by',
    'customer_first_name',
    'customer_last_name',
    'customer_phone',
    'address',
    'latitude',
    'longitude',
    'starts_at',
    'duration_minutes',
    'ends_at',
    'comment',
    'status',
    'problem_reported_at',
    'external_source',
    'external_reference',
    'external_payload',
])]
class Appointment extends Model
{
    use SoftDeletes;

    protected $hidden = ['global_plus_review', 'global_plus_review_version', 'global_plus_review_pending'];

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PROBLEM = 'problem';

    public const STATUS_CANCELLED = 'cancelled';

    public function scopeOnPlanning(Builder $query): Builder
    {
        $excluded = [...DossierStatusCatalog::STATUSES['problem']['values'], ...DossierStatusCatalog::STATUSES['cancelled']['values']];
        $nonPlanning = array_merge($excluded, ...array_column(array_intersect_key(DossierStatusCatalog::STATUSES,
            array_flip(['pending', 'visited', 'rt_control', 'non_compliant', 'recontrol', 'report'])), 'values'));

        // Keep history queries unchanged; only operational reads opt into this scope.
        return $query->where('appointments.status', self::STATUS_SCHEDULED)
            ->whereNull('appointments.deleted_at')
            ->where(fn ($linked) => $linked->whereNull('appointments.dossier_operation_id')
                ->orWhereExists(fn ($operation) => $operation->selectRaw('1')
                    ->from('dossier_operations as planning_operation')
                    ->join('dossiers as planning_dossier', 'planning_dossier.id', '=', 'planning_operation.dossier_id')
                    ->whereColumn('planning_operation.id', 'appointments.dossier_operation_id')
                    ->whereNull('planning_dossier.deleted_at')
                    ->where(fn ($status) => $status->whereNull('planning_operation.legacy_status')
                        ->orWhere(fn ($known) => $known->whereNotIn('planning_operation.legacy_status', $excluded)
                            ->where(fn ($future) => $future->where('appointments.starts_at', '<=', now())
                                ->orWhereNotIn('planning_operation.legacy_status', $nonPlanning))))));
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dossierOperation(): BelongsTo
    {
        return $this->belongsTo(DossierOperation::class);
    }

    public function lotAppointments(): HasMany
    {
        return $this->hasMany(LotAppointment::class);
    }

    protected function casts(): array
    {
        return [
            'global_plus_review' => 'array',
            'global_plus_review_version' => 'integer',
            'global_plus_review_pending' => 'boolean',
            'dossier_operation_id' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'duration_minutes' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'problem_reported_at' => 'datetime',
            'external_payload' => 'array',
            'deleted_at' => 'datetime',
        ];
    }
}
