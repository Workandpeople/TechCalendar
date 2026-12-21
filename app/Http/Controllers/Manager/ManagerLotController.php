<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Jobs\PushLotAppointmentDocumentToCoffracJob;
use App\Jobs\SyncLotAppointmentDocumentsToGlobalPlusJob;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\ExternalServiceAlias;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotAppointmentDocument;
use App\Models\LotImportPreview;
use App\Models\Service;
use App\Services\CoffracAppointmentService;
use App\Services\Crm\ContentAudience;
use App\Services\Crm\DossierStatusCatalog;
use App\Services\Crm\LotClientAssignment;
use App\Services\Crm\LotClientTracking;
use App\Services\Crm\LotDossiers;
use App\Services\Crm\LotDossierStatus;
use App\Services\Crm\LotListFilters;
use App\Services\Crm\LotServiceReplacement;
use App\Services\Crm\PostVisitWorkflow;
use App\Services\DocumentUpload;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusAppointmentService;
use App\Services\LotAppointmentUpdateService;
use App\Services\LotAutoCompletionCalculator;
use App\Services\LotDeletion;
use App\Services\LotExcelImportService;
use App\Services\LotImportConfirmationService;
use App\Services\LotImportLocation;
use App\Services\LotImportPreviewRowUpdateService;
use App\Services\LotImportPreviewService;
use App\Services\LotStatusService;
use App\Services\LotSynthesis;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class ManagerLotController extends Controller
{
    public function index(Request $request, LotAutoCompletionCalculator $autoCompletion): View
    {
        abort_unless($this->canAccess($request), 403);

        $v2Enabled = config('crm.v2_enabled');
        if ($v2Enabled && $request->query('view') === 'dossiers') {
            return $this->flatDossiers($request);
        }

        $currentView = $v2Enabled && $request->query('view') === 'list' ? 'list' : 'cards';
        $filters = $this->validatedFilters($request);
        $query = $this->lotQuery($filters)->latest()->latest('id');
        $facets = app(LotListFilters::class)->apply($query, $filters);
        $lots = $query->paginate($currentView === 'list' ? 20 : 9)->withQueryString();

        $lots->setCollection(
            $lots
                ->getCollection()
                ->map(fn (Lot $lot): array => [
                    ...$this->serializeLot($lot, $autoCompletion, collect()),
                    'dossier_summary' => $v2Enabled ? LotDossierStatus::summary($lot->appointments) : null,
                ])
        );
        $services = $this->lotServicesForForms();

        return view('manager.lots.index', [
            'lots' => $lots,
            'currentView' => $currentView,
            'lotTypes' => Lot::types(),
            'lotStatuses' => Lot::statuses(),
            'facets' => $facets,
            'filters' => [
                ...$filters,
                'q' => $filters['q'] ?? '',
                'type' => $filters['type'] ?? '',
                'status' => $filters['status'] ?? '',
            ],
            'stats' => [
                'status_widgets' => $this->lotStatusWidgets($facets['counts']['status'] ?? []),
            ],
            'activeImportPreview' => $this->activeImportPreview($request),
            'canForceDeleteStartedLots' => $this->canForceDeleteStartedLots($request),
            'mapboxToken' => config('services.mapbox.token'),
            'services' => $services,
            'serviceAliasOptions' => $this->lotServiceAliasOptions($services),
            'importDelegataires' => ExternalDelegataire::query()->assignable()->active()->where('kind', 'delegataire')
                ->orderBy('name')->get(['id', 'name', 'email']),
            'delegataires' => ExternalDelegataire::query()
                ->assignable()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'company_name', 'email']),
        ]);
    }

    public function template(Request $request, \App\Services\Crm\DossierSpreadsheet $spreadsheet): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($this->canAccess($request), 403);

        return $spreadsheet->lotTemplate();
    }

    private function flatDossiers(Request $request): View
    {
        $filters = $this->validatedFilters($request) + $request->validate([
            'lot_id' => ['nullable', 'integer'],
            'service_id' => ['nullable', 'integer'],
            'dossier_status' => ['nullable', Rule::in(array_keys(DossierStatusCatalog::manualStates()))],
        ]);
        if (! empty($filters['service_id']) && empty($filters['sheets'])) {
            $filters['sheets'] = [$filters['service_id']];
        }
        $rows = LotAppointment::query()->with(['lot:id,name,service_id', 'lot.service', 'service', 'appointment.dossierOperation', 'crmOperation.dossier:id,address,postal_code,city,inspection_geocode,deleted_at'])
            ->when($filters['q'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $this->applySearchFilter($query, $search))
                ->orWhereHas('lot', fn (Builder $lot) => $lot->where('name', 'like', '%'.$search.'%')
                    ->orWhere('delegataire', 'like', '%'.$search.'%'))
                ->orWhereHas('service', fn ($service) => $service->where('name', 'like', '%'.$search.'%'))));
        $facets = app(LotListFilters::class)->apply($rows, $filters, true);
        $rows = $rows->latest('id')->paginate(30)->withQueryString();

        return view('manager.lots.dossiers', ['rows' => $rows, 'filters' => $filters,
            'facets' => $facets, 'lotStatuses' => Lot::statuses(),
            'statuses' => DossierStatusCatalog::manualStates()]);
    }

    public function show(Request $request, Lot $lot, LotAutoCompletionCalculator $autoCompletion): View
    {
        abort_unless($this->canAccess($request), 403);

        $appointmentFilters = $this->validatedLotAppointmentFilters($request);
        $lot->load([
            'creator:id,first_name,last_name',
            'service:id,type,name,average_duration_minutes',
            'service.externalAliases:id,service_id,source,external_name',
            'coffracServiceAlias:id,service_id,source,external_name',
            'appointments' => fn ($query) => $query
                ->with($this->lotAppointmentRelations())
                ->orderByRaw('CASE WHEN `row_number` IS NULL THEN 1 ELSE 0 END')
                ->orderBy('row_number')
                ->orderBy('customer_name'),
        ]);

        $appointments = $this->lotAppointmentQuery($lot, $appointmentFilters)
            ->paginate((int) ($appointmentFilters['per_page'] ?? 25), ['*'], 'appointments_page')
            ->withQueryString();

        $focusedRow = $request->integer('focus_row') > 0
            ? $lot->appointments->firstWhere('id', $request->integer('focus_row')) : null;
        $appointments->setCollection(
            $appointments
                ->getCollection()
                ->map(fn (LotAppointment $appointment): array => $this->serializeLotAppointment($appointment, $lot))
        );
        $services = $this->lotServicesForForms();

        $countRows = $lot->appointments;
        if (filled($appointmentFilters['appointment_q'] ?? null)) {
            $ids = $this->lotAppointmentQuery($lot, ['appointment_q' => $appointmentFilters['appointment_q']])
                ->reorder()->pluck('id')->flip();
            $countRows = $countRows->filter(fn ($row) => $ids->has($row->id));
        }

        return view('manager.lots.show', [
            'appointmentCounts' => app(LotListFilters::class)->detailCounts($countRows, $appointmentFilters),
            'focusedAppointment' => $focusedRow ? $this->serializeLotAppointment($focusedRow, $lot) : null,
            'lot' => $this->serializeLot($lot, $autoCompletion, $appointments->getCollection()),
            'appointments' => $appointments,
            'appointmentFilters' => [
                'appointment_q' => $appointmentFilters['appointment_q'] ?? '',
                'appointment_status' => $appointmentFilters['appointment_status'] ?? '',
                'appointment_dossier_status' => $appointmentFilters['appointment_dossier_status'] ?? '',
                'appointment_processing' => $appointmentFilters['appointment_processing'] ?? '',
                'appointment_satisfaction' => $appointmentFilters['appointment_satisfaction'] ?? '',
                'appointment_global_plus' => $appointmentFilters['appointment_global_plus'] ?? '',
                'per_page' => (int) ($appointmentFilters['per_page'] ?? 25),
            ],
            'lotAppointmentStatuses' => LotAppointment::statuses(),
            'lotDossierStatuses' => DossierStatusCatalog::manualStates(),
            'lotAppointmentProcessingFilters' => $this->lotAppointmentProcessingFilters(),
            'lotAppointmentSatisfactionFilters' => $this->lotAppointmentSatisfactionFilters(),
            'lotAppointmentGlobalPlusFilters' => $this->lotAppointmentGlobalPlusFilters(),
            'lotAppointmentPerPageOptions' => $this->lotAppointmentPerPageOptions(),
            'lotTypes' => Lot::types(),
            'lotStatuses' => Lot::statuses(),
            'trackingProfessionals' => config('crm.v2_enabled') ? app(LotClientTracking::class)->professionals($lot) : collect(),
            'trackingClients' => config('crm.v2_enabled') ? ExternalDelegataire::query()->active()->where('kind', 'client')->orderBy('name')->get(['id', 'name', 'company_name']) : collect(),
            'mapboxToken' => config('services.mapbox.token'),
            'services' => $services,
            'serviceAliasOptions' => $this->lotServiceAliasOptions($services),
            'delegataires' => ExternalDelegataire::query()
                ->assignable()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'company_name', 'email']),
        ]);
    }

    public function store(Request $request, LotExcelImportService $importer): RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'name' => ['nullable', 'string', 'max:190'],
            'delegataire_id' => [
                Rule::requiredIf(config('crm.v2_enabled')),
                'nullable',
                'integer',
                Rule::exists('external_delegataires', 'id')->where(fn ($query) => $query
                    ->when(! config('crm.v2_enabled'), fn ($query) => $query->where('source', CoffracAppointmentService::SOURCE))
                    ->where('kind', 'delegataire')
                    ->where('is_active', true)),
            ],
            'delegataire' => [Rule::excludeIf(config('crm.v2_enabled')), 'nullable', 'string', 'max:190', 'required_without:delegataire_id'],
            'received_at' => ['required', 'date'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in(array_keys(Lot::types()))],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')],
            'coffrac_service_alias_id' => [
                'nullable',
                'integer',
                Rule::exists('external_service_aliases', 'id')->where(fn ($query) => $query
                    ->where('source', CoffracAppointmentService::SOURCE)),
            ],
            'sampling_percentage' => [
                Rule::requiredIf(fn (): bool => Lot::requiresSamplingPercentageFor($request->input('type'))),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'physical_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'contact_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx,csv,txt'],
        ]);
        $delegataireName = $this->delegataireNameFromPayload($payload);
        $samplingPayload = $this->normalizedSamplingPayload($payload);
        $coffracServiceAliasId = $this->coffracAliasIdForService((int) $payload['service_id'], $payload['coffrac_service_alias_id'] ?? null);

        try {
            $lot = $importer->import(
                file: $payload['file'],
                userId: (int) $request->user()->id,
                requestedLotName: $payload['name'] ?? null,
                lotType: $payload['type'],
                samplingPercentage: $samplingPayload['sampling_percentage'],
                source: null,
                delegataire: $delegataireName,
                physicalSamplingPercentage: $samplingPayload['physical_sampling_percentage'],
                contactSamplingPercentage: $samplingPayload['contact_sampling_percentage'],
                serviceId: (int) $payload['service_id'],
                coffracServiceAliasId: $coffracServiceAliasId,
                receivedAt: $payload['received_at'] ?? null,
                comment: $payload['comment'] ?? null,
                delegataireId: isset($payload['delegataire_id']) ? (int) $payload['delegataire_id'] : null,
            );
        } catch (Throwable $exception) {
            return back()
                ->withInput($request->except('file'))
                ->withErrors(['file' => $exception->getMessage()]);
        }

        return redirect()
            ->route('manager.lots')
            ->with('status', sprintf('Lot "%s" importé : %d RDV créé(s), %d ligne(s) rejetée(s).', $lot->name, $lot->imported_rows, $lot->rejected_rows));
    }

    public function previewService(Request $request, Lot $lot, LotServiceReplacement $replacement): JsonResponse
    {
        abort_unless(config('crm.v2_enabled') && $this->canAccess($request), 403);
        $data = $request->validate([
            'source_service_id' => ['required', 'integer', 'min:0'],
            'service_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json($replacement->preview($request->user(), $lot, (int) $data['source_service_id'], (int) $data['service_id']))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, Lot $lot): RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $this->validatedLotPayload($request, $lot);
        $samplingPayload = $this->normalizedSamplingPayload($payload);
        $coffracServiceAliasId = $this->coffracAliasIdForService((int) $payload['service_id'], $payload['coffrac_service_alias_id'] ?? null);
        $currentStatus = Lot::normalizedStatus($lot->status);

        $replacement = app(LotClientAssignment::class)->update($request->user(), $lot, [
            'name' => trim((string) $payload['name']),
            'type' => $payload['type'],
            'sampling_percentage' => $samplingPayload['sampling_percentage'],
            'physical_sampling_percentage' => $samplingPayload['physical_sampling_percentage'],
            'contact_sampling_percentage' => $samplingPayload['contact_sampling_percentage'],
            'delegataire' => array_key_exists('delegataire_id', $payload) || array_key_exists('delegataire', $payload)
                ? ($this->delegataireNameFromPayload($payload) ?: null) : $lot->delegataire,
            'delegataire_id' => array_key_exists('delegataire_id', $payload) ? $payload['delegataire_id'] : $lot->delegataire_id,
            'received_at' => $payload['received_at'] ?? null,
            'comment' => filled($payload['comment'] ?? null) ? trim((string) $payload['comment']) : null,
            'service_id' => (int) $payload['service_id'],
            'coffrac_service_alias_id' => $coffracServiceAliasId,
            ...array_intersect_key($payload, ['client_tracking_enabled' => true, 'expected_delivery_on' => true]),
        ], $payload['tracking'] ?? [], isset($payload['source_service_id']) ? (int) $payload['source_service_id'] : null,
            $payload['service_confirmation'] ?? null);

        if (! config('crm.v2_enabled')) {
            $this->syncOpenLotAppointmentsService($lot, (int) $payload['service_id']);
        } elseif (! $replacement) {
            app(LotDossiers::class)->syncLot($lot);
        }

        if ($currentStatus === Lot::STATUS_TO_INVOICE && (bool) ($payload['archive_lot'] ?? false)) {
            $lot->update(['status' => Lot::STATUS_ARCHIVED]);
        } else {
            $this->refreshLotStatus($lot->fresh('appointments'));
        }

        $message = sprintf('Lot "%s" mis à jour.', $lot->name);
        if ($replacement) {
            $message .= sprintf(' Fiches modifiées : %d. Lignes inchangées : %d.', $replacement['changed'], $replacement['unchanged']);
        }

        return back()->with('status', $message);
    }

    public function updateAppointmentTargets(Request $request, Lot $lot): RedirectResponse|JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'physical_appointment_target_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'contact_appointment_target_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $lot->fill([
            'physical_appointment_target_count' => $lot->supportsPhysicalProcessing()
                ? $this->nullableIntegerPayloadValue($payload, 'physical_appointment_target_count')
                : null,
            'contact_appointment_target_count' => $lot->supportsContactProcessing()
                ? $this->nullableIntegerPayloadValue($payload, 'contact_appointment_target_count')
                : null,
        ])->save();

        $this->refreshLotStatus($lot->fresh('appointments'));

        $message = sprintf('Objectifs de RDV du lot "%s" mis à jour.', $lot->name);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nullableIntegerPayloadValue(array $payload, string $key): ?int
    {
        if (! array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        return (int) $payload[$key];
    }

    public function destroy(Request $request, Lot $lot, LotDeletion $deletion): RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        $deleted = $deletion->delete($request->user(), $lot);
        app(LotSynthesis::class)->delete($deleted->synthesis);
        if (filled($deleted->original_file_disk) && filled($deleted->original_file_path)) {
            Storage::disk($deleted->original_file_disk)->delete($deleted->original_file_path);
        }

        return redirect()
            ->route('manager.lots')
            ->with('status', sprintf('Lot "%s" supprimé.', $deleted->name));
    }

    public function startImport(Request $request, LotImportPreviewService $imports): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'name' => ['nullable', 'string', 'max:190'],
            'delegataire_id' => [
                Rule::requiredIf(config('crm.v2_enabled')),
                'nullable',
                'integer',
                Rule::exists('external_delegataires', 'id')->where(fn ($query) => $query
                    ->when(! config('crm.v2_enabled'), fn ($query) => $query->where('source', CoffracAppointmentService::SOURCE))
                    ->where('kind', 'delegataire')
                    ->where('is_active', true)),
            ],
            'delegataire' => [Rule::excludeIf(config('crm.v2_enabled')), 'nullable', 'string', 'max:190', 'required_without:delegataire_id'],
            'received_at' => ['required', 'date'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in(array_keys(Lot::types()))],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')],
            'coffrac_service_alias_id' => [
                'nullable',
                'integer',
                Rule::exists('external_service_aliases', 'id')->where(fn ($query) => $query
                    ->where('source', CoffracAppointmentService::SOURCE)),
            ],
            'sampling_percentage' => [
                Rule::requiredIf(fn (): bool => Lot::requiresSamplingPercentageFor($request->input('type'))),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'physical_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'contact_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx,csv,txt'],
            'synthesis' => [Rule::excludeIf(! config('crm.v2_enabled')), 'nullable', ...LotSynthesis::RULES],
        ]);
        $delegataireName = $this->delegataireNameFromPayload($payload);
        $samplingPayload = $this->normalizedSamplingPayload($payload);
        $coffracServiceAliasId = $this->coffracAliasIdForService((int) $payload['service_id'], $payload['coffrac_service_alias_id'] ?? null);

        $preview = $imports->createFromUpload(
            file: $payload['file'],
            userId: (int) $request->user()->id,
            lotType: $payload['type'],
            serviceId: (int) $payload['service_id'],
            samplingPercentage: $samplingPayload['sampling_percentage'],
            physicalSamplingPercentage: $samplingPayload['physical_sampling_percentage'],
            contactSamplingPercentage: $samplingPayload['contact_sampling_percentage'],
            coffracServiceAliasId: $coffracServiceAliasId,
            requestedLotName: $payload['name'] ?? null,
            delegataire: $delegataireName,
            receivedAt: $payload['received_at'] ?? null,
            comment: $payload['comment'] ?? null,
            delegataireId: isset($payload['delegataire_id']) ? (int) $payload['delegataire_id'] : null,
            synthesis: $payload['synthesis'] ?? null,
        );

        return response()->json([
            'uuid' => $preview->uuid,
            'status' => $preview->status,
            'progress' => $preview->progress,
            'stage' => $preview->stage,
            'status_url' => route('manager.lots.imports.show', $preview),
            'confirm_url' => route('manager.lots.imports.confirm', $preview),
            'retry_url' => route('manager.lots.imports.retry', $preview),
        ], 202);
    }

    public function importStatus(Request $request, LotImportPreview $preview): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        return response()->json($this->serializePreview($preview->refresh()));
    }

    public function retryImport(
        Request $request,
        LotImportPreview $preview,
        LotImportPreviewService $imports,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $preview = $imports->retry($preview);

        return response()->json($this->serializePreview($preview), 202);
    }

    public function confirmImport(
        Request $request,
        LotImportPreview $preview,
        LotImportConfirmationService $confirmation,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'selected_rows' => ['nullable', 'array'],
            'selected_rows.*' => ['required', 'integer', 'min:1'],
            'selected_keys' => ['nullable', 'array'],
            'selected_keys.*' => ['required', 'string', 'max:80'],
        ]);

        if (empty($payload['selected_rows'] ?? []) && empty($payload['selected_keys'] ?? [])) {
            return response()->json([
                'message' => 'Sélectionne au moins une ligne à importer.',
            ], 422);
        }

        try {
            $lot = $confirmation->confirm(
                $preview,
                $payload['selected_rows'] ?? [],
                $payload['selected_keys'] ?? [],
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => sprintf('Lot "%s" créé avec %d RDV.', $lot->name, $lot->appointments()->count()),
            'redirect_url' => route('manager.lots.show', $lot),
            'lot_id' => $lot->id,
        ]);
    }

    public function updateImportRow(
        Request $request,
        LotImportPreview $preview,
        int $rowNumber,
        LotImportPreviewRowUpdateService $rowUpdater,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:190'],
            'company_name' => ['nullable', 'string', 'max:190'],
            'site_name' => ['nullable', 'string', 'max:190'],
            'installer_name' => ['nullable', 'string', 'max:190'],
            'customer_first_name' => ['nullable', 'string', 'max:120'],
            'customer_last_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'installer_siren' => ['nullable', 'string', 'regex:/^\d{9}$/'],
            'internal_reference' => ['nullable', 'string', 'max:255'],
            'beneficiary_address' => ['nullable', 'string', 'max:500'],
            'beneficiary_postal_code' => ['nullable', 'string', 'max:20'],
            'beneficiary_city' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:120'],
            'department_code' => ['nullable', 'string', 'max:3'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'unsuccessful_visits_count' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'force_geocode' => ['nullable', 'boolean'],
            'geocoding_mode' => ['sometimes', 'required', Rule::in(['address', 'city', 'unverified'])],
        ]);

        try {
            $preview = $rowUpdater->update($preview, $rowNumber, $payload, (int) $request->user()->id);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json($this->serializePreview($preview));
    }

    public function download(Request $request, Lot $lot)
    {
        abort_unless($this->canAccess($request), 403);
        abort_unless(filled($lot->original_file_disk) && filled($lot->original_file_path), 404);

        $disk = Storage::disk((string) $lot->original_file_disk);
        abort_unless($disk->exists((string) $lot->original_file_path), 404);

        return $disk->download(
            (string) $lot->original_file_path,
            $lot->original_filename ?: sprintf('lot-%d.xlsx', $lot->id),
        );
    }

    public function documents(Request $request, Lot $lot): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $query = $lot->appointments()
            ->with($this->lotAppointmentRelations())
            ->when(filled($payload['q'] ?? null), fn ($query) => $this->applySearchFilter($query, (string) $payload['q']))
            ->orderByRaw('CASE WHEN `row_number` IS NULL THEN 1 ELSE 0 END')
            ->orderBy('row_number')
            ->orderBy('customer_name');

        return response()->json([
            'appointments' => $query
                ->get()
                ->map(fn (LotAppointment $appointment): array => $this->serializeLotAppointment($appointment, $lot))
                ->values(),
        ]);
    }

    public function storeAppointmentDocument(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'document' => [
                'bail',
                'required',
                'file',
                DocumentUpload::SIZE_RULE,
                'mimes:jpg,jpeg,png,webp,heic,heif,pdf,doc,docx,xls,xlsx,csv,txt',
            ],
            'name' => ['nullable', 'string', 'max:255'],
            'is_private' => ['nullable', 'boolean'],
            'audience' => [Rule::excludeIf(! config('crm.v2_enabled')), ...ContentAudience::rules()['audience']],
        ], [
            'document.required' => 'Ajoute un fichier avant de valider.',
            'document.file' => 'Le document envoyé est invalide.',
            'document.max' => DocumentUpload::TOO_LARGE,
            'document.mimes' => 'Format non accepté. Utilise une image, un PDF, un document Office, CSV ou TXT.',
            'name.max' => 'Le nom du document est trop long.',
            'is_private.boolean' => 'Le choix privé/public du document est invalide.',
        ]);

        $file = $payload['document'];
        $originalName = $file->getClientOriginalName() ?: 'document';
        $extension = $file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin';
        $storedName = Str::uuid()->toString().'.'.Str::lower($extension);
        $path = Storage::disk('local')->putFileAs(
            'lot-appointment-documents/'.$lotAppointment->id,
            $file,
            $storedName,
        );

        if ($path === false) {
            throw ValidationException::withMessages([
                'document' => 'Impossible de stocker le document. Réessaie dans quelques instants.',
            ]);
        }

        $audience = isset($payload['audience']) ? ContentAudience::flags($payload['audience']) : null;

        $document = LotAppointmentDocument::query()->create([
            'lot_appointment_id' => $lotAppointment->id,
            'appointment_id' => $lotAppointment->appointment_id,
            'uploaded_by' => $request->user()?->id,
            'name' => trim((string) ($payload['name'] ?? '')) ?: pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName,
            'original_name' => $originalName,
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
            'is_private' => $audience ? ! $audience['client_visible'] : (bool) ($payload['is_private'] ?? false),
            ...($audience ?? []),
            'status' => LotAppointmentDocument::STATUS_PENDING,
        ]);

        $queuedTargets = $this->queueLotAppointmentDocumentUploadIfPossible($document);

        // Only the last file of a batch needs the full dossier and its whole document history.
        if ($request->boolean('batch_intermediate')) {
            return response()->json([
                'lot_appointment_id' => $lotAppointment->id,
                'document' => $this->serializeLotAppointmentDocument($document->fresh('uploader')),
            ], 201);
        }

        $lotAppointment = $lotAppointment->fresh(['lot', ...$this->lotAppointmentRelations()]);

        return response()->json([
            'message' => $this->documentUploadMessage($queuedTargets),
            'document' => $this->serializeLotAppointmentDocument($document->fresh('uploader')),
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ], 201);
    }

    public function updateAppointmentDocument(Request $request, LotAppointmentDocument $document): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        if (in_array($document->status, [LotAppointmentDocument::STATUS_QUEUED, LotAppointmentDocument::STATUS_UPLOADED], true)) {
            throw ValidationException::withMessages([
                'name' => 'Ce document est déjà en cours d’envoi ou envoyé à Cofrac, son nom local ne peut plus être modifié.',
            ]);
        }

        $payload = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_private' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Le nom du document est obligatoire.',
            'name.max' => 'Le nom du document est trop long.',
            'is_private.boolean' => 'Le choix privé/public du document est invalide.',
        ]);

        $document->update([
            'name' => trim((string) $payload['name']),
            'is_private' => (bool) ($payload['is_private'] ?? $document->is_private),
        ]);

        $document->loadMissing('lotAppointment.lot', 'uploader');
        $lotAppointment = $document->lotAppointment->load($this->lotAppointmentRelations());

        return response()->json([
            'message' => 'Document mis à jour.',
            'document' => $this->serializeLotAppointmentDocument($document),
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function destroyAppointmentDocument(Request $request, LotAppointmentDocument $document): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        if (in_array($document->status, [LotAppointmentDocument::STATUS_QUEUED, LotAppointmentDocument::STATUS_UPLOADED], true)) {
            throw ValidationException::withMessages([
                'document' => 'Ce document est déjà en cours d’envoi ou envoyé à Cofrac. Il doit être retiré directement depuis Cofrac.',
            ]);
        }

        $document->loadMissing('lotAppointment.lot');
        $lotAppointment = $document->lotAppointment;
        $disk = $document->disk;
        $path = $document->path;

        $document->delete();
        Storage::disk($disk)->delete($path);

        $lotAppointment->load($this->lotAppointmentRelations());

        return response()->json([
            'message' => 'Document supprimé.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function updateAppointment(
        Request $request,
        LotAppointment $lotAppointment,
        LotAppointmentUpdateService $updater,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'edit_version' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'dossier_version' => ['nullable', 'integer', 'min:1'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'customer_name' => ['nullable', 'string', 'max:190'],
            'company_name' => ['nullable', 'string', 'max:190'],
            'site_name' => ['nullable', 'string', 'max:190'],
            'installer_name' => ['nullable', 'string', 'max:190'],
            'customer_first_name' => ['nullable', 'string', 'max:120'],
            'customer_last_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'installer_siren' => ['nullable', 'string', 'regex:/^\d{9}$/'],
            'internal_reference' => ['nullable', 'string', 'max:255'],
            'beneficiary_address' => ['nullable', 'string', 'max:500'],
            'beneficiary_postal_code' => ['nullable', 'string', 'max:20'],
            'beneficiary_city' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:120'],
            'department_code' => ['nullable', 'string', 'max:3'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'force_geocode' => ['nullable', 'boolean'],
        ]);

        $lotAppointment = $updater->update($lotAppointment, $payload, $request->user())
            ->loadMissing(['lot', ...$this->lotAppointmentRelations()]);

        return response()->json([
            'message' => 'RDV du lot mis à jour.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function updateAppointmentVisits(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);
        abort_unless($this->canUpdateLotAppointmentVisits($lotAppointment), 422, 'Le nombre de portes concerne uniquement les dossiers physiques placés, en déplacement ou marqués « ne pas placer ».');

        $payload = $request->validate([
            'unsuccessful_visits_count' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);

        $lotAppointment->update([
            'unsuccessful_visits_count' => (int) $payload['unsuccessful_visits_count'],
        ]);

        $lotAppointment->loadMissing(['lot', ...$this->lotAppointmentRelations()]);

        return response()->json([
            'message' => 'Nombre de portes mis à jour.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function updateAppointmentStatsExclusion(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'excluded_from_lot_stats' => ['required', 'boolean'],
        ]);

        $excluded = (bool) $payload['excluded_from_lot_stats'];

        $lotAppointment->update([
            'excluded_from_lot_stats' => $excluded,
            'excluded_from_lot_stats_at' => $excluded ? now() : null,
            'excluded_from_lot_stats_by' => $excluded ? $request->user()->id : null,
        ]);

        $lotAppointment->loadMissing(['lot', ...$this->lotAppointmentRelations()]);

        $this->refreshLotStatus($lotAppointment->lot);

        return response()->json([
            'message' => $excluded
                ? 'Dossier sorti des statistiques du lot.'
                : 'Dossier réintégré dans les statistiques du lot.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
            'reload_required' => true,
        ]);
    }

    public function updateAppointmentGlobalPlus(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'added_to_global_plus' => ['required_without:mark_added_manually', 'boolean'],
            'mark_added_manually' => ['sometimes', 'accepted'],
        ]);

        if (isset($payload['mark_added_manually'])) {
            app(GlobalPlusAppointmentService::class)->markManual($lotAppointment, $request->user());
        } elseif ($lotAppointment->global_plus_status !== GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY) {
            $lotAppointment->update(['added_to_global_plus' => (bool) $payload['added_to_global_plus']]);
        }

        $lotAppointment->loadMissing($this->lotAppointmentRelations());

        return response()->json([
            'message' => $lotAppointment->added_to_global_plus
                ? 'Dossier ajouté au Global +.'
                : 'Dossier retiré du Global +.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function globalPlusReferences(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        try {
            return response()->json($globalPlusAppointments->referenceDataFor($lotAppointment));
        } catch (GlobalPlusApiException $exception) {
            return response()->json([
                'configured' => true,
                'message' => $exception->getMessage(),
            ], 502);
        } catch (Throwable $exception) {
            return response()->json([
                'configured' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function storeAppointmentGlobalPlus(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'version_formulaire_id' => [Rule::requiredIf(blank($lotAppointment->global_plus_demand_id)), 'nullable', 'integer', 'min:1'],
            'controller_id' => ['required', 'integer', 'min:1'],
            'client_address_id' => [Rule::requiredIf(blank($lotAppointment->global_plus_demand_id)), 'nullable', 'integer', 'min:1'],
            'client_delegataire_confirmed' => ['sometimes', 'boolean'],
            'installer_address_id' => ['nullable', 'integer', 'min:1'],
            'installer_name' => ['nullable', 'string', 'max:255'],
            'installer_siren' => ['nullable', 'string', 'max:20'],
            'installer_phone' => ['nullable', 'string', 'max:40'],
            'installer_address' => ['nullable', 'string', 'max:255'],
            'installer_postal_code' => ['nullable', 'string', 'max:20'],
            'installer_city' => ['nullable', 'string', 'max:120'],
            'precariousness' => ['nullable', 'integer', 'min:0', 'max:10'],
            'send_documents' => ['nullable', 'boolean'],
        ], [
            'version_formulaire_id.required' => 'Choisis la prestation Global+ avant de créer le dossier.',
            'version_formulaire_id.min' => 'Choisis une prestation Global+ valide.',
            'controller_id.required' => 'Choisis le technicien Global+ avant de créer le dossier.',
            'client_address_id.required' => 'Choisis le délégataire dans la liste des clients Global+.',
            'controller_id.min' => 'Choisis un technicien Global+ valide.',
            'installer_address_id.integer' => 'L’installateur Global+ sélectionné est invalide.',
            'installer_name.max' => 'Le nom de l’installateur est trop long.',
            'installer_siren.max' => 'Le SIREN de l’installateur est trop long.',
        ]);

        try {
            $lotAppointment = $globalPlusAppointments->queueDemand($lotAppointment, $payload, $request->user());
        } catch (GlobalPlusApiException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 502);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Envoi Global+ en arrière-plan : création du dossier, puis affectation du technicien.',
            'warning' => false,
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ], 202);
    }

    public function globalPlusStatus(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        return response()->json(['appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot)])
            ->header('Cache-Control', 'no-store');
    }

    public function syncAppointmentGlobalPlusDocuments(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        try {
            $lotAppointment = $globalPlusAppointments->syncDocuments($lotAppointment);
        } catch (GlobalPlusApiException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 502);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        $lotAppointment->loadMissing(['lot', ...$this->lotAppointmentRelations()]);

        return response()->json([
            'message' => 'Documents synchronisés avec Global+.',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function resetAppointmentProcessing(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);
        abort_unless($this->canResetLotAppointmentProcessing($lotAppointment), 422, 'Ce dossier ne peut pas être réinitialisé : il n’est pas traité ou son contrôle après visite est déjà engagé.');

        $lotAppointment = DB::transaction(function () use ($lotAppointment): LotAppointment {
            if (config('crm.v2_enabled') && ($operation = $lotAppointment->appointment?->dossierOperation)) {
                $dossier = Dossier::query()->lockForUpdate()->findOrFail($operation->dossier_id);
                $operation = $dossier->operations()->lockForUpdate()->findOrFail($operation->id);
                PostVisitWorkflow::assertPlanningMutable($operation);
            }
            $lotAppointment->loadMissing('appointment');

            if ($lotAppointment->appointment) {
                $lotAppointment->appointment->delete();
            }

            $lotAppointment->update([
                'appointment_id' => null,
                'status' => LotAppointment::STATUS_NOT_PLACED,
                'processing_mode' => null,
                'contact_satisfaction' => null,
                'contact_comment' => null,
                'contact_processed_at' => null,
                'contact_processed_by' => null,
                'physical_satisfaction' => null,
                'physical_satisfaction_synced_at' => null,
            ]);

            $lotAppointment->refresh();
            $lotAppointment->load($this->lotAppointmentRelations());

            return $lotAppointment;
        });

        $lotAppointment->loadMissing('lot');
        $this->refreshLotStatus($lotAppointment->lot);

        return response()->json([
            'message' => 'Dossier remis en statut « ne pas placer ».',
            'appointment' => $this->serializeLotAppointment($lotAppointment, $lotAppointment->lot),
            'reload_required' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'string', Rule::in(array_keys(Lot::types()))],
            'status' => ['nullable', 'string', Rule::in(['all', ...array_keys(Lot::statuses())])],
            'delegates' => ['sometimes', 'array', 'list', 'max:250'],
            'delegates.*' => ['required', 'string', 'max:260'],
            'sheets' => ['sometimes', 'array', 'list', 'max:250'],
            'sheets.*' => ['required', 'integer', 'min:1'],
        ]) + ['status' => config('crm.v2_enabled') ? Lot::STATUS_IN_PROGRESS : 'all'];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedLotAppointmentFilters(Request $request): array
    {
        return $request->validate([
            'appointment_q' => ['nullable', 'string', 'max:120'],
            'appointment_status' => ['nullable', 'string', Rule::in(array_keys(LotAppointment::statuses()))],
            'appointment_dossier_status' => [Rule::excludeIf(! config('crm.v2_enabled')), 'nullable',
                Rule::in(array_keys(DossierStatusCatalog::manualStates()))],
            'appointment_processing' => ['nullable', 'string', Rule::in(array_keys($this->lotAppointmentProcessingFilters()))],
            'appointment_satisfaction' => ['nullable', 'string', Rule::in(array_keys($this->lotAppointmentSatisfactionFilters()))],
            'appointment_global_plus' => ['nullable', 'string', Rule::in(array_keys($this->lotAppointmentGlobalPlusFilters()))],
            'per_page' => ['nullable', 'integer', Rule::in(array_keys($this->lotAppointmentPerPageOptions()))],
        ]);
    }

    private function validatedLotPayload(Request $request, Lot $lot): array
    {
        return $request->validate([
            'source_service_id' => [Rule::excludeIf(! config('crm.v2_enabled')), 'nullable', 'integer', 'min:0'],
            'service_confirmation' => [Rule::excludeIf(! config('crm.v2_enabled')), 'nullable', 'string', 'max:2048'],
            'name' => ['required', 'string', 'max:190'],
            'client_tracking_enabled' => [Rule::excludeIf(! config('crm.v2_enabled')), 'sometimes', 'boolean'],
            'tracking' => [Rule::excludeIf(! config('crm.v2_enabled')), 'sometimes', 'array', 'max:5000'],
            'tracking.*' => ['array:client_id,enabled'],
            'tracking.*.client_id' => ['nullable', 'integer', 'min:1'],
            'tracking.*.enabled' => ['nullable', 'boolean'],
            'delegataire' => ['nullable', 'string', 'max:190'],
            'delegataire_id' => ['nullable', 'integer', Rule::exists('external_delegataires', 'id')
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $lot->delegataire_id))
                    ->when(! config('crm.v2_enabled'), fn ($query) => $query->where('source', CoffracAppointmentService::SOURCE)))],
            'received_at' => ['nullable', 'date'],
            'expected_delivery_on' => [Rule::excludeIf(! config('crm.v2_enabled')), 'sometimes', 'nullable', 'date_format:Y-m-d'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in(array_keys(Lot::types()))],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')],
            'coffrac_service_alias_id' => [
                'nullable',
                'integer',
                Rule::exists('external_service_aliases', 'id')->where(fn ($query) => $query
                    ->where('source', CoffracAppointmentService::SOURCE)),
            ],
            'archive_lot' => ['nullable', 'boolean'],
            'sampling_percentage' => [
                Rule::requiredIf(fn (): bool => Lot::requiresSamplingPercentageFor($request->input('type'))),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'physical_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
            'contact_sampling_percentage' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === Lot::TYPE_HYBRID_LOCATION_CONTACT),
                'nullable',
                'numeric',
                'min:0.01',
                'max:100',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{sampling_percentage:?float,physical_sampling_percentage:?float,contact_sampling_percentage:?float}
     */
    private function normalizedSamplingPayload(array $payload): array
    {
        $type = (string) ($payload['type'] ?? '');

        if ($type === Lot::TYPE_HYBRID_LOCATION_CONTACT) {
            return [
                'sampling_percentage' => null,
                'physical_sampling_percentage' => isset($payload['physical_sampling_percentage'])
                    ? (float) $payload['physical_sampling_percentage']
                    : null,
                'contact_sampling_percentage' => isset($payload['contact_sampling_percentage'])
                    ? (float) $payload['contact_sampling_percentage']
                    : null,
            ];
        }

        return [
            'sampling_percentage' => Lot::requiresSamplingPercentageFor($type) && isset($payload['sampling_percentage'])
                ? (float) $payload['sampling_percentage']
                : null,
            'physical_sampling_percentage' => null,
            'contact_sampling_percentage' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function delegataireNameFromPayload(array $payload): string
    {
        if (filled($payload['delegataire_id'] ?? null)) {
            $delegataire = ExternalDelegataire::query()
                ->assignable()
                ->findOrFail((int) $payload['delegataire_id']);

            return $delegataire->name;
        }

        return trim((string) ($payload['delegataire'] ?? ''));
    }

    private function lotServicesForForms()
    {
        return Service::query()->catalog()
            ->with(['externalAliases' => fn ($query) => $query
                ->where('source', CoffracAppointmentService::SOURCE)
                ->orderBy('external_name')])
            ->orderBy('type')
            ->orderBy('name')
            ->get(['id', 'type', 'name', 'average_duration_minutes']);
    }

    private function lotServiceAliasOptions($services): array
    {
        return $services
            ->map(fn (Service $service): array => [
                'id' => (int) $service->id,
                'label' => trim($service->display_type.' - '.$service->name),
                'aliases' => $service->externalAliases
                    ->map(fn (ExternalServiceAlias $alias): array => [
                        'id' => (int) $alias->id,
                        'label' => (string) $alias->external_name,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    private function coffracAliasIdForService(int $serviceId, mixed $aliasId): ?int
    {
        if (config('crm.v2_enabled')) {
            return null;
        }

        if (! filled($aliasId)) {
            return null;
        }

        $alias = ExternalServiceAlias::query()
            ->whereKey((int) $aliasId)
            ->where('service_id', $serviceId)
            ->where('source', CoffracAppointmentService::SOURCE)
            ->first(['id']);

        if (! $alias) {
            throw ValidationException::withMessages([
                'coffrac_service_alias_id' => 'Cet alias Cofrac ne correspond pas à la prestation sélectionnée.',
            ]);
        }

        return (int) $alias->id;
    }

    private function syncOpenLotAppointmentsService(Lot $lot, int $serviceId): void
    {
        $service = Service::query()->find($serviceId);

        if (! $service) {
            return;
        }

        $lot->appointments()
            ->whereNull('appointment_id')
            ->whereNull('engagement_date')
            ->where(fn ($rows) => $rows->whereNull('source')->orWhere('source', '!=', LotAppointment::SOURCE_CRM_LINK))
            ->whereIn('status', [
                LotAppointment::STATUS_PENDING,
                LotAppointment::STATUS_NEEDS_REVIEW,
                LotAppointment::STATUS_NOT_PLACED,
                LotAppointment::STATUS_CONTACT_PROCESSED,
            ])
            ->update([
                'service_id' => $service->id,
                'service_type' => $service->type,
                'service_name' => $service->name,
                'duration_minutes' => $service->average_duration_minutes,
            ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Lot>
     */
    private function lotQuery(array $filters): Builder
    {
        return Lot::query()
            ->with([
                'creator:id,first_name,last_name',
                'service:id,type,name,average_duration_minutes',
                'service.externalAliases:id,service_id,source,external_name',
                'coffracServiceAlias:id,service_id,source,external_name',
                'appointments' => fn ($query) => $query
                    ->select(['id', 'lot_id', 'service_id', 'appointment_id', 'status', 'processing_mode', 'source',
                        'physical_satisfaction', 'physical_satisfaction_synced_at', 'contact_satisfaction',
                        'excluded_from_lot_stats', 'department_code'])
                    ->when(config('crm.v2_enabled'), fn ($rows) => $rows->addSelect('dossier_operation_id')->with([
                        'appointment:id,status,dossier_operation_id,starts_at',
                        'appointment.dossierOperation:id,legacy_status',
                        'crmOperation:id,legacy_status',
                    ])),
            ])
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $search = trim((string) $filters['q']);

                $query->where(function (Builder $query) use ($search): void {
                    $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('type', 'like', "%{$search}%")
                        ->orWhere('status', 'like', "%{$search}%")
                        ->orWhere('source', 'like', "%{$search}%")
                        ->orWhere('delegataire', 'like', "%{$search}%")
                        ->orWhere('original_filename', 'like', "%{$search}%")
                        ->orWhereHas('service', function (Builder $query) use ($search): void {
                            $query
                                ->where('type', 'like', "%{$search}%")
                                ->orWhere('name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('appointments', fn (Builder $query) => $this->applySearchFilter($query, $search));
                });
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function lotAppointmentQuery(Lot $lot, array $filters)
    {
        return $lot->appointments()
            ->with($this->lotAppointmentRelations())
            ->when(! empty($filters['appointment_q']), fn ($query) => $this->applySearchFilter($query, trim((string) $filters['appointment_q'])))
            ->when(! empty($filters['appointment_status']), fn ($query) => $query->where('status', $filters['appointment_status']))
            ->when($filters['appointment_dossier_status'] ?? null, fn ($query, string $state) => LotDossierStatus::filter($query, $state))
            ->when(! empty($filters['appointment_processing']), function ($query) use ($filters): void {
                match ($filters['appointment_processing']) {
                    'physical' => $query->where(function ($query): void {
                        $query
                            ->where('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)
                            ->orWhereNotNull('appointment_id')
                            ->orWhere('status', LotAppointment::STATUS_PLACED);
                    }),
                    'contact' => $query->where(function ($query): void {
                        $query
                            ->where('processing_mode', LotAppointment::PROCESSING_MODE_CONTACT)
                            ->orWhere('status', LotAppointment::STATUS_CONTACT_PROCESSED)
                            ->orWhereNotNull('contact_satisfaction');
                    }),
                    'excluded' => $query->where('excluded_from_lot_stats', true),
                    default => null,
                };
            })
            ->when(! empty($filters['appointment_satisfaction']), function ($query) use ($filters): void {
                match ($filters['appointment_satisfaction']) {
                    'satisfied' => $query->where(function ($query): void {
                        $query
                            ->where('physical_satisfaction', true)
                            ->orWhere('contact_satisfaction', true);
                    }),
                    'unsatisfied' => $query->where(function ($query): void {
                        $query
                            ->where('physical_satisfaction', false)
                            ->orWhere('contact_satisfaction', false);
                    }),
                    default => null,
                };
            })
            ->when(filled($filters['appointment_global_plus'] ?? null), function ($query) use ($filters): void {
                $query->where('added_to_global_plus', (string) $filters['appointment_global_plus'] === '1');
            })
            ->orderByRaw('CASE WHEN `row_number` IS NULL THEN 1 ELSE 0 END')
            ->orderBy('row_number')
            ->orderBy('customer_name');
    }

    /**
     * @return array<int, string>
     */
    private function lotAppointmentRelations(): array
    {
        return [
            'appointment:id,technician_id,service_id,starts_at,ends_at,dossier_operation_id,status',
            ...((bool) config('crm.v2_enabled') ? ['appointment.dossierOperation:id,dossier_id,legacy_status,inspected_on,control_outcome,control_submitted_at,control_validated_at,report_document_id',
                'appointment.dossierOperation.reportDocument:id,dossier_id,dossier_operation_id,document_type,control_outcome',
                'crmOperation.reportDocument:id,dossier_id,dossier_operation_id,document_type,control_outcome',
                'crmOperation.dossier:id,address,postal_code,city,inspection_geocode,deleted_at'] : []),
            'service:id,type,name,average_duration_minutes',
            'appointment.service:id,type,name',
            'appointment.technician:id,first_name,last_name,department_code,role',
            'appointment.technician.departments:code',
            'contactProcessor:id,first_name,last_name',
            'statsExcluder:id,first_name,last_name',
            'documents.uploader:id,first_name,last_name,email,role',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function lotAppointmentProcessingFilters(): array
    {
        return [
            'physical' => 'RDV physique',
            'contact' => 'Traitement téléphone',
            'excluded' => 'Hors statistiques',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function lotAppointmentSatisfactionFilters(): array
    {
        return [
            'satisfied' => 'Satisfaisants',
            'unsatisfied' => 'Non satisfaisants',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function lotAppointmentGlobalPlusFilters(): array
    {
        return [
            '1' => 'Ajoutés au Global +',
            '0' => 'Non ajoutés au Global +',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function lotAppointmentPerPageOptions(): array
    {
        return [
            10 => '10 lignes',
            25 => '25 lignes',
            50 => '50 lignes',
            100 => '100 lignes',
            200 => '200 lignes',
        ];
    }

    private function applySearchFilter($query, string $search)
    {
        return $query->where(function ($query) use ($search): void {
            $query
                ->where('external_reference', 'like', "%{$search}%")
                ->orWhere('internal_reference', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('company_name', 'like', "%{$search}%")
                ->orWhere('site_name', 'like', "%{$search}%")
                ->orWhere('service_name', 'like', "%{$search}%")
                ->orWhere('installer_name', 'like', "%{$search}%")
                ->orWhere('customer_first_name', 'like', "%{$search}%")
                ->orWhere('customer_last_name', 'like', "%{$search}%")
                ->orWhere('customer_phone', 'like', "%{$search}%")
                ->orWhere('address', 'like', "%{$search}%")
                ->orWhere('postal_code', 'like', "%{$search}%")
                ->orWhere('city', 'like', "%{$search}%")
                ->orWhere('department_code', 'like', "%{$search}%");
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLot(Lot $lot, LotAutoCompletionCalculator $autoCompletion, $displayAppointments = null): array
    {
        $appointments = $lot->appointments;
        $owned = $appointments->reject(fn (LotAppointment $row) => $row->source === LotAppointment::SOURCE_CRM_LINK);
        $statsAppointments = $appointments->reject(fn (LotAppointment $appointment): bool => $this->isExcludedFromLotStats($appointment));
        $physicalProcessedAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isPhysicalProcessedLotAppointment($appointment));
        $placeableAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isPlaceableLotAppointment($appointment));
        $contactProcessedAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isContactProcessedLotAppointment($appointment));
        $processedAppointments = $appointments->filter(fn (LotAppointment $appointment): bool => $this->isPhysicalProcessedLotAppointment($appointment) || $this->isContactProcessedLotAppointment($appointment));
        $status = Lot::normalizedStatus($lot->status);
        $statusMeta = $this->statusMeta($status);
        $autoCompletionData = $autoCompletion->calculate($lot, $statsAppointments);
        $appointmentTargets = $this->lotAppointmentTargets(
            $lot,
            $autoCompletionData,
            $physicalProcessedAppointments->count(),
            $contactProcessedAppointments->count(),
            $appointments->count(),
        );

        return [
            'id' => $lot->id,
            'show_url' => route('manager.lots.show', $lot),
            'update_url' => route('manager.lots.update', $lot),
            'service_preview_url' => route('manager.lots.service-preview', $lot),
            'service_sources' => LotServiceReplacement::sources($lot, $appointments),
            'delete_url' => route('manager.lots.destroy', $lot),
            'appointment_targets_update_url' => route('manager.lots.appointment-targets.update', $lot),
            'documents_url' => route('manager.lots.documents.index', $lot),
            'title' => $lot->name,
            'type' => $lot->type,
            'type_label' => $lot->typeLabel(),
            'service_id' => $lot->service_id,
            'service_label' => $lot->service
                ? $lot->service->display_type.' - '.$lot->service->name
                : null,
            'coffrac_service_alias_id' => $lot->coffrac_service_alias_id,
            'coffrac_service_alias_label' => $lot->coffracServiceAlias?->external_name,
            'status' => $status,
            'status_label' => Lot::statusLabelFor($status),
            'status_color' => $statusMeta['color'],
            'status_background' => $statusMeta['background'],
            'can_archive' => $status === Lot::STATUS_TO_INVOICE,
            'sampling_percentage' => $lot->sampling_percentage,
            'physical_sampling_percentage' => $lot->physical_sampling_percentage,
            'contact_sampling_percentage' => $lot->contact_sampling_percentage,
            'supports_physical' => $lot->supportsPhysicalProcessing(),
            'supports_contact' => $lot->supportsContactProcessing(),
            'is_hybrid' => $lot->isHybrid(),
            'delegataire' => $lot->delegataire,
            'delegataire_id' => $lot->delegataire_id,
            'client_tracking_enabled' => $lot->client_tracking_enabled,
            'received_at' => $lot->received_at,
            'received_at_formatted' => $lot->received_at?->format('d/m/Y'),
            'received_at_input' => $lot->received_at?->format('Y-m-d'),
            'expected_delivery_on' => $lot->expected_delivery_on?->format('Y-m-d'),
            'expected_delivery_label' => $lot->expected_delivery_on?->format('d/m/Y'),
            'comment' => $lot->comment,
            'source' => $lot->source,
            'original_filename' => $lot->original_filename,
            'synthesis_name' => $lot->synthesis['name'] ?? null,
            'original_file_size' => $lot->original_file_size,
            'can_download_original_file' => filled($lot->original_file_disk) && filled($lot->original_file_path),
            'download_url' => route('manager.lots.download', $lot),
            'imported_at' => $lot->imported_at,
            'import_summary' => $lot->import_summary,
            'auto_completion' => $autoCompletionData,
            'satisfaction_charts' => $this->lotSatisfactionCharts($lot, $autoCompletionData, $appointmentTargets),
            'dissatisfaction_charts' => $this->lotDissatisfactionCharts($lot, $autoCompletionData),
            'dissatisfaction_chart' => $this->lotDissatisfactionChart($autoCompletionData),
            'appointment_targets' => $appointmentTargets,
            'appointments' => $displayAppointments ?? $appointments->map(fn (LotAppointment $appointment): array => $this->serializeLotAppointment($appointment, $lot))->values(),
            'appointments_count' => $appointments->count(),
            'linked_dossiers_count' => $appointments->count() - $owned->count(),
            'has_processed_owned_rows' => $owned->contains(fn (LotAppointment $row) => $row->appointment_id
                || in_array($row->status, [LotAppointment::STATUS_PLACED, LotAppointment::STATUS_CONTACT_PROCESSED], true)),
            'processed_count' => $processedAppointments->count(),
            'stats_excluded_count' => $appointments->count() - $statsAppointments->count(),
            'placed_count' => $physicalProcessedAppointments->count(),
            'placeable_count' => $placeableAppointments->count(),
            'contact_processed_count' => $contactProcessedAppointments->count(),
            'departments' => $appointments->pluck('department_code')->filter()->unique()->sort()->values(),
        ];
    }

    /**
     * @param  array<string, mixed>  $autoCompletionData
     * @return array<int, array<string, mixed>>
     */
    private function lotSatisfactionCharts(Lot $lot, array $autoCompletionData, array $appointmentTargets): array
    {
        $charts = [];

        if ($lot->supportsPhysicalProcessing() && is_array($autoCompletionData['physical'] ?? null)) {
            $charts[] = $this->lotSatisfactionChartPayload(
                key: 'physical',
                label: 'Satisfaction RDV physiques',
                color: '#15803d',
                completion: $autoCompletionData['physical'],
                appointmentTarget: $appointmentTargets['physical'] ?? null,
            );
        }

        if ($lot->supportsContactProcessing() && is_array($autoCompletionData['contact'] ?? null)) {
            $charts[] = $this->lotSatisfactionChartPayload(
                key: 'contact',
                label: 'Satisfaction contacts',
                color: '#16a34a',
                completion: $autoCompletionData['contact'],
                appointmentTarget: $appointmentTargets['contact'] ?? null,
            );
        }

        if ($charts === []) {
            $charts[] = $this->lotSatisfactionChartPayload(
                key: 'general',
                label: 'Satisfaction générale',
                color: '#16a34a',
                completion: $autoCompletionData,
            );
        }

        if (count($charts) === 1) {
            $charts[0]['label'] = 'Satisfaction générale';
        }

        return $charts;
    }

    /**
     * @param  array<string, mixed>  $completion
     * @return array<string, mixed>
     */
    private function lotSatisfactionChartPayload(string $key, string $label, string $color, array $completion, ?array $appointmentTarget = null): array
    {
        $calculatedTargetCount = max(0, (int) ($completion['target_count'] ?? $completion['total_count'] ?? 0));
        $targetCount = is_array($appointmentTarget) && (bool) ($appointmentTarget['enabled'] ?? false)
            ? max(0, (int) ($appointmentTarget['target_count'] ?? $calculatedTargetCount))
            : $calculatedTargetCount;
        $completedCount = is_array($appointmentTarget) && (bool) ($appointmentTarget['enabled'] ?? false)
            ? max(0, (int) ($appointmentTarget['completed_count'] ?? $completion['completed_count'] ?? 0))
            : max(0, (int) ($completion['completed_count'] ?? 0));
        $totalCount = max(0, (int) ($completion['total_count'] ?? $targetCount));
        $satisfiedCount = max(0, (int) ($completion['raw_satisfied_count'] ?? $completion['satisfied_count'] ?? 0));
        $unsatisfiedCount = max(0, (int) ($completion['raw_unsatisfied_count'] ?? $completion['unsatisfied_count'] ?? 0));
        $answeredCount = min($totalCount, $satisfiedCount + $unsatisfiedCount);
        $answeredForTarget = min($targetCount, $satisfiedCount + $unsatisfiedCount);
        $satisfiedForTarget = min($targetCount, $satisfiedCount);
        $percentage = $totalCount > 0
            ? min(100, round(($satisfiedCount / $totalCount) * 100, 2))
            : 0;
        $answeredPercentage = $totalCount > 0
            ? min(100, round(($answeredCount / $totalCount) * 100, 2))
            : 0;
        $targetSatisfiedPercentage = $targetCount > 0
            ? min(100, round(($satisfiedForTarget / $targetCount) * 100, 2))
            : 0;
        $targetAnsweredPercentage = $targetCount > 0
            ? min(100, round(($answeredForTarget / $targetCount) * 100, 2))
            : 0;
        $isSampling = (bool) ($completion['is_sampling'] ?? false);
        $targetPercentage = $isSampling
            ? (is_numeric($completion['sampling_percentage'] ?? null) ? max(0, min(100, (float) $completion['sampling_percentage'])) : null)
            : 100.0;

        return [
            'key' => $key,
            'label' => $label,
            'color' => $color,
            'percentage' => $percentage,
            'display' => number_format((float) $percentage, 2, ',', ' ').'%',
            'answered_percentage' => $answeredPercentage,
            'satisfied_share' => $percentage,
            'answered_share' => $answeredPercentage,
            'target_satisfied_share' => $targetSatisfiedPercentage,
            'target_answered_share' => $targetAnsweredPercentage,
            'satisfied_count' => $satisfiedCount,
            'unsatisfied_count' => $unsatisfiedCount,
            'answered_count' => $answeredCount,
            'remaining_count' => max(0, $targetCount - $answeredForTarget),
            'target_count' => $targetCount,
            'calculated_target_count' => $calculatedTargetCount,
            'is_manual_target' => (bool) ($appointmentTarget['is_manual'] ?? false),
            'target_percentage' => $targetPercentage,
            'target_percentage_display' => $targetPercentage === null
                ? 'non définie'
                : number_format($targetPercentage, 2, ',', ' ').'%',
            'total_count' => $totalCount,
            'detail' => $this->lotSatisfactionChartDetail($completion, $completedCount, $targetCount),
            'is_sampling' => $isSampling,
        ];
    }

    /**
     * @param  array<string, mixed>  $completion
     */
    private function lotSatisfactionChartDetail(array $completion, int $completedCount, int $targetCount): string
    {
        $label = filled($completion['label'] ?? null)
            ? (string) $completion['label']
            : 'dossier(s)';
        $isSampling = (bool) ($completion['is_sampling'] ?? false);
        $samplingPercentage = is_numeric($completion['sampling_percentage'] ?? null)
            ? max(0, min(100, (float) $completion['sampling_percentage']))
            : null;

        if ($isSampling && $samplingPercentage !== null) {
            $samplingLabel = rtrim(rtrim(number_format($samplingPercentage, 2, ',', ' '), '0'), ',');

            return sprintf('%d/%d %s (%s%%)', $completedCount, $targetCount, $label, $samplingLabel);
        }

        if ($isSampling) {
            return sprintf('%d/%d %s (échantillonnage non défini)', $completedCount, $targetCount, $label);
        }

        return sprintf('%d/%d %s', $completedCount, $targetCount, $label);
    }

    /**
     * @param  array<string, mixed>  $autoCompletionData
     * @return array<int, array<string, mixed>>
     */
    private function lotDissatisfactionCharts(Lot $lot, array $autoCompletionData): array
    {
        $charts = [];

        if ($lot->supportsPhysicalProcessing() && is_array($autoCompletionData['physical'] ?? null)) {
            $charts[] = $this->lotDissatisfactionChartPayload(
                key: 'physical_dissatisfaction',
                label: 'Insatisfaction RDV physiques',
                completion: $autoCompletionData['physical'],
            );
        }

        if ($lot->supportsContactProcessing() && is_array($autoCompletionData['contact'] ?? null)) {
            $charts[] = $this->lotDissatisfactionChartPayload(
                key: 'contact_dissatisfaction',
                label: 'Insatisfaction contacts',
                completion: $autoCompletionData['contact'],
            );
        }

        if ($charts === []) {
            $charts[] = $this->lotDissatisfactionChart($autoCompletionData);
        }

        return $charts;
    }

    /**
     * @param  array<string, mixed>  $completion
     * @return array<string, mixed>
     */
    private function lotDissatisfactionChartPayload(string $key, string $label, array $completion): array
    {
        $percentage = min(100, max(0, (float) ($completion['dissatisfaction_percentage'] ?? 0)));
        $dissatisfiedCount = max(0, (int) ($completion['dissatisfied_count'] ?? 0));
        $processedCount = max(0, (int) ($completion['dissatisfaction_processed_count'] ?? 0));

        return [
            'key' => $key,
            'label' => $label,
            'color' => '#dc2626',
            'percentage' => $percentage,
            'display' => number_format($percentage, 2, ',', ' ').'%',
            'dissatisfied_count' => $dissatisfiedCount,
            'processed_count' => $processedCount,
            'detail' => 'Calculée sur les dossiers traités de ce canal, hors dossiers sortis des statistiques.',
        ];
    }

    /**
     * @param  array<string, mixed>  $autoCompletionData
     * @return array<string, mixed>
     */
    private function lotDissatisfactionChart(array $autoCompletionData): array
    {
        $dissatisfaction = is_array($autoCompletionData['dissatisfaction'] ?? null)
            ? $autoCompletionData['dissatisfaction']
            : [];
        $percentage = min(100, max(0, (float) ($dissatisfaction['percentage'] ?? 0)));
        $dissatisfiedCount = max(0, (int) ($dissatisfaction['dissatisfied_count'] ?? 0));
        $processedCount = max(0, (int) ($dissatisfaction['processed_count'] ?? 0));

        return [
            'key' => 'dissatisfaction',
            'label' => 'Insatisfaction générale',
            'color' => '#dc2626',
            'percentage' => $percentage,
            'display' => number_format($percentage, 2, ',', ' ').'%',
            'dissatisfied_count' => $dissatisfiedCount,
            'processed_count' => $processedCount,
            'detail' => 'Calculée sur les dossiers traités, hors dossiers sortis des statistiques.',
        ];
    }

    /**
     * @param  array<string, mixed>  $autoCompletionData
     * @return array{physical:array<string, mixed>,contact:array<string, mixed>}
     */
    private function lotAppointmentTargets(
        Lot $lot,
        array $autoCompletionData,
        int $placedCount,
        int $contactProcessedCount,
        int $appointmentsCount,
    ): array {
        $physicalDefaultTarget = $lot->supportsPhysicalProcessing()
            ? (int) data_get($autoCompletionData, 'physical.target_count', $appointmentsCount)
            : 0;
        $contactDefaultTarget = $lot->supportsContactProcessing()
            ? (int) data_get($autoCompletionData, 'contact.target_count', $appointmentsCount)
            : 0;

        $physicalTarget = $lot->physical_appointment_target_count ?? $physicalDefaultTarget;
        $contactTarget = $lot->contact_appointment_target_count ?? $contactDefaultTarget;

        return [
            'physical' => $this->appointmentTargetPayload(
                enabled: $lot->supportsPhysicalProcessing(),
                completedCount: $placedCount,
                targetCount: (int) $physicalTarget,
                defaultTargetCount: $physicalDefaultTarget,
                isManual: $lot->physical_appointment_target_count !== null,
            ),
            'contact' => $this->appointmentTargetPayload(
                enabled: $lot->supportsContactProcessing(),
                completedCount: $contactProcessedCount,
                targetCount: (int) $contactTarget,
                defaultTargetCount: $contactDefaultTarget,
                isManual: $lot->contact_appointment_target_count !== null,
            ),
        ];
    }

    /**
     * @return array{enabled:bool,completed_count:int,target_count:int,default_target_count:int,remaining_count:int,percentage:int,is_manual:bool}
     */
    private function appointmentTargetPayload(
        bool $enabled,
        int $completedCount,
        int $targetCount,
        int $defaultTargetCount,
        bool $isManual,
    ): array {
        $safeTargetCount = max(0, $targetCount);
        $safeCompletedCount = max(0, $completedCount);

        return [
            'enabled' => $enabled,
            'completed_count' => $safeCompletedCount,
            'target_count' => $safeTargetCount,
            'default_target_count' => max(0, $defaultTargetCount),
            'remaining_count' => max(0, $safeTargetCount - $safeCompletedCount),
            'percentage' => $safeTargetCount > 0
                ? (int) min(100, round(($safeCompletedCount / $safeTargetCount) * 100))
                : 0,
            'is_manual' => $isManual,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLotAppointment(LotAppointment $appointment, Lot $lot): array
    {
        $operation = config('crm.v2_enabled') ? ($appointment->appointment?->dossierOperation ?? $appointment->crmOperation) : null;
        if ($appointment->appointment_id === null && ($dossier = $operation?->dossier) && ! $dossier->trashed()) {
            $appointment = clone $appointment;
            LotImportLocation::applyDossierAddress($appointment, $dossier);
        }
        $rawPayload = $appointment->raw_payload ?? [];
        $report = $operation?->relationLoaded('reportDocument') ? $operation->reportDocument : null;

        return [
            'id' => $appointment->id,
            'update_url' => route('manager.lots.appointments.update', $appointment),
            'follow_up_url' => config('crm.v2_enabled') ? route('manager.lots.appointments.follow-up', $appointment) : null,
            'visits_update_url' => route('manager.lots.appointments.visits.update', $appointment),
            'stats_exclusion_update_url' => route('manager.lots.appointments.stats-exclusion.update', $appointment),
            'global_plus_update_url' => route('manager.lots.appointments.global-plus.update', $appointment),
            'global_plus_references_url' => route('manager.lots.appointments.global-plus.references', $appointment),
            'global_plus_store_url' => route('manager.lots.appointments.global-plus.store', $appointment),
            'global_plus_documents_sync_url' => route('manager.lots.appointments.global-plus.documents.sync', $appointment),
            'reset_processing_url' => route('manager.lots.appointments.reset-processing', $appointment),
            'post_visit_url' => $operation ? route('v2.dossiers.show', $operation->dossier_id).'#documents' : null,
            'inspected_on' => $operation?->inspected_on?->format('d/m/Y'),
            'report_url' => $report && $report->document_type === 'report' && (int) $report->dossier_id === (int) $operation->dossier_id
                ? route('v2.documents.download', [$report, 'preview' => 1]) : null,
            'post_visit_status' => $operation ? DossierStatusCatalog::describe($operation->legacy_status)['label'] : null,
            'dossier_status' => config('crm.v2_enabled') ? LotDossierStatus::forRow($appointment) : null,
            'post_visit_outcome' => PostVisitWorkflow::OUTCOMES[$operation?->internalReportOutcome()] ?? null,
            'post_visit_validation' => $operation?->control_validated_at ? 'validé' : 'à valider',
            'documents_upload_url' => route('manager.lots.appointments.documents.store', $appointment),
            'external_reference' => $appointment->external_reference,
            'row_number' => $appointment->row_number,
            'engagement_date' => $appointment->engagement_date,
            'variant_name' => $appointment->service_name,
            'source' => $appointment->source ?: $lot->source,
            'customer_name' => $appointment->customer_name,
            'company_name' => $appointment->company_name,
            'site_name' => $appointment->site_name,
            'installer_name' => $appointment->installer_name,
            'installer_siren' => $appointment->installer_siren,
            'internal_reference' => $appointment->internalReference(),
            'customer_email' => $appointment->customer_email,
            'beneficiary_address' => $appointment->beneficiary_address,
            'beneficiary_postal_code' => $appointment->beneficiary_postal_code,
            'beneficiary_city' => $appointment->beneficiary_city,
            'customer_first_name' => $appointment->customer_first_name,
            'customer_last_name' => $appointment->customer_last_name,
            'customer_phone' => $appointment->customer_phone,
            'address' => $appointment->address,
            'postal_code' => $appointment->postal_code ?: ($rawPayload['postal_code'] ?? null),
            'city' => $appointment->city ?: ($rawPayload['city'] ?? null),
            'department_code' => $appointment->department_code,
            'latitude' => $appointment->latitude,
            'longitude' => $appointment->longitude,
            'service_id' => $appointment->service_id ?: $lot->service_id,
            'service_label' => $appointment->service
                ? $appointment->service->display_type.' - '.$appointment->service->name
                : ($lot->service ? $lot->service->display_type.' - '.$lot->service->name : null),
            'comment' => $appointment->comment,
            'status' => $appointment->status,
            'status_label' => $appointment->statusLabel(),
            'processing_mode' => $appointment->processing_mode,
            'contact_satisfaction' => $appointment->contact_satisfaction,
            'contact_comment' => $appointment->contact_comment,
            'contact_processed_at' => $appointment->contact_processed_at,
            'contact_processed_by_name' => $appointment->contactProcessor?->full_name,
            'physical_satisfaction' => $appointment->physical_satisfaction,
            'physical_satisfaction_synced_at' => $appointment->physical_satisfaction_synced_at,
            'unsuccessful_visits_count' => $appointment->unsuccessful_visits_count ?? 0,
            'added_to_global_plus' => (bool) $appointment->added_to_global_plus,
            'global_plus_demand_id' => $appointment->global_plus_demand_id,
            'global_plus_intervention_id' => $appointment->global_plus_intervention_id,
            'global_plus_status' => $appointment->global_plus_status,
            'global_plus_processing' => GlobalPlusAppointmentService::isProcessing($appointment),
            'can_mark_global_plus_manual' => GlobalPlusAppointmentService::canMarkManual($appointment),
            'global_plus_status_url' => route('manager.lots.appointments.global-plus.status', $appointment),
            'global_plus_status_label' => $this->globalPlusStatusLabel($appointment),
            'global_plus_created_at' => $appointment->global_plus_created_at,
            'global_plus_synced_at' => $appointment->global_plus_synced_at,
            'global_plus_error_message' => $appointment->global_plus_error_message,
            'can_create_global_plus' => $this->canCreateGlobalPlusDemand($appointment),
            'can_sync_global_plus_documents' => filled($appointment->global_plus_demand_id) && $appointment->global_plus_status !== GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY,
            'excluded_from_lot_stats' => (bool) $appointment->excluded_from_lot_stats,
            'excluded_from_lot_stats_at' => $appointment->excluded_from_lot_stats_at,
            'excluded_from_lot_stats_by_name' => $appointment->statsExcluder?->full_name,
            'appointment_id' => $appointment->appointment_id,
            'is_placed' => $this->isPlacedLotAppointment($appointment),
            'is_contact_processed' => $this->isContactProcessedLotAppointment($appointment),
            'can_update_visits' => $this->canUpdateLotAppointmentVisits($appointment),
            'can_reset_processing' => $this->canResetLotAppointmentProcessing($appointment),
            'placed_at' => $appointment->appointment?->starts_at,
            'placed_technician_name' => $appointment->appointment?->technician?->full_name_with_departments,
            'placed_service_label' => $appointment->appointment?->service
                ? $appointment->appointment->service->display_type.' - '.$appointment->appointment->service->name
                : null,
            'tracking_url' => $this->trackingUrlForLotAppointment($appointment, 'manager.appointments'),
            'ai_confidence' => $appointment->ai_confidence,
            'ai_warnings' => $appointment->ai_warnings ?? [],
            'documents' => $appointment->relationLoaded('documents')
                ? $appointment->documents
                    ->sortByDesc('created_at')
                    ->map(fn (LotAppointmentDocument $document): array => $this->serializeLotAppointmentDocument($document))
                    ->values()
                    ->all()
                : [],
            'documents_count' => $appointment->relationLoaded('documents') ? $appointment->documents->count() : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLotAppointmentDocument(LotAppointmentDocument $document): array
    {
        $audience = config('crm.v2_enabled') ? ContentAudience::key(
            ! $document->is_private && (bool) $document->client_visible,
            ! $document->is_private && (bool) $document->delegataire_visible,
        ) : null;

        return [
            'id' => $document->id,
            'name' => $document->name,
            'original_name' => $document->original_name,
            'mime' => $document->mime,
            'size' => $document->size,
            'size_label' => $this->humanFileSize((int) $document->size),
            'is_private' => (bool) $document->is_private,
            'audience' => $audience,
            'visibility_label' => $audience === 'shared' ? 'Public · Client et délégataire'
                : ($audience ? ContentAudience::LABELS[$audience] : ($document->is_private ? 'Privé' : 'Public')),
            'status' => $document->status,
            'status_label' => $document->statusLabel(),
            'error_message' => $document->error_message,
            'pushed_at' => $document->pushed_at,
            'uploaded_by_name' => $document->uploader?->full_name,
            'created_at' => $document->created_at,
            'remote_document' => $document->remote_document,
            'global_plus_pushed_at' => $document->global_plus_pushed_at,
            'global_plus_remote_document' => $document->global_plus_remote_document,
            'global_plus_error_message' => $document->global_plus_error_message,
            'remote_url' => is_array($document->remote_document) ? ($document->remote_document['url'] ?? null) : null,
            'can_update' => ! in_array($document->status, [LotAppointmentDocument::STATUS_QUEUED, LotAppointmentDocument::STATUS_UPLOADED], true),
            'can_delete' => ! in_array($document->status, [LotAppointmentDocument::STATUS_QUEUED, LotAppointmentDocument::STATUS_UPLOADED], true),
            'update_url' => route('manager.lots.appointments.documents.update', $document),
            'delete_url' => route('manager.lots.appointments.documents.destroy', $document),
        ];
    }

    private function humanFileSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 o';
        }

        $units = ['o', 'Ko', 'Mo', 'Go'];
        $index = 0;
        $size = (float) $bytes;

        while ($size >= 1024 && $index < count($units) - 1) {
            $size /= 1024;
            $index++;
        }

        return number_format($size, $index === 0 ? 0 : 1, ',', ' ').' '.$units[$index];
    }

    /**
     * @return array<int, string>
     */
    private function queueLotAppointmentDocumentUploadIfPossible(LotAppointmentDocument $document): array
    {
        $document->loadMissing('lotAppointment.appointment', 'appointment');

        $appointment = $document->appointment ?: $document->lotAppointment?->appointment;
        $queuedTargets = [];

        if (! config('crm.v2_enabled') && $appointment && $appointment->external_source === CoffracAppointmentService::SOURCE && filled($appointment->external_reference)) {
            $document->update([
                'appointment_id' => $appointment->id,
                'status' => LotAppointmentDocument::STATUS_QUEUED,
                'error_message' => null,
            ]);

            PushLotAppointmentDocumentToCoffracJob::dispatch($document->id)->afterCommit();
            $queuedTargets[] = 'coffrac';
        }

        if ($document->lotAppointment && filled($document->lotAppointment->global_plus_demand_id)
            && $document->lotAppointment->global_plus_status !== GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY) {
            $document->update([
                'global_plus_error_message' => null,
            ]);

            SyncLotAppointmentDocumentsToGlobalPlusJob::dispatch($document->lotAppointment->id)->afterCommit();
            $queuedTargets[] = 'global_plus';
        }

        return $queuedTargets;
    }

    /**
     * @param  array<int, string>  $queuedTargets
     */
    private function documentUploadMessage(array $queuedTargets): string
    {
        $queuedTargets = array_unique($queuedTargets);

        return match (true) {
            in_array('coffrac', $queuedTargets, true) && in_array('global_plus', $queuedTargets, true) => 'Document ajouté. Envoi vers Cofrac et Global+ en arrière-plan.',
            in_array('coffrac', $queuedTargets, true) => 'Document ajouté. Envoi vers Cofrac en arrière-plan.',
            in_array('global_plus', $queuedTargets, true) => 'Document ajouté. Synchronisation Global+ en arrière-plan.',
            default => 'Document ajouté au dossier du lot.',
        };
    }

    private function canCreateGlobalPlusDemand(LotAppointment $appointment): bool
    {
        return $appointment->hasGlobalPlusSlot()
            && ! GlobalPlusAppointmentService::isProcessing($appointment)
            && ! in_array($appointment->global_plus_status, [GlobalPlusAppointmentService::STATUS_CREATION_UNCERTAIN, GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY], true)
            && (! filled($appointment->global_plus_demand_id) || $appointment->global_plus_status === GlobalPlusAppointmentService::STATUS_APPOINTMENT_FAILED);
    }

    private function globalPlusStatusLabel(LotAppointment $appointment): string
    {
        if ($appointment->global_plus_status === GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY) {
            return 'Ajouté à la main';
        }
        if (GlobalPlusAppointmentService::isProcessing($appointment)) {
            return $appointment->global_plus_status === GlobalPlusAppointmentService::STATUS_CREATION_PENDING
                ? 'Création Global+ en attente / en cours' : 'Dossier créé, affectation en cours';
        }
        if ($appointment->global_plus_status === GlobalPlusAppointmentService::STATUS_CREATION_UNCERTAIN) {
            return 'Création à vérifier avec Global+';
        }
        if (filled($appointment->global_plus_demand_id)) {
            return match ($appointment->global_plus_status) {
                GlobalPlusAppointmentService::STATUS_DOCUMENTS_SYNCED => 'Créé, documents synchronisés',
                GlobalPlusAppointmentService::STATUS_DOCUMENTS_FAILED => 'Créé, erreur documents',
                GlobalPlusAppointmentService::STATUS_APPOINTMENT_FAILED => 'Créé, technicien non confirmé',
                GlobalPlusAppointmentService::STATUS_APPOINTMENT_SENT => 'Affectation envoyée, non vérifiée',
                default => 'Créé dans Global+',
            };
        }

        if ($appointment->global_plus_status === GlobalPlusAppointmentService::STATUS_FAILED) {
            return 'Erreur Global+';
        }

        if ($appointment->added_to_global_plus) {
            return 'Marqué localement';
        }

        return 'Non créé';
    }

    /**
     * @return array{color:string,background:string}
     */
    private function statusMeta(string $status): array
    {
        return match (Lot::normalizedStatus($status)) {
            Lot::STATUS_TO_INVOICE => ['color' => '#b45309', 'background' => '#fef3c7'],
            Lot::STATUS_ARCHIVED => ['color' => '#15803d', 'background' => '#dcfce7'],
            default => ['color' => '#1d4ed8', 'background' => '#dbeafe'],
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lots
     * @return array<int, array{status:string,label:string,count:int,percentage:int,color:string,background:string}>
     */
    private function lotStatusWidgets(array $counts): array
    {
        $total = max(1, array_sum($counts));

        return collect([
            Lot::STATUS_IN_PROGRESS => 'Lots en cours',
            Lot::STATUS_TO_INVOICE => 'Lots à facturer',
            Lot::STATUS_ARCHIVED => 'Lots archivés',
        ])
            ->map(function (string $label, string $status) use ($counts, $total): array {
                $count = $counts[$status] ?? 0;
                $meta = $this->statusMeta($status);

                return [
                    'status' => $status,
                    'label' => $label,
                    'count' => $count,
                    'percentage' => (int) round(($count / $total) * 100),
                    'color' => $meta['color'],
                    'background' => $meta['background'],
                ];
            })
            ->values()
            ->all();
    }

    private function canAccess(Request $request): bool
    {
        $user = $request->user();

        return (bool) $user && ($user->admin || $user->role === 0);
    }

    private function canForceDeleteStartedLots(Request $request): bool
    {
        return (bool) $request->user()?->admin;
    }

    private function isPlacedLotAppointment(LotAppointment $appointment): bool
    {
        return $appointment->appointment_id !== null || $appointment->status === LotAppointment::STATUS_PLACED;
    }

    private function isPhysicalProcessedLotAppointment(LotAppointment $appointment): bool
    {
        if ($appointment->processing_mode === LotAppointment::PROCESSING_MODE_CONTACT) {
            return false;
        }

        return $appointment->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL
            || $this->isPlacedLotAppointment($appointment)
            || $appointment->physical_satisfaction !== null
            || $appointment->physical_satisfaction_synced_at !== null;
    }

    private function isContactProcessedLotAppointment(LotAppointment $appointment): bool
    {
        if ($appointment->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL) {
            return false;
        }

        return $appointment->processing_mode === LotAppointment::PROCESSING_MODE_CONTACT
            || $appointment->status === LotAppointment::STATUS_CONTACT_PROCESSED
            || $appointment->contact_satisfaction !== null;
    }

    private function isExcludedFromLotStats(LotAppointment $appointment): bool
    {
        return (bool) $appointment->excluded_from_lot_stats;
    }

    private function isPlaceableLotAppointment(LotAppointment $appointment): bool
    {
        return ! $this->isExcludedFromLotStats($appointment)
            && ! $this->isPlacedLotAppointment($appointment)
            && ! $this->isContactProcessedLotAppointment($appointment)
            && in_array($appointment->status, $this->placeableLotAppointmentStatuses(), true);
    }

    /**
     * @return array<int, string>
     */
    private function placeableLotAppointmentStatuses(): array
    {
        return [
            LotAppointment::STATUS_PENDING,
            LotAppointment::STATUS_NEEDS_REVIEW,
            LotAppointment::STATUS_NOT_PLACED,
        ];
    }

    private function canResetLotAppointmentProcessing(LotAppointment $appointment): bool
    {
        if (config('crm.v2_enabled') && $appointment->appointment?->dossierOperation?->inspected_on) {
            return false;
        }

        return $this->isPlacedLotAppointment($appointment)
            || $this->isContactProcessedLotAppointment($appointment)
            || $appointment->processing_mode !== null
            || $appointment->contact_processed_at !== null
            || $appointment->physical_satisfaction !== null
            || $appointment->physical_satisfaction_synced_at !== null;
    }

    private function canUpdateLotAppointmentVisits(LotAppointment $appointment): bool
    {
        return $this->isPlacedLotAppointment($appointment)
            || $appointment->status === LotAppointment::STATUS_NOT_PLACED
            || $appointment->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL
            || $appointment->physical_satisfaction !== null
            || $appointment->physical_satisfaction_synced_at !== null;
    }

    private function refreshLotStatus(?Lot $lot): void
    {
        app(LotStatusService::class)->refresh($lot);
    }

    private function trackingUrlForLotAppointment(LotAppointment $lotAppointment, string $routeName): ?string
    {
        $appointment = $lotAppointment->appointment;

        if (! $appointment) {
            return null;
        }

        return route($routeName, array_filter([
            'technician_id' => $appointment->technician_id,
            'appointment_id' => $appointment->id,
            'date' => $appointment->starts_at?->toDateString(),
        ], fn ($value): bool => $value !== null && $value !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePreview(LotImportPreview $preview): array
    {
        $preview->loadMissing([
            'service:id,type,name,average_duration_minutes',
            'coffracServiceAlias:id,service_id,source,external_name',
        ]);

        $payload = $preview->payload ?? [];
        $appointments = collect($payload['appointments'] ?? [])
            ->values()
            ->map(function (array $appointment, int $index) use ($preview): array {
                $rowNumber = (int) ($appointment['row_number'] ?? 0);
                $appointment['preview_key'] = LotImportPreview::appointmentPayloadKey($appointment, $index);
                $appointment['blocking_warnings'] = LotImportLocation::blockingWarnings($appointment);
                $appointment['geocoding_mode'] = LotImportLocation::acceptedMode($appointment) ?? 'address';
                $appointment['geocoding_auto_city'] = LotImportLocation::automaticCity($appointment);

                if ($rowNumber > 0 && $preview->status === LotImportPreview::STATUS_COMPLETED) {
                    $appointment['update_url'] = route('manager.lots.imports.rows.update', [$preview, $rowNumber]);
                }

                return $appointment;
            })
            ->all();
        $rejectedRows = collect($payload['rejected_rows'] ?? [])->values()->all();

        return [
            'uuid' => $preview->uuid,
            'status' => $preview->status,
            'progress' => $preview->progress,
            'stage' => $preview->stage,
            'error_message' => $preview->error_message,
            'type' => $preview->type,
            'type_label' => Lot::types()[$preview->type] ?? $preview->type,
            'service_id' => $preview->service_id,
            'service_label' => $preview->service
                ? $preview->service->display_type.' - '.$preview->service->name
                : null,
            'coffrac_service_alias_id' => $preview->coffrac_service_alias_id,
            'coffrac_service_alias_label' => $preview->coffracServiceAlias?->external_name,
            'sampling_percentage' => $preview->sampling_percentage,
            'physical_sampling_percentage' => $preview->physical_sampling_percentage,
            'contact_sampling_percentage' => $preview->contact_sampling_percentage,
            'delegataire' => $preview->delegataire,
            'received_at' => $preview->received_at?->format('Y-m-d'),
            'total_rows' => $preview->total_rows,
            'normalized_rows' => $preview->normalized_rows,
            'rejected_rows' => $preview->rejected_rows,
            'summary' => $payload['summary'] ?? null,
            'appointments' => $preview->status === LotImportPreview::STATUS_COMPLETED ? $appointments : [],
            'rejected' => $preview->status === LotImportPreview::STATUS_COMPLETED ? $rejectedRows : [],
            'status_url' => route('manager.lots.imports.show', $preview),
            'confirm_url' => route('manager.lots.imports.confirm', $preview),
            'retry_url' => route('manager.lots.imports.retry', $preview),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function activeImportPreview(Request $request): ?array
    {
        $preview = LotImportPreview::query()
            ->where('created_by', $request->user()->id)
            ->whereIn('status', [
                LotImportPreview::STATUS_PENDING,
                LotImportPreview::STATUS_PROCESSING,
            ])
            ->latest()
            ->first();

        return $preview ? $this->serializePreview($preview) : null;
    }
}
