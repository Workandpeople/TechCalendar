<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\LotAppointment;
use Illuminate\Database\Eloquent\Builder;

final class LotDossierStatus
{
    public static function forRow(LotAppointment $row): ?array
    {
        $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;

        return $operation ? DossierStatusCatalog::describe($operation->legacy_status)
            : ($row->appointment?->status === Appointment::STATUS_PROBLEM ? DossierStatusCatalog::STATUSES['problem'] + ['key' => 'problem'] : null);
    }

    public static function filter(Builder $query, string $state): Builder
    {
        $matches = fn (Builder $operation) => DossierStatusCatalog::filter($operation, $state);

        return $query->where(fn (Builder $row) => $row->whereHas('appointment.dossierOperation', $matches)
            ->orWhere(fn (Builder $direct) => $direct->whereDoesntHave('appointment.dossierOperation')->whereHas('crmOperation', $matches))
            ->when($state === 'problem', fn (Builder $row) => $row->orWhere(fn (Builder $legacy) => $legacy
                ->whereDoesntHave('appointment.dossierOperation')->whereDoesntHave('crmOperation')
                ->whereHas('appointment', fn (Builder $appointment) => $appointment->where('status', Appointment::STATUS_PROBLEM)))));
    }
}
