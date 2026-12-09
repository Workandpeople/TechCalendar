<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LotAppointmentRequest extends Model
{
    public const KINDS = ['cancellation' => 'Annulation de RDV', 'extra' => 'RDV supplémentaire'];

    protected $fillable = ['lot_id', 'delegataire_id', 'requested_by', 'appointment_id', 'requested_starts_at',
        'kind', 'reason', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['requested_starts_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function delegataire(): BelongsTo
    {
        return $this->belongsTo(ExternalDelegataire::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
