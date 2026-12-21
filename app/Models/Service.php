<?php

namespace App\Models;

use App\Casts\CofracLabel;
use App\Support\CofracText;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['type', 'name', 'average_duration_minutes', 'booking_confirmation_template_id', 'valid_from', 'valid_until'])]
class Service extends Model
{
    protected $hidden = ['global_plus_mapping', 'booking_confirmation_template_id'];

    public const TYPE_COFFRAC = 'COFFRAC';

    public const TYPE_MAR = 'MAR';

    public const TYPE_AUDIT = 'AUDIT';

    public const TYPES = [
        self::TYPE_COFFRAC,
        self::TYPE_MAR,
        self::TYPE_AUDIT,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => CofracLabel::class,
            'average_duration_minutes' => 'integer',
            'global_plus_mapping' => 'array',
        ];
    }

    public function coversEngagement(?string $date): bool
    {
        return ! $date || ((! $this->valid_from || $this->valid_from <= $date)
            && (! $this->valid_until || $this->valid_until >= $date));
    }

    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function bookingConfirmationTemplate(): BelongsTo
    {
        return $this->belongsTo(MailTemplate::class);
    }

    public function getDisplayTypeAttribute(): string
    {
        return CofracText::normalize($this->type) ?? '';
    }

    public function scopeCatalog($query)
    {
        return $query->when(config('crm.v2_enabled'), fn ($query) => $query->whereNull('retired_at'));
    }

    public function externalAliases(): HasMany
    {
        return $this->hasMany(ExternalServiceAlias::class);
    }
}
