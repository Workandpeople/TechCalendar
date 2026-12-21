<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'lot_id',
    'service_id',
    'appointment_id',
    'external_reference',
    'internal_reference',
    'row_number',
    'source',
    'customer_name',
    'engagement_date',
    'company_name',
    'site_name',
    'installer_name',
    'customer_first_name',
    'customer_last_name',
    'customer_phone',
    'customer_email',
    'installer_siren',
    'beneficiary_address',
    'beneficiary_postal_code',
    'beneficiary_city',
    'address',
    'postal_code',
    'city',
    'department_code',
    'latitude',
    'longitude',
    'service_type',
    'service_name',
    'duration_minutes',
    'status',
    'processing_mode',
    'contact_satisfaction',
    'contact_comment',
    'contact_processed_at',
    'contact_processed_by',
    'physical_satisfaction',
    'physical_satisfaction_synced_at',
    'unsuccessful_visits_count',
    'added_to_global_plus',
    'global_plus_demand_id',
    'global_plus_intervention_id',
    'global_plus_status',
    'global_plus_payload',
    'global_plus_created_at',
    'global_plus_synced_at',
    'global_plus_error_message',
    'excluded_from_lot_stats',
    'excluded_from_lot_stats_at',
    'excluded_from_lot_stats_by',
    'ai_confidence',
    'ai_warnings',
    'raw_payload',
    'comment',
])]
class LotAppointment extends Model
{
    public const SOURCE_CRM_LINK = 'crm_link';

    public const STATUS_PENDING = 'pending';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_NOT_PLACED = 'not_placed';

    public const STATUS_PLACED = 'placed';

    public const STATUS_CONTACT_PROCESSED = 'contact_processed';

    public const PROCESSING_MODE_PHYSICAL = 'physical';

    public const PROCESSING_MODE_CONTACT = 'contact';

    /**
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING => 'A placer',
            self::STATUS_NEEDS_REVIEW => 'A verifier',
            self::STATUS_NOT_PLACED => 'Ne pas placer',
            self::STATUS_PLACED => 'Placé',
            self::STATUS_CONTACT_PROCESSED => 'Traité par téléphone',
        ];
    }

    public function isProcessedContact(): bool
    {
        return ! $this->appointment_id && $this->processing_mode === self::PROCESSING_MODE_CONTACT
            && $this->status === self::STATUS_CONTACT_PROCESSED && $this->contact_processed_at !== null;
    }

    public function hasGlobalPlusSlot(): bool
    {
        return $this->isProcessedContact()
            || ($this->appointment_id && $this->processing_mode === self::PROCESSING_MODE_PHYSICAL);
    }

    public function statusLabel(): string
    {
        return self::statuses()[$this->status] ?? self::statuses()[self::STATUS_PENDING];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function internalReference(): ?string
    {
        return $this->internal_reference
            ?: data_get($this->raw_payload, 'internal_reference')
            ?: data_get($this->raw_payload, 'external_reference')
            ?: ($this->source !== 'coffrac' ? $this->external_reference : null);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function contactProcessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_processed_by');
    }

    public function statsExcluder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'excluded_from_lot_stats_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(LotAppointmentDocument::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LotAppointmentActivity::class);
    }

    public function crmOperation(): BelongsTo
    {
        return $this->belongsTo(DossierOperation::class, 'dossier_operation_id');
    }

    protected function casts(): array
    {
        return [
            'dossier_operation_id' => 'integer',
            'tracking_access_enabled' => 'boolean',
            'row_number' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'duration_minutes' => 'integer',
            'contact_satisfaction' => 'boolean',
            'contact_processed_at' => 'datetime',
            'physical_satisfaction' => 'boolean',
            'physical_satisfaction_synced_at' => 'datetime',
            'unsuccessful_visits_count' => 'integer',
            'added_to_global_plus' => 'boolean',
            'global_plus_payload' => 'array',
            'global_plus_created_at' => 'datetime',
            'global_plus_synced_at' => 'datetime',
            'excluded_from_lot_stats' => 'boolean',
            'excluded_from_lot_stats_at' => 'datetime',
            'ai_confidence' => 'float',
            'ai_warnings' => 'array',
            'raw_payload' => 'array',
        ];
    }
}
