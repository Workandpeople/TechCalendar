<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClientPortal
{
    public function __construct(private readonly ClientAccess $access, private readonly PortalDossierProcessing $processing) {}

    public function dossiers(User $actor, array $filters): array
    {
        $allowed = $this->access->categoryKeys($actor);
        abort_if(filled($filters['status'] ?? null) && ! in_array($filters['status'], $allowed, true), 403);
        $query = $this->access->dossiers($actor);
        $showClientCompanies = $actor->externalClient->kind === 'delegataire';
        $showProcessing = $this->access->allows($actor, 'process_dossiers')
            && (blank($filters['status'] ?? null) || in_array($filters['status'], ['report', 'non_compliant'], true));
        if (! $showProcessing) {
            unset($filters['processing']);
        }
        if (! $showClientCompanies) {
            unset($filters['professional']);
        } elseif (filled($filters['professional'] ?? null)) {
            PortalDossierProfessional::filter($query, $actor->external_client_id, $filters['professional']);
        }
        $companyIds = DossierCompanyFilter::ids($filters);
        if ($companyIds !== []) {
            $query->whereIn('dossiers.client_id', $companyIds);
        }
        $serviceIds = DossierServiceFilter::ids($filters);
        if ($serviceIds !== []) {
            $query->whereHas('operations', fn ($operations) => $operations->whereIn('service_id', $serviceIds));
        }
        if (filled($filters['lot'] ?? null)) {
            DossierLotReference::filter($query, $filters['lot']);
        }
        if (filled($filters['q'] ?? null)) {
            DossierSearch::apply($query, $filters['q'], DossierSearch::EXTERNAL_FIELDS);
        }
        [$categorySql, $bindings] = DossierStatusCatalog::categorySql();
        $counts = DB::query()->fromSub((clone $query)->select('dossiers.id'), 'visible_dossiers')
            ->leftJoin('dossier_operations', 'dossier_operations.dossier_id', '=', 'visible_dossiers.id')
            ->when($serviceIds !== [], fn ($query) => $query->whereIn('dossier_operations.service_id', $serviceIds))
            ->selectRaw($categorySql.' AS category, COUNT(DISTINCT visible_dossiers.id) AS aggregate', $bindings)
            ->groupBy('category')->pluck('aggregate', 'category');
        $categories = ['all' => ['label' => 'Tous mes dossiers', 'tone' => 'slate', 'count' => (clone $query)->count()]];
        foreach ($allowed as $key) {
            $categories[$key] = [...PortalCategoryAccess::catalogue()[$key], 'count' => (int) ($counts[$key] ?? 0)];
        }
        if (filled($filters['status'] ?? null)) {
            $query->where(function ($query) use ($filters, $serviceIds): void {
                $query->whereHas('operations', function ($operations) use ($filters, $serviceIds): void {
                    $operations->when($serviceIds !== [], fn ($query) => $query->whereIn('service_id', $serviceIds));
                    DossierStatusCatalog::filter($operations, $filters['status']);
                });
                if ($filters['status'] === 'unknown' && $serviceIds === []) {
                    $query->orWhereDoesntHave('operations');
                }
            });
        }

        $now = now(AppointmentDateTime::TIMEZONE)->format('Y-m-d H:i:s');
        DossierLotReference::select($query->select('dossiers.*'));
        DossierInternalReference::select($query);
        if ($showClientCompanies) {
            PortalDossierProfessional::select($query, $actor->external_client_id);
        }
        $processingCounts = [];
        if ($showProcessing) {
            $scope = (clone $query)->select('dossiers.id');
            $this->processing->select($scope, $actor);
            $totals = DB::query()->fromSub($scope, 'visible')->selectRaw('COUNT(*) AS total, COUNT(portal_processed_at) AS done')->first();
            $processingCounts = ['pending' => $totals->total - $totals->done, 'processed' => $totals->done];
            $this->processing->select($query, $actor);
            if (filled($filters['processing'] ?? null)) {
                $this->processing->filter($query, $actor, $filters['processing']);
            }
        }

        $showResults = $this->access->allows($actor, 'view_reports');
        $page = $query->when($showResults && $serviceIds !== [], fn ($query) => $query->withCount('operations'))->with([
            'operations' => fn ($operations) => $operations->with('service')
                ->when($serviceIds !== [], fn ($query) => $query->whereIn('service_id', $serviceIds)),
            'appointments' => function ($appointments) use ($now, $serviceIds): void {
                $appointments->withTrashed()->select(['appointments.id', 'appointments.starts_at', 'appointments.ends_at', 'appointments.deleted_at', 'appointments.status',
                    'dossier_operations.legacy_status as listing_operation_status'])
                    ->whereIn('appointments.status', [Appointment::STATUS_SCHEDULED, Appointment::STATUS_PROBLEM, Appointment::STATUS_CANCELLED])
                    ->whereNotNull('appointments.starts_at')
                    ->when($serviceIds !== [], fn ($query) => $query->whereIn('dossier_operations.service_id', $serviceIds))
                    ->orderByRaw('CASE WHEN appointments.deleted_at IS NULL AND appointments.status = ? THEN 0 WHEN appointments.deleted_at IS NULL THEN 1 ELSE 2 END', [Appointment::STATUS_SCHEDULED])
                    ->orderByRaw('CASE WHEN appointments.ends_at >= ? THEN 0 ELSE 1 END', [$now])
                    ->orderByRaw('CASE WHEN appointments.ends_at >= ? THEN appointments.starts_at END ASC', [$now])
                    ->orderByDesc('appointments.starts_at')->orderByDesc('appointments.id')
                    // Grouped eager limit: one appointment per dossier, only for this page.
                    ->limit(1);
            }])->when($showClientCompanies, fn ($query) => $query->with('client:id,name,company_name'))
            ->latest('id')->paginate(25)->withQueryString();

        $visible = $this->access->dossiers($actor);
        $serviceTotals = DB::table('dossier_operations')->whereIn('dossier_id', (clone $visible)->select('dossiers.id'))
            ->selectRaw('service_id, COUNT(DISTINCT dossier_id) as dossier_count')->groupBy('service_id');
        $companyTotals = $visible->selectRaw('dossiers.client_id, COUNT(*) as dossier_count')->groupBy('dossiers.client_id');

        return ['dossiers' => $page, 'processingCounts' => $processingCounts,
            'reportOutcomes' => $showResults ? app(PortalLotDetails::class)->listingOutcomes($actor, $page->getCollection()) : [],
            'filters' => $filters, 'categories' => $categories,
            'showClientCompanies' => $showClientCompanies,
            'showProcessing' => $showProcessing,
            'companies' => $showClientCompanies ? ExternalDelegataire::query()->joinSub($companyTotals, 'visible_companies', 'visible_companies.client_id', '=', 'external_delegataires.id')
                ->orderByRaw("COALESCE(NULLIF(TRIM(company_name), ''), name)")->orderBy('id')
                ->get(['id', 'name', 'company_name', 'dossier_count']) : collect(),
            'services' => Service::query()->joinSub($serviceTotals, 'visible_services', 'visible_services.service_id', '=', 'services.id')
                ->orderBy('name')->get(['services.id', 'services.name', 'dossier_count'])];
    }

    public function dossier(User $actor, Dossier $dossier): array
    {
        Gate::forUser($actor)->authorize('view', $dossier);
        $dossier->setAttribute('listing_lot', DossierLotReference::value($dossier));
        $dossier->setAttribute('listing_internal_reference', DossierInternalReference::value($dossier));
        $dossier->load('operations.service');
        $showOutcomes = $this->access->allows($actor, 'view_reports');
        $documents = $this->access->allows($actor, 'documents')
            ? $dossier->documents()->where($this->access->audienceColumn($actor), true)
                ->when(! $showOutcomes, fn ($q) => $q->where('document_type', '!=', 'report'))
                ->latest('id')->paginate(15, ['*'], 'documents_page')->fragment('client-documents') : null;
        $collected = null;
        $lotDocuments = null;
        if ($this->access->allows($actor, 'documents')) {
            $collected = $this->access->filterLegacyDocuments(DB::table('legacy_records')->where('source_table', 'dossier_document')
                ->where('dossier_id', $dossier->id), $actor)
                ->orderByDesc('source_id')->paginate(15, ['*'], 'archive_page')->withQueryString()->fragment('client-documents');
            $collected->setCollection($collected->getCollection()->filter(fn ($record) => $this->access->canReadLegacyDocument($actor,
                json_decode($record->payload, true) ?: [], isset($record->client_visible_override) ? (bool) $record->client_visible_override : null,
                isset($record->delegataire_visible_override) ? (bool) $record->delegataire_visible_override : null))
                ->map(function ($record) use ($dossier, $showOutcomes): array {
                    $document = app(CollectedDossierDocuments::class)->describe($record, showOutcomes: $showOutcomes);
                    $document['url'] = $document['url'] ? route('client.dossiers.archive', [$dossier, $record->source_id]) : null;
                    try {
                        $document['display_date'] = filled($document['created_at']) ? Carbon::parse($document['created_at'])->format('d/m/Y') : null;
                    } catch (\Throwable) {
                        $document['display_date'] = null;
                    }

                    return $document;
                }));
            $lotDocuments = app(DossierLinkedDocuments::class)->query($actor, $dossier)
                ->latest('id')->paginate(15, ['*'], 'lot_documents_page')->withQueryString()->fragment('client-documents');
        }

        return [
            'dossier' => $dossier, 'documents' => $documents, 'collected' => $collected, 'lotDocuments' => $lotDocuments,
            'reportOutcomes' => app(PortalLotDetails::class)->listingOutcomes($actor, collect([$dossier])),
            'canDownloadReports' => $this->access->allows($actor, 'download_reports'),
            'canEditDossier' => $this->access->allows($actor, 'edit_dossiers'),
            'removableDocumentIds' => $documents?->isNotEmpty()
                ? $this->access->removableDocuments($actor, $dossier)->whereKey($documents->getCollection()->modelKeys())->pluck('id')->all() : [],
            'nextAppointment' => $dossier->appointments()->where('appointments.status', Appointment::STATUS_SCHEDULED)
                ->where('ends_at', '>=', now())->orderBy('starts_at')->first(),
            'appointments' => $dossier->appointments()->orderByDesc('starts_at')->paginate(10, ['appointments.*'], 'rdv_page')->fragment('client-appointments'),
            'comments' => $this->access->allows($actor, 'comments')
                ? $this->access->comments($actor, $dossier)->latest('created_at')->latest('id')->paginate(15, ['*'], 'comments_page')->fragment('client-comments') : null,
        ];
    }

    public function correct(User $actor, Dossier $dossier, array $data): void
    {
        DB::transaction(function () use ($actor, $dossier, $data): void {
            $locked = Dossier::query()->lockForUpdate()->findOrFail($dossier->id);
            abort_unless($this->access->allows($actor, 'edit_dossiers') && $this->access->viewDossier($actor, $locked), 403);
            if ($locked->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'Ce dossier a changé. Vérifiez les informations actualisées avant de recommencer.']);
            }
            $locked->fill(array_intersect_key($data, array_flip(['company_name', 'first_name', 'last_name', 'legacy_reference'])));
            $changed = array_keys($locked->getDirty());
            if ($changed === []) {
                return;
            }
            $locked->version++;
            $locked->save();
            $locked->activities()->create([
                'author_id' => $actor->id, 'kind' => 'updated', 'changed_fields' => $changed,
                'body' => 'Informations du dossier corrigées depuis l’espace délégataire.',
            ]);
        }, 3);
    }

    public function lot(User $actor, int $id, ?string $professional = null): array
    {
        $lot = $this->access->lots($actor)->findOrFail($id);
        $rows = $this->access->lotRows($lot->appointments()->getQuery(), $actor);
        $allStats = app(PortalLotOverview::class)->statistics($actor, collect([$lot]));
        $restricted = ! isset($allStats[$lot->id]);
        $stats = $allStats[$lot->id] ?? ['physical' => null, 'contact' => null];

        $showProfessional = $actor->externalClient->kind === 'delegataire';
        $professional = $showProfessional ? trim((string) $professional) : '';
        if ($professional !== '') {
            PortalDossierProfessional::filterLotRows($rows, $professional);
        }

        $showUploads = $this->access->allows($actor, ClientAccess::DELEGATAIRE_UPLOAD);
        $showDetails = $showProfessional || $this->access->allows($actor, 'view_reports');
        $page = $rows->when($showDetails || $showUploads, fn ($query) => $query->with([
            'crmOperation:id,dossier_id,legacy_status,inspected_on,report_document_id,control_outcome',
            'appointment:id,dossier_operation_id,starts_at,status,external_source',
            'appointment.dossierOperation:id,dossier_id,legacy_status,inspected_on,report_document_id,control_outcome',
        ]))->orderBy('row_number')->orderBy('id')->paginate(25, [
            'id', 'customer_name', 'company_name', 'site_name', 'address', 'postal_code', 'city',
            'status', 'processing_mode', 'physical_satisfaction', 'contact_satisfaction',
            ...($showProfessional ? ['installer_name'] : []),
            ...($showDetails || $showUploads ? ['appointment_id', 'dossier_operation_id'] : []),
        ])->withQueryString();

        $requests = app(PortalLotAppointmentRequests::class);
        $canRequest = $requests->canRequest($actor, $lot);
        $requestHistory = $showProfessional && $actor->portal_parent_id === null
            ? $requests->forLot($actor, $lot)->latest('id')->limit(10)->get() : collect();
        $openCancellations = $canRequest ? $requests->forLot($actor, $lot)->where('kind', 'cancellation')->whereNull('reviewed_at')
            ->whereIn('appointment_id', $page->getCollection()->pluck('appointment_id')->filter())
            ->get(['appointment_id', 'requested_starts_at'])
            ->mapWithKeys(fn ($item) => [$item->appointment_id.':'.$item->requested_starts_at?->toIso8601String() => true])->all() : [];

        return ['lot' => $lot, 'stats' => $stats, 'restricted' => $restricted, 'showProfessional' => $showProfessional,
            'professional' => $professional, 'rows' => $page, 'showUploads' => $showUploads,
            'uploadDossiers' => $showUploads ? $this->uploadDossiers($actor, $page->getCollection()) : [],
            'lotDetails' => $showDetails ? app(PortalLotDetails::class)->forRows($actor, $page->getCollection()) : [],
            'canRequest' => $canRequest, 'requestHistory' => $requestHistory, 'openCancellations' => $openCancellations];
    }

    private function uploadDossiers(User $actor, Collection $rows): array
    {
        $dossiers = $rows->mapWithKeys(function (LotAppointment $row): array {
            $placed = $row->appointment?->dossierOperation?->dossier_id;
            $prepared = $row->crmOperation?->dossier_id;

            return [$row->id => $placed && $prepared && $placed !== $prepared ? null : ($placed ?? $prepared)];
        })->filter();
        if ($dossiers->isEmpty()) {
            return [];
        }

        $allowed = $this->access->dossiers($actor)->whereKey($dossiers->unique()->values()->all())->pluck('id')->flip();

        return $dossiers->filter(fn ($id) => $allowed->has($id))->all();
    }
}
