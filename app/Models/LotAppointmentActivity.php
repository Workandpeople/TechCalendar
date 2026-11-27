<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class LotAppointmentActivity extends Model
{
    protected $fillable = ['author_id', 'body', 'recall_at', 'dossier_activity_id'];

    protected function casts(): array
    {
        return ['recall_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
