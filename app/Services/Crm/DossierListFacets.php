<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class DossierListFacets
{
    /** Only requested on opening the advanced filters. Group before returning rows to PHP. */
    public function advanced(User $actor, array $filters): array
    {
        $scope = app(DossierRegistry::class)->matchingQuery($actor, Arr::except($filters, ['department', 'section', 'planning', 'billing']))
            ->selectRaw('SUBSTR(postal_code, 1, 3) AS prefix, billing_review_required')
            ->withExists([
                'operations as sav' => DossierSections::sav(...),
                'operations as legacy_billed' => fn ($q) => $q->whereIn('legacy_status', DossierStatusCatalog::STATUSES['invoiced']['values']),
                'billings as billed', 'appointments as linked',
                'appointments as upcoming' => fn ($q) => $q->where('status', Appointment::STATUS_SCHEDULED)->where('ends_at', '>', now()),
                'appointments as problem' => fn ($q) => $q->where('status', Appointment::STATUS_PROBLEM),
            ]);
        $columns = ['prefix', 'billing_review_required', 'sav', 'legacy_billed', 'billed', 'linked', 'upcoming', 'problem'];
        $groups = DB::query()->fromSub($scope, 'flags')->select($columns)->selectRaw('COUNT(*) AS amount')->groupBy(...$columns)->get();
        $counts = [];
        if (($filters['billing'] ?? '') === 'partial') {
            $filters['billing'] = 'invoiced';
        }
        foreach ($groups as $row) {
            $prefix = (string) $row->prefix;
            $area = substr($prefix, 0, 2);
            $overseas = in_array($area, ['97', '98'], true);
            $departments = [$area];
            if ($overseas && strlen($prefix) === 3) {
                $departments[] = $prefix;
            } elseif ($area === '20') {
                $departments[] = $prefix < '202' ? '2A' : '2B';
            }
            GroupedFilterCounts::accumulate($counts, [
                'department' => array_filter($departments),
                'section' => array_keys(array_filter(['sav' => $row->sav, 'corse' => $area === '20', 'domtom' => $overseas])),
                'planning' => array_keys(array_filter(['unlinked' => ! $row->linked, 'upcoming' => $row->upcoming, 'problem' => $row->problem])),
                'billing' => [$row->billing_review_required ? 'review' : (($row->billed || $row->legacy_billed) ? 'invoiced' : 'unbilled')],
            ], $filters, $row->amount);
        }

        return $counts;
    }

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

        $serviceTotals = $operations->selectRaw('service_id, COUNT(DISTINCT dossier_id) as dossier_count')
            ->groupBy('service_id')->pluck('dossier_count', 'service_id')->all();
        $companyTotals = [];
        foreach ($companies->toBase()->selectRaw('client_id, delegataire_id, COUNT(*) as amount')
            ->groupBy('client_id', 'delegataire_id')->get() as $pair) {
            foreach (array_unique(array_filter([$pair->client_id, $pair->delegataire_id])) as $id) {
                $companyTotals[$id] = ($companyTotals[$id] ?? 0) + $pair->amount;
            }
        }

        return [
            'planningCounts' => ($filters['status'] ?? '') === 'visited'
                ? $registry->matchingQuery($actor, Arr::except($filters, ['planning_user_ids']))->whereNotNull('planning_user_id')
                    ->whereHas('planningUser', fn ($user) => $user->internal()->where('role', 0)->whereNull('deleted_at'))
                    ->selectRaw('planning_user_id, COUNT(*) AS amount')->groupBy('planning_user_id')->pluck('amount', 'planning_user_id')->all()
                : [],
            'services' => Service::query()->whereIntegerInRaw('id', array_merge(array_keys($serviceTotals), DossierServiceFilter::ids($filters)))
                ->orderBy('name')->get(['id', 'name', 'type'])
                ->each(fn ($service) => $service->setAttribute('dossier_count', (int) ($serviceTotals[$service->id] ?? 0))),
            'delegataires' => ExternalDelegataire::query()->whereIntegerInRaw('id', array_merge(array_keys($companyTotals), DossierCompanyFilter::ids($filters)))
                ->orderBy('name')->get(['id', 'name', 'kind'])
                ->each(fn ($company) => $company->setAttribute('dossier_count', (int) ($companyTotals[$company->id] ?? 0))),
        ];
    }
}
