<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\LotAppointment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class LotDossierStatus
{
    private const LOT_STATES = [
        LotAppointment::STATUS_PENDING => ['key' => 'pending', 'label' => 'Prise de RDV'],
        LotAppointment::STATUS_NEEDS_REVIEW => ['key' => 'lot_needs_review', 'label' => 'À vérifier'],
        LotAppointment::STATUS_NOT_PLACED => ['key' => 'lot_not_placed', 'label' => 'Ne pas placer'],
        LotAppointment::STATUS_PLACED => ['key' => 'lot_placed', 'label' => 'Placé dans le lot'],
        LotAppointment::STATUS_CONTACT_PROCESSED => ['key' => 'lot_contact_processed', 'label' => 'Traité par téléphone'],
    ];

    public static function forRow(LotAppointment $row): ?array
    {
        $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;

        return $operation ? DossierStatusCatalog::describe($operation->legacy_status)
            : ($row->appointment?->status === Appointment::STATUS_PROBLEM ? DossierStatusCatalog::STATUSES['problem'] + ['key' => 'problem'] : null);
    }

    /**
     * @param  Collection<int, LotAppointment>  $rows
     * @return array{counts: array<string, array{label: string, count: int}>, latest_awaiting_visit_at: ?CarbonInterface}
     */
    public static function summary(Collection $rows): array
    {
        $counts = [];
        $latestAwaitingVisitAt = null;
        foreach ($rows as $row) {
            $state = self::forRow($row) ?? self::LOT_STATES[$row->status]
                ?? DossierStatusCatalog::describe(null);
            $key = $state['key'];
            $counts[$key] ??= ['label' => $key === 'unknown' ? 'Statut non reconnu' : $state['label'], 'count' => 0];
            $counts[$key]['count']++;

            if ($key === 'awaiting_visit' && $row->appointment?->status === Appointment::STATUS_SCHEDULED) {
                $startsAt = $row->appointment->starts_at;
                if ($startsAt && ($latestAwaitingVisitAt === null || $startsAt->gt($latestAwaitingVisitAt))) {
                    $latestAwaitingVisitAt = $startsAt;
                }
            }
        }

        $catalog = DossierStatusCatalog::STATUSES + array_column(self::LOT_STATES, null, 'key');

        return [
            'counts' => array_replace(array_intersect_key($catalog, $counts), $counts),
            'latest_awaiting_visit_at' => $latestAwaitingVisitAt,
        ];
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
