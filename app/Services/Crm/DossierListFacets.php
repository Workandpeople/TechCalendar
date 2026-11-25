<?php

namespace App\Services\Crm;

use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Arr;

final class DossierListFacets
{
    public function options(User $actor, array $filters): array
    {
        $registry = app(DossierRegistry::class);
        $serviceScope = $registry->matchingQuery($actor, Arr::except($filters, ['service_id', 'service_ids']))->select('dossiers.id');
        $operations = DossierOperation::query()->whereIn('dossier_id', $serviceScope);
        if (filled($filters['status'] ?? null) && $filters['status'] !== 'unknown') {
            $operations->where(function ($query) use ($filters): void {
                DossierStatusCatalog::filter($query, $filters['status']);
                if ($filters['status'] === 'invoiced') {
                    $query->orWhereHas('billing');
                }
            });
        }
        $companies = $registry->matchingQuery($actor, Arr::except($filters, ['company_ids', 'delegataire_id']));

        return [
            'services' => Service::query()->where(fn ($query) => $query
                ->whereIn('id', $operations->select('service_id'))->orWhereIn('id', DossierServiceFilter::ids($filters)))
                ->orderBy('name')->get(['id', 'name', 'type']),
            'delegataires' => ExternalDelegataire::query()->where(fn ($query) => $query
                ->whereIn('id', (clone $companies)->select('client_id'))
                ->orWhereIn('id', (clone $companies)->select('delegataire_id'))
                ->orWhereIn('id', DossierCompanyFilter::ids($filters)))
                ->orderBy('name')->get(['id', 'name', 'kind']),
        ];
    }
}
