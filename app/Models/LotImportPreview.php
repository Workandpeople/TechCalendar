<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'uuid',
    'status',
    'progress',
    'stage',
    'name',
    'type',
    'service_id',
    'coffrac_service_alias_id',
    'sampling_percentage',
    'physical_sampling_percentage',
    'contact_sampling_percentage',
    'delegataire',
    'delegataire_id',
    'received_at',
    'comment',
    'original_filename',
    'original_file_disk',
    'original_file_path',
    'original_file_size',
    'original_file_mime',
    'synthesis',
    'total_rows',
    'normalized_rows',
    'rejected_rows',
    'ai_model',
    'payload',
    'error_message',
    'created_by',
    'confirmed_lot_id',
    'completed_at',
    'confirmed_at',
])]
class LotImportPreview extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CONFIRMED = 'confirmed';

    /**
     * Identifie une ligne de payload sans dépendre uniquement du numéro Excel,
     * qui peut être dupliqué si la normalisation IA se trompe.
     */
    public static function appointmentPayloadKey(array $appointment, int $index): string
    {
        $rowNumber = max(0, (int) ($appointment['row_number'] ?? 0));

        return sprintf('preview-row-%d-%d', $rowNumber, $index);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmedLot(): BelongsTo
    {
        return $this->belongsTo(Lot::class, 'confirmed_lot_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function coffracServiceAlias(): BelongsTo
    {
        return $this->belongsTo(ExternalServiceAlias::class, 'coffrac_service_alias_id');
    }

    protected function casts(): array
    {
        return [
            'progress' => 'integer',
            'sampling_percentage' => 'float',
            'physical_sampling_percentage' => 'float',
            'contact_sampling_percentage' => 'float',
            'original_file_size' => 'integer',
            'synthesis' => 'array',
            'total_rows' => 'integer',
            'normalized_rows' => 'integer',
            'rejected_rows' => 'integer',
            'payload' => 'array',
            'received_at' => 'date',
            'completed_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }
}
