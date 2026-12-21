<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class LotClientTracking
{
    private function key(LotAppointment $row): string
    {
        // Keep different SIRENs separate even when the imported company names match.
        return hash('sha256', trim((string) $row->installer_name)."\0".trim((string) $row->installer_siren));
    }

    private function groups(Lot $lot, bool $lock = false): Collection
    {
        return $lot->appointments()->whereNotNull('installer_name')->orderBy('id')
            ->when($lock, fn ($rows) => $rows->lockForUpdate())
            ->get(['id', 'installer_name', 'installer_siren', 'tracking_client_id', 'tracking_access_enabled'])
            ->filter(fn (LotAppointment $row) => filled($row->installer_name))
            ->groupBy($this->key(...));
    }

    public function professionals(Lot $lot): Collection
    {
        return $this->groups($lot)->map(function (Collection $rows): array {
            $first = $rows->first();
            $consistent = $rows->pluck('tracking_client_id')->unique()->count() === 1;

            return ['name' => $first->installer_name, 'siren' => $first->installer_siren,
                'client' => $consistent ? $first->tracking_client_id : null,
                'enabled' => $consistent && $rows->every('tracking_access_enabled')];
        })->sortBy('name');
    }

    /** Called with the lot locked inside the assignment transaction. */
    public function save(Lot $lot, array $choices): void
    {
        if ($choices === []) {
            return;
        }
        $groups = $this->groups($lot, lock: true);
        $clients = ExternalDelegataire::query()->active()->where('kind', 'client')
            ->whereIn('id', array_filter(array_column($choices, 'client_id')))->pluck('id')->map(fn ($id) => (int) $id);
        foreach ($choices as $key => $choice) {
            $clientId = isset($choice['client_id']) ? (int) $choice['client_id'] : null;
            $enabled = (bool) ($choice['enabled'] ?? false);
            if (! $groups->has($key) || ($clientId !== null && ! $clients->containsStrict($clientId)) || ($enabled && ! $clientId)) {
                throw ValidationException::withMessages(['tracking' => 'Le suivi doit cibler un professionnel du lot et un client actif.']);
            }
            foreach ($groups[$key]->pluck('id')->chunk(500) as $ids) {
                $lot->appointments()->whereKey($ids->all())->update(['tracking_client_id' => $clientId, 'tracking_access_enabled' => $enabled]);
            }
        }
    }

    public function assignedClient(Dossier $dossier): ?ExternalDelegataire
    {
        if (! $dossier->exists || $dossier->trashed() || $dossier->client_id !== null) {
            return null;
        }

        // Inherit the tracked client without turning it into a direct portal grant.
        $rows = $this->enabledRows(LotAppointment::query())
            ->whereIn('dossier_operation_id', $dossier->operations()->select('id'))
            ->select('tracking_client_id');
        $clients = ExternalDelegataire::query()->active()->where('kind', 'client')->whereIn('id', $rows)->limit(2)->get();

        return $clients->count() === 1 ? $clients->first() : null;
    }

    public function visibleRows(Builder $rows, int $clientId): Builder
    {
        return $this->enabledRows($rows)->where('tracking_client_id', $clientId)
            ->whereHas('appointment', fn ($query) => $query->whereColumn('appointments.dossier_operation_id', 'lot_appointments.dossier_operation_id'))
            ->whereHas('crmOperation.dossier', fn ($query) => $query->whereNull('dossiers.deleted_at')->where('dossiers.source', 'lot')
                ->whereColumn('dossiers.source_reference', 'lot_appointments.id')
                ->where(fn ($query) => $query->whereNull('dossiers.client_id')->orWhere('dossiers.client_id', $clientId)));
    }

    private function enabledRows(Builder $rows): Builder
    {
        return $rows->where('tracking_access_enabled', true)
            ->whereHas('lot', fn ($query) => $query->where('client_tracking_enabled', true));
    }
}
