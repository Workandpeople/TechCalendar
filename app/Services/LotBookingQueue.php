<?php

namespace App\Services;

use App\Models\Lot;
use App\Models\LotAppointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class LotBookingQueue
{
    public function eligible(Builder $lots): Builder
    {
        return $lots->where('status', '!=', Lot::STATUS_ARCHIVED)
            ->whereHas('appointments', $this->pendingRows(...));
    }

    public function pendingRows(Builder $rows): void
    {
        $rows->whereNull('appointment_id')->whereIn('status', [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW])
            ->where('excluded_from_lot_stats', false);
    }

    public function explainMissing(string $search): Collection
    {
        if ($search === '') {
            return collect();
        }

        return Lot::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(5)
            ->get(['id', 'name', 'status'])->map(fn (Lot $lot) => [
                'name' => $lot->name,
                'reason' => Lot::isArchivedStatus($lot->status) ? 'Lot archivé' : 'Aucune ligne en attente ou à vérifier, non placée et incluse dans les statistiques',
            ]);
    }
}
