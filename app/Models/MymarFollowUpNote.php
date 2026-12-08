<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MymarFollowUpNote extends Model
{
    protected $fillable = ['source_dossier_id', 'author_id', 'body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
