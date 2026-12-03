<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Jobs\SyncCoffracAppointmentsJob;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalServiceAlias;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\MailTemplate;
use App\Models\Service;
use App\Models\TechnicianAbsence;
use App\Models\TechnicianDailyRouteMetric;
use App\Models\User;
use App\Services\AppointmentDocumentSerializer;
use App\Services\AppointmentMailTemplateData;
use App\Services\AppointmentTechnicianMailService;
use App\Services\CoffracAppointmentService;
use App\Services\Crm\AppointmentComments;
use App\Services\Crm\AppointmentConfirmation;
use App\Services\Crm\AppointmentDateTime;
use App\Services\Crm\AppointmentProblemReport;
use App\Services\Crm\AppointmentSlotAvailability;
use App\Services\Crm\DossierBooking;
use App\Services\Crm\DossierLocation;
use App\Services\Crm\DossierMapPreview;
use App\Services\Crm\LinkedLotBooking;
use App\Services\Crm\LotDossierStatus;
use App\Services\Crm\LotDossiers;
use App\Services\Crm\NativeAppointmentPlacement;
use App\Services\ExternalAppointmentSourceRegistry;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusAppointmentService;
use App\Services\LotAutoCompletionCalculator;
use App\Services\LotBookingQueue;
use App\Services\LotImportLocation;
use App\Services\LotStatusService;
use App\Services\MapboxDrivingRouteService;
use App\Services\Mymar\MymarBookingPlanning;
use App\Services\Mymar\MymarCalendarFeed;
use App\Services\Mymar\MymarSlotGuard;
use App\Services\PlanningAddressGeocoder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class PlannerBookingController extends Controller
{
    private const CRM_APPOINTMENT_LIST_LIMIT = 300;

    private const APPOINTMENT_TRANSITION_MARGIN_MINUTES = 10;

    private const BREAK_WINDOW_START = '11:00';

    private const BREAK_WINDOW_END = '14:00';

    public function index(
        Request $request,
        CoffracAppointmentService $coffracAppointments,
        LotAutoCompletionCalculator $autoCompletion
    ): View {
        abort_unless($this->canAccess($request), 403);

        $isReplacementMode = $request->routeIs('planner.appointments.modify', 'manager.appointments.modify')
            || $request->filled('replace_appointment_id') || $request->filled('mymar_rdv_id') || str_starts_with((string) $request->query('crm_appointment_id'), 'rebook-');
        $isManagerRoute = $request->routeIs('manager.*');
        $services = Service::query()->catalog()
            ->with(['externalAliases' => fn ($query) => $query
                ->where('source', CoffracAppointmentService::SOURCE)
                ->orderBy('external_name')])
            ->orderBy('type')
            ->orderBy('name')
            ->get(['id', 'type', 'name', 'average_duration_minutes']);
        $mailTemplates = MailTemplate::query()
            ->with('sender:id,name,logo_path,is_active')
            ->where('is_active', true)
            ->when(! config('crm.v2_enabled'), fn ($query) => $query->whereHas('sender', fn ($sender) => $sender->where('is_active', true)))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'mail_sender_id', 'subject', 'markdown_body', 'logo_path']);
        $bookingMailTemplates = $mailTemplates
            ->map(fn (MailTemplate $template): array => [
                'id' => $template->id,
                'name' => $template->name,
                'mail_sender_id' => config('crm.v2_enabled') ? null : $template->mail_sender_id,
                'sender_name' => config('crm.v2_enabled') ? null : $template->sender?->name,
                'subject' => $template->subject,
                'markdown_body' => $template->markdown_body,
                'logo_url' => $template->logo_url,
            ])
            ->values();
        $bookingConnectorsEnabled = ! config('crm.v2_enabled') && ! $isReplacementMode;
        $coffracPending = $isReplacementMode ? ['appointments' => collect(), 'status' => null] : ($bookingConnectorsEnabled
            ? $coffracAppointments->pendingWithStatus(self::CRM_APPOINTMENT_LIST_LIMIT)
            : ['appointments' => app(DossierBooking::class)->pending($request->user()), 'status' => null]);
        $externalAppointmentSources = $bookingConnectorsEnabled
            ? $this->externalAppointmentSources($coffracPending['status'])
            : [];

        $lotRequests = $isReplacementMode ? collect() : $this->lotAppointmentRequests($request, $autoCompletion);

        return view('planner.book', [
            'crmAppointments' => $coffracPending['appointments'],
            'coffracApiStatus' => $coffracPending['status'],
            'externalAppointmentSources' => $externalAppointmentSources,
            'bookingConnectorsEnabled' => $bookingConnectorsEnabled,
            'initialMymarRdvId' => $request->integer('mymar_rdv_id') ?: null,
            'initialLotAppointmentId' => config('crm.v2_enabled') && ! $isReplacementMode
                ? ($request->integer('lot_appointment_id') ?: null) : null,
            'lotRequests' => $lotRequests,
            'lotQueueExplanations' => ! $isReplacementMode && $lotRequests->total() === 0
                ? app(LotBookingQueue::class)->explainMissing(trim((string) $request->query('lot_q', ''))) : collect(),
            'initialCrmAppointmentId' => $request->query('crm_appointment_id'),
            'initialReplaceAppointmentId' => $request->query('replace_appointment_id') ?: $request->query('appointment_id'),
            'bookingMode' => $isReplacementMode ? 'replace' : 'create',
            'bookingSection' => $isManagerRoute ? 'Gérant' : 'Planning',
            'bookingTitle' => $isReplacementMode ? 'Modifier un RDV' : 'Prise de RDV',
            'bookingSubtitle' => $isReplacementMode
                ? 'Recherche un RDV existant, consulte son détail ou relance un workflow complet de replacement.'
                : 'Sélectionne un RDV à placer, un dossier de lot ou saisis un RDV manuel pour identifier les techniciens éligibles.',
            'replaceSearchUrl' => route($isManagerRoute ? 'manager.appointments.search' : 'planner.tracking.search'),
            'replacementPageUrl' => route($isManagerRoute ? 'manager.appointments.modify' : 'planner.appointments.modify'),
            'bookingTrackingUrl' => route($isManagerRoute ? 'manager.appointments' : 'planner.tracking'),
            'mapboxToken' => config('services.mapbox.token'),
            'coffracProblemTypes' => $coffracAppointments->problemTypes(allowRemote: $bookingConnectorsEnabled),
            'services' => $services,
            'mailTemplates' => $mailTemplates,
            'bookingMailTemplates' => $bookingMailTemplates,
            'bookingServices' => $services
                ->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'type' => $service->type,
                    'name' => $service->name,
                    'average_duration_minutes' => $service->average_duration_minutes,
                    'coffrac_aliases' => (config('crm.v2_enabled') ? collect() : $service->externalAliases)
                        ->map(fn (ExternalServiceAlias $alias): array => [
                            'id' => $alias->id,
                            'label' => $alias->external_name,
                        ])
                        ->values(),
                ])
                ->values(),
        ]);
    }

    public function analyze(
        Request $request,
        CoffracAppointmentService $coffracAppointments,
        MapboxDrivingRouteService $drivingRoutes
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate($this->appointmentRequestRules());

        $crmAppointment = $this->resolveRequestedAppointment($payload, $coffracAppointments);

        abort_if(! $crmAppointment, 404, 'Demande de rendez-vous introuvable.');

        $crmAppointment = DossierLocation::planningRequest($crmAppointment);
        if (! DossierLocation::manualPlanningAvailable($crmAppointment)
            && DossierLocation::point($crmAppointment['latitude'] ?? null, $crmAppointment['longitude'] ?? null) === null) {
            throw ValidationException::withMessages([
                'crm_appointment_id' => 'Coordonnées GPS absentes pour ce RDV. Ouvre le détail du RDV, corrige l’adresse puis relance le géocodage Mapbox.',
            ]);
        }

        $technicians = $this->ensureReplacementTechnician(
            $this->eligibleTechnicians($crmAppointment, $drivingRoutes),
            $crmAppointment,
            $drivingRoutes
        );
        $technicianIds = $technicians->pluck('id');
        $calendarStart = now(AppointmentDateTime::TIMEZONE)->startOfWeek();
        $calendarEnd = now(AppointmentDateTime::TIMEZONE)->addWeeks(8)->endOfWeek();
        $preferredStartsAt = $this->preferredStartsAt($crmAppointment);

        if ($preferredStartsAt) {
            $preferredWeekStart = $preferredStartsAt->copy()->startOfWeek();
            $preferredWeekEnd = $preferredStartsAt->copy()->endOfWeek();

            if ($preferredWeekStart->lt($calendarStart)) {
                $calendarStart = $preferredWeekStart;
            }

            if ($preferredWeekEnd->gt($calendarEnd)) {
                $calendarEnd = $preferredWeekEnd;
            }
        }

        $this->loadAbsencesForTechnicians($technicians, $calendarStart, $calendarEnd);
        $appointments = $this->appointmentsForTechnicians($technicianIds, $calendarStart, $calendarEnd);
        $replacementAppointmentId = $this->replacementAppointmentId($crmAppointment);
        $appointmentsForSuggestions = $this->appointmentsWithoutReplacement($appointments, $replacementAppointmentId);

        $mymar = app(MymarCalendarFeed::class)->window($technicianIds->all(), $calendarStart, $calendarEnd);

        return response()->json([
            'crm_appointment' => $crmAppointment,
            'filters' => [
                'department_code' => $crmAppointment['department_code'],
                'service_required' => $crmAppointment['service'] !== null,
                'preferred_starts_at' => $crmAppointment['preferred_starts_at'] ?? null,
                'source' => $crmAppointment['source'],
                'is_manual' => (bool) ($crmAppointment['is_manual'] ?? false),
                'is_lot' => (bool) ($crmAppointment['is_lot'] ?? false),
            ],
            'technicians' => $this->serializeTechnicians($technicians),
            'events' => $this->calendarEvents($appointments, $replacementAppointmentId)->concat($mymar['events'])->values(),
            'mymar' => array_diff_key($mymar, ['events' => true]),
            'suggestions' => app(MymarSlotGuard::class)->filterSuggestions($this->buildSlotSuggestions($technicians, $appointmentsForSuggestions, $crmAppointment, $drivingRoutes), $crmAppointment['mymar_rdv_id'] ?? null),
            'calendar_range' => [
                'start' => $calendarStart->toDateString(),
                'end' => $calendarEnd->toDateString(),
            ],
        ]);
    }

    public function refreshCrmAppointments(
        Request $request,
        CoffracAppointmentService $coffracAppointments
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);
        abort_if(config('crm.v2_enabled'), 410, 'La collecte par connecteur est désactivée en V2.');

        if ($coffracAppointments->isConfigured()) {
            $coffracAppointments->markSyncQueued('Récupération des RDV à placer Cofrac lancée en arrière-plan...', [
                'mode' => CoffracAppointmentService::REMOTE_STATUS_PENDING,
                'remote_status' => CoffracAppointmentService::REMOTE_STATUS_PENDING,
            ]);
            SyncCoffracAppointmentsJob::dispatch(false, CoffracAppointmentService::REMOTE_STATUS_PENDING);
        }

        $coffracPending = $coffracAppointments->pendingWithStatus(0);

        return response()->json([
            'sync_queued' => $coffracAppointments->isConfigured(),
            'message' => $coffracAppointments->isConfigured()
                ? 'Récupération des RDV à placer Cofrac lancée. Les rendez-vous affichés correspondent aux dernières données déjà récupérées.'
                : 'API Cofrac non configurée.',
            'appointments' => [],
            'coffrac_api_status' => $coffracPending['status'],
            'external_sources' => $this->externalAppointmentSources($coffracPending['status']),
        ]);
    }

    public function crmAppointments(
        Request $request,
        CoffracAppointmentService $coffracAppointments
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        if (config('crm.v2_enabled')) {
            return response()->json([
                'appointments' => app(DossierBooking::class)->pending($request->user()),
                'coffrac_api_status' => null,
                'external_sources' => [],
            ]);
        }

        $coffracPending = $coffracAppointments->pendingWithStatus(self::CRM_APPOINTMENT_LIST_LIMIT, shuffle: true);

        return response()->json([
            'appointments' => $coffracPending['appointments'],
            'coffrac_api_status' => $coffracPending['status'],
            'external_sources' => $this->externalAppointmentSources($coffracPending['status']),
        ]);
    }

    public function updateCrmAppointment(
        Request $request,
        string $crmAppointmentId,
        CoffracAppointmentService $coffracAppointments
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            'service_id' => [
                'nullable',
                'integer',
                Rule::exists('services', 'id'),
            ],
            'address' => ['sometimes', 'required', 'string', 'max:500'],
            'comment' => ['nullable', 'string', 'max:5000'],
        ]);

        if (config('crm.v2_enabled')) {
            return $this->nativeBookingResponse($request, app(DossierBooking::class)->update($request->user(), $crmAppointmentId, $payload), 'Dossier mis à jour.');
        }

        try {
            $appointment = $coffracAppointments->updatePendingAppointment($crmAppointmentId, $payload);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'address' => $exception->getMessage(),
            ]);
        }

        abort_if(! $appointment, 404, 'Demande de rendez-vous Cofrac introuvable.');

        $coffracPending = $coffracAppointments->pendingWithStatus(self::CRM_APPOINTMENT_LIST_LIMIT);

        return response()->json([
            'message' => 'RDV externe mis à jour.',
            'appointment' => $appointment,
            'appointments' => $coffracPending['appointments'],
            'coffrac_api_status' => $coffracPending['status'],
            'external_sources' => $this->externalAppointmentSources($coffracPending['status']),
        ]);
    }

    public function refreshCrmAppointment(
        Request $request,
        string $crmAppointmentId,
        CoffracAppointmentService $coffracAppointments
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        if (config('crm.v2_enabled')) {
            $appointment = app(DossierBooking::class)->find($request->user(), $crmAppointmentId);
            abort_unless($appointment, 404, 'Ce dossier n’est plus à placer.');

            return $this->nativeBookingResponse($request, $appointment, 'Dossier actualisé.');
        }

        try {
            $appointment = $coffracAppointments->refreshPendingAppointment($crmAppointmentId);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'crm_appointment_id' => $exception->getMessage(),
            ]);
        }

        abort_if(! $appointment, 404, 'Demande de rendez-vous Cofrac introuvable.');

        $coffracPending = $coffracAppointments->pendingWithStatus(self::CRM_APPOINTMENT_LIST_LIMIT);

        return response()->json([
            'message' => 'Dossier Cofrac mis à jour.',
            'appointment' => $appointment,
            'appointments' => $coffracPending['appointments'],
            'coffrac_api_status' => $coffracPending['status'],
            'external_sources' => $this->externalAppointmentSources($coffracPending['status']),
        ]);
    }

    public function markCrmAppointmentProblem(
        Request $request,
        string $crmAppointmentId,
        CoffracAppointmentService $coffracAppointments
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate($this->problemReportRules($coffracAppointments));
        if (config('crm.v2_enabled')) {
            $payload = AppointmentProblemReport::fromRequest($request, $payload);
        }

        if (config('crm.v2_enabled')) {
            return $this->nativeBookingResponse($request, app(DossierBooking::class)->markProblem($request->user(), $crmAppointmentId, $payload), 'Dossier passé en problème rendez-vous.');
        }

        try {
            $appointment = $coffracAppointments->markPendingAppointmentProblem($crmAppointmentId, $payload);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'comment' => $exception->getMessage(),
            ]);
        }

        abort_if(! $appointment, 404, 'Demande de rendez-vous Cofrac introuvable.');

        $coffracPending = $coffracAppointments->pendingWithStatus(self::CRM_APPOINTMENT_LIST_LIMIT);

        return response()->json([
            'message' => 'Problème RDV déclaré dans Cofrac.',
            'appointment' => $appointment,
            'appointments' => $coffracPending['appointments'],
            'coffrac_api_status' => $coffracPending['status'],
            'external_sources' => $this->externalAppointmentSources($coffracPending['status']),
        ]);
    }

    public function searchTechnicians(
        Request $request,
        CoffracAppointmentService $coffracAppointments,
        MapboxDrivingRouteService $drivingRoutes
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            ...$this->appointmentRequestRules(),
            'query' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $crmAppointment = $this->resolveRequestedAppointment($payload, $coffracAppointments);
        abort_if(! $crmAppointment, 404, 'Demande de rendez-vous introuvable.');

        $crmAppointment = DossierLocation::planningRequest($crmAppointment);
        $technicians = $this->searchTechniciansForAppointment(
            $crmAppointment,
            trim($payload['query']),
            $drivingRoutes,
        );
        $this->loadAbsencesForTechnicians($technicians, now()->copy()->startOfDay(), now()->copy()->addWeeks(8)->endOfWeek());

        return response()->json([
            'technicians' => $this->serializeTechnicians($technicians),
        ]);
    }

    public function calendarWindow(
        Request $request,
        CoffracAppointmentService $coffracAppointments,
        MapboxDrivingRouteService $drivingRoutes
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            ...$this->appointmentRequestRules(),
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after:start'],
            'technician_ids' => ['nullable', 'array', 'max:200'],
            'technician_ids.*' => [
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 2)->where('admin', false)),
            ],
        ]);

        $crmAppointment = $this->resolveRequestedAppointment($payload, $coffracAppointments);
        abort_if(! $crmAppointment, 404, 'Demande de rendez-vous introuvable.');

        $crmAppointment = DossierLocation::planningRequest($crmAppointment);
        $windowStart = AppointmentDateTime::parse($payload['start'], 'start');
        $windowEnd = AppointmentDateTime::parse($payload['end'], 'end');
        $technicians = isset($payload['technician_ids'])
            ? $this->techniciansByIdsForAppointment($payload['technician_ids'], $crmAppointment, $drivingRoutes)
            : $this->eligibleTechnicians($crmAppointment, $drivingRoutes);
        $technicians = $this->ensureReplacementTechnician($technicians, $crmAppointment, $drivingRoutes);
        $this->loadAbsencesForTechnicians($technicians, $windowStart, $windowEnd);
        $appointments = $this->appointmentsForTechnicians($technicians->pluck('id'), $windowStart, $windowEnd);
        $replacementAppointmentId = $this->replacementAppointmentId($crmAppointment);
        $appointmentsForSuggestions = $this->appointmentsWithoutReplacement($appointments, $replacementAppointmentId);
        $mymar = app(MymarCalendarFeed::class)->window($technicians->pluck('id')->all(), $windowStart, $windowEnd);

        return response()->json([
            'technicians' => $this->serializeTechnicians($technicians),
            'events' => $this->calendarEvents($appointments, $replacementAppointmentId)->concat($mymar['events'])->values(),
            'mymar' => array_diff_key($mymar, ['events' => true]),
            'suggestions' => app(MymarSlotGuard::class)->filterSuggestions($this->buildSlotSuggestions(
                $technicians,
                $appointmentsForSuggestions,
                $crmAppointment,
                $drivingRoutes,
                $windowStart,
                $windowEnd,
            ), $crmAppointment['mymar_rdv_id'] ?? null),
            'calendar_range' => [
                'start' => $windowStart->toIso8601String(),
                'end' => $windowEnd->toIso8601String(),
            ],
        ]);
    }

    public function store(
        Request $request,
        CoffracAppointmentService $coffracAppointments,
        AppointmentTechnicianMailService $appointmentMails,
        AppointmentMailTemplateData $appointmentMailData,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate([
            ...$this->appointmentRequestRules(),
            'mymar_dossier_id' => ['prohibited'],
            'mymar_rdv_id' => ['prohibited'],
            'technician_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 2)->where('admin', false)),
            ],
            'starts_at' => ['required', 'date'],
            'duration_minutes' => ['required', 'integer', 'min:30', 'max:480'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'reschedule_context' => ['nullable', 'array:version,appointment_id,updated_at'],
            'force_placement' => ['sometimes', 'boolean', Rule::prohibitedIf(! config('crm.v2_enabled'))],
            'force_confirmed' => [Rule::excludeIf(! $request->boolean('force_placement')), 'required', 'accepted'],
        ]);

        $crmAppointment = $this->resolveRequestedAppointment($payload, $coffracAppointments);
        abort_if(! $crmAppointment, 404, 'Demande de rendez-vous introuvable.');
        if (isset($crmAppointment['reschedule_context'])) {
            $previous = Appointment::query()->find($payload['reschedule_context']['appointment_id'] ?? 0);
            $appointment = app(DossierBooking::class)->rebook($request->user(), $payload['crm_appointment_id'], $payload);
            if ($appointment->wasRecentlyCreated) {
                $appointmentMails->created($appointment);
            } elseif ($previous && $previous->technician_id !== $appointment->technician_id) {
                $appointmentMails->reassigned($appointment, $previous->technician_id);
            } else {
                $appointmentMails->detailsUpdated($appointment);
            }

            return response()->json([
                'message' => 'RDV replacé. Le dossier est en attente de visite.', 'appointment_id' => $appointment->id,
                'appointment' => ['id' => $appointment->id, 'start' => AppointmentDateTime::formatStored($appointment->starts_at),
                    'end' => AppointmentDateTime::formatStored($appointment->ends_at), 'duration_minutes' => $appointment->duration_minutes],
                'forced_placement' => (bool) ($payload['force_placement'] ?? false),
                'mail_recipient_email' => $appointmentMailData->defaultRecipientEmail($appointment), 'global_plus' => null,
                'linked_lot_offer' => $appointment->wasRecentlyCreated || $appointment->wasChanged(['starts_at', 'ends_at', 'technician_id', 'status'])
                    ? rescue(fn () => app(LinkedLotBooking::class)->offer($request->user(), $appointment, ! $appointment->wasRecentlyCreated)) : null,
            ]);
        }
        $crmAppointment = DossierLocation::planningRequest($crmAppointment);
        $replacementAppointment = ! empty($payload['replace_appointment_id'])
            ? Appointment::query()->findOrFail((int) $payload['replace_appointment_id'])
            : null;

        if (! $crmAppointment['service']) {
            $serviceErrorKey = match (true) {
                ! empty($payload['lot_appointment_id']) => 'lot_appointment_id',
                ! empty($payload['replace_appointment_id']) => 'replace_appointment_id',
                default => 'crm_service_id',
            };

            throw ValidationException::withMessages([
                $serviceErrorKey => 'Impossible de valider sans prestation renseignée.',
            ]);
        }

        if (! $this->technicianSupportsService((int) $payload['technician_id'], (int) $crmAppointment['service']['id'])) {
            throw ValidationException::withMessages([
                'technician_id' => 'Ce technicien ne réalise pas cette prestation.',
            ]);
        }

        $startsAt = AppointmentDateTime::parse($payload['starts_at']);
        $durationMinutes = (int) $payload['duration_minutes'];
        $endsAt = (clone $startsAt)->addMinutes($durationMinutes);
        AppointmentDateTime::assertStorableRange($startsAt, $endsAt);
        if (! config('crm.v2_enabled')) {
            $absence = $this->absenceOverlapForTechnician((int) $payload['technician_id'], $startsAt, $endsAt);

            if ($absence) {
                throw ValidationException::withMessages([
                    'technician_id' => 'Ce technicien est absent '.$this->absenceLabel($absence).'.',
                ]);
            }

            $hasOverlappingAppointment = Appointment::query()
                ->where('technician_id', (int) $payload['technician_id'])
                ->whereNull('deleted_at')
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->when($replacementAppointment, fn ($query) => $query->whereKeyNot($replacementAppointment->id))
                ->exists();

            if ($hasOverlappingAppointment) {
                throw ValidationException::withMessages([
                    'starts_at' => 'Ce technicien a déjà un RDV sur ce créneau.',
                ]);
            }
        }

        if (($crmAppointment['external_source'] ?? null) === CoffracAppointmentService::SOURCE
            && Appointment::query()
                ->where('external_source', CoffracAppointmentService::SOURCE)
                ->where('external_reference', (string) ($crmAppointment['external_reference'] ?? ''))
                ->when($replacementAppointment, fn ($query) => $query->whereKeyNot($replacementAppointment->id))
                ->exists()) {
            throw ValidationException::withMessages([
                'crm_appointment_id' => 'Ce RDV Cofrac a déjà été placé dans TechCalendar.',
            ]);
        }

        $previousTechnicianId = $replacementAppointment?->technician_id ? (int) $replacementAppointment->technician_id : null;
        $previousDate = $replacementAppointment?->starts_at?->toDateString();

        try {
            $appointment = DB::transaction(function () use (
                $coffracAppointments,
                $crmAppointment,
                $durationMinutes,
                $endsAt,
                $payload,
                $replacementAppointment,
                $request,
                $startsAt
            ): Appointment {
                $placementChecks = [];
                if (config('crm.v2_enabled')) {
                    // Serialize reservations of the same technician before checking the slot again.
                    $technician = User::query()->where('role', 2)->where('admin', false)->lockForUpdate()->findOrFail($payload['technician_id']);
                    if (! $this->technicianSupportsService($technician->id, (int) $crmAppointment['service']['id'])) {
                        throw ValidationException::withMessages(['technician_id' => 'Ce technicien ne réalise pas cette prestation.']);
                    }
                    $placementChecks = app(AppointmentSlotAvailability::class)->assertAvailable(
                        $technician, $startsAt, $endsAt, $crmAppointment, $replacementAppointment?->id, (bool) ($payload['force_placement'] ?? false),
                        DossierLocation::unlocatedPlanningConflicts($crmAppointment)
                    );
                    if ($replacementAppointment) {
                        $locked = Appointment::query()->lockForUpdate()->findOrFail($replacementAppointment->id);
                        if (! $locked->updated_at->equalTo($replacementAppointment->updated_at)) {
                            throw ValidationException::withMessages(['replace_appointment_id' => 'Ce RDV a changé. Rouvre sa fiche avant de le replacer.']);
                        }
                        $replacementAppointment = $locked;
                    }
                }
                $appointmentAttributes = [
                    'service_id' => $crmAppointment['service']['id'],
                    'technician_id' => $payload['technician_id'],
                    'customer_first_name' => $crmAppointment['first_name'],
                    'customer_last_name' => $crmAppointment['last_name'],
                    'customer_phone' => $crmAppointment['phone'],
                    'address' => $crmAppointment['address'],
                    'latitude' => $crmAppointment['latitude'],
                    'longitude' => $crmAppointment['longitude'],
                    'starts_at' => $startsAt,
                    'duration_minutes' => $durationMinutes,
                    'ends_at' => $endsAt,
                    'comment' => $payload['comment'] ?? null,
                    'status' => Appointment::STATUS_SCHEDULED,
                    'problem_reported_at' => null,
                    'external_source' => $crmAppointment['external_source'] ?? null,
                    'external_reference' => $crmAppointment['external_reference'] ?? null,
                    'external_payload' => $crmAppointment['external_payload'] ?? null,
                ];

                $notifyBeneficiary = true;
                if ($replacementAppointment) {
                    $replacementAppointment->fill($appointmentAttributes);
                    $notifyBeneficiary = AppointmentConfirmation::bookingChanged($replacementAppointment);
                    $replacementAppointment->save();
                    $appointment = $replacementAppointment->refresh();
                } else {
                    $appointment = Appointment::query()->create([
                        ...$appointmentAttributes,
                        'created_by' => $request->user()->id,
                    ]);
                }

                $lotAppointment = null;

                if (! $replacementAppointment && ! empty($payload['lot_appointment_id'])) {
                    $lotAppointment = LotAppointment::query()
                        ->with('lot')
                        ->where('excluded_from_lot_stats', false)
                        ->whereKey((int) $payload['lot_appointment_id'])
                        ->first();

                    if (! $lotAppointment) {
                        throw new RuntimeException('Ce dossier est sorti des statistiques du lot.');
                    }
                }

                if (config('crm.v2_enabled')) {
                    app(NativeAppointmentPlacement::class)->place($request->user(), $appointment, $crmAppointment);
                    if ($payload['force_placement'] ?? false) {
                        app(AppointmentSlotAvailability::class)->recordForcedPlacement($request->user(), $appointment, $placementChecks);
                    }
                } else {
                    $coffracAppointments->markPlaced($appointment, $crmAppointment);
                }

                if ($lotAppointment) {
                    $appointment->refresh();
                    $lotAppointment->refresh();

                    if (
                        (int) $lotAppointment->appointment_id !== (int) $appointment->id
                        || $lotAppointment->status !== LotAppointment::STATUS_PLACED
                        || (config('crm.v2_enabled')
                            ? ! $appointment->dossier_operation_id
                            : ($appointment->external_source !== CoffracAppointmentService::SOURCE || ! filled($appointment->external_reference)))
                    ) {
                        throw new RuntimeException('Placement incomplet : le dossier n’a pas été confirmé en attente de visite.');
                    }

                    $this->refreshLotStatus($lotAppointment->lot);
                }

                if (config('crm.v2_enabled') && $notifyBeneficiary) {
                    app(AppointmentConfirmation::class)->schedule($appointment, $request->user());
                }

                return $appointment;
            });
        } catch (RuntimeException $exception) {
            $errorKey = ! empty($payload['lot_appointment_id'])
                ? 'lot_appointment_id'
                : 'crm_appointment_id';

            throw ValidationException::withMessages([
                $errorKey => $exception->getMessage(),
            ]);
        }

        if ($replacementAppointment) {
            $this->forgetRouteMetricsForAppointmentChange(
                $previousTechnicianId,
                (int) $appointment->technician_id,
                $previousDate,
                $appointment->starts_at?->toDateString(),
            );

            if ($previousTechnicianId && $previousTechnicianId !== (int) $appointment->technician_id) {
                $appointmentMails->reassigned($appointment, $previousTechnicianId);
            } else {
                $appointmentMails->detailsUpdated($appointment);
            }
        } else {
            $appointmentMails->created($appointment);
        }

        $globalPlus = ! $replacementAppointment && ! empty($payload['lot_appointment_id'])
            ? $this->serializeBookingGlobalPlus(
                LotAppointment::query()
                    ->with([
                        'lot.service',
                        'lot.coffracServiceAlias',
                        'service',
                        'appointment.technician',
                        'appointment.service',
                    ])
                    ->find((int) $payload['lot_appointment_id'])
            )
            : null;

        return response()->json([
            'message' => $replacementAppointment ? 'Rendez-vous replacé.' : 'Rendez-vous créé.',
            'appointment_id' => $appointment->id,
            'appointment' => [
                'id' => $appointment->id,
                'start' => AppointmentDateTime::formatStored($appointment->starts_at),
                'end' => AppointmentDateTime::formatStored($appointment->ends_at),
                'duration_minutes' => $appointment->duration_minutes,
            ],
            'forced_placement' => (bool) ($payload['force_placement'] ?? false),
            'mail_recipient_email' => $appointmentMailData->defaultRecipientEmail($appointment),
            'global_plus' => $globalPlus,
            'linked_lot_offer' => rescue(fn () => app(LinkedLotBooking::class)->offer($request->user(), $appointment, $replacementAppointment !== null)),
        ], $replacementAppointment ? 200 : 201);
    }

    public function processLotContactAppointment(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);

        $lotAppointment->load('lot');

        abort_if(! $lotAppointment->lot?->supportsContactProcessing(), 422, 'Ce lot ne prévoit pas de traitement par téléphone.');
        abort_if($this->isExcludedFromLotStats($lotAppointment), 422, 'Ce dossier est sorti des statistiques du lot.');
        abort_if($this->isPlacedLotAppointment($lotAppointment), 422, 'Ce dossier a déjà été transformé en RDV physique.');

        $payload = $request->validate([
            'contact_satisfaction' => ['required', 'boolean'],
            'contact_comment' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($lotAppointment, $payload, $request): void {
            $row = LotAppointment::query()->lockForUpdate()->findOrFail($lotAppointment->id);
            $lot = Lot::query()->lockForUpdate()->findOrFail($row->lot_id);
            if (config('crm.v2_enabled') && ! app(LotBookingQueue::class)->canProcess($row, 'contact')) {
                throw ValidationException::withMessages([
                    'lot_appointment_id' => 'Ce dossier ne peut plus être traité depuis la file rapide. Actualise la liste ou ouvre le lot.',
                ]);
            }
            $row->update([
                'processing_mode' => LotAppointment::PROCESSING_MODE_CONTACT,
                'status' => LotAppointment::STATUS_CONTACT_PROCESSED,
                'contact_satisfaction' => (bool) $payload['contact_satisfaction'],
                'contact_comment' => $payload['contact_comment'],
                'contact_processed_at' => now(),
                'contact_processed_by' => $request->user()->id,
            ]);
            $this->refreshLotStatus($lot);
        }, 3);
        $lotAppointment->refresh();

        return response()->json([
            'message' => 'Traitement téléphonique enregistré.',
            'appointment' => [
                'id' => $lotAppointment->id,
                'status' => LotAppointment::STATUS_CONTACT_PROCESSED,
                'status_label' => $lotAppointment->fresh()->statusLabel(),
            ],
        ]);
    }

    public function globalPlusReferences(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);
        $this->abortUnlessGlobalPlusBookingIsAvailable($lotAppointment);

        try {
            return response()->json($globalPlusAppointments->referenceDataFor($lotAppointment));
        } catch (GlobalPlusApiException $exception) {
            return response()->json([
                'configured' => true,
                'message' => $exception->getMessage(),
            ], 502);
        } catch (RuntimeException $exception) {
            return response()->json([
                'configured' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function storeLotAppointmentGlobalPlus(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);

        $payload = $request->validate($this->globalPlusDemandRules($lotAppointment), [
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
            'global_plus' => $this->serializeBookingGlobalPlus($lotAppointment),
        ], 202);
    }

    public function globalPlusStatus(Request $request, LotAppointment $lotAppointment): JsonResponse
    {
        abort_unless($this->canAccess($request), 403);
        $this->abortUnlessGlobalPlusBookingIsAvailable($lotAppointment);

        return response()->json(['global_plus' => $this->serializeBookingGlobalPlus($lotAppointment)])
            ->header('Cache-Control', 'no-store');
    }

    public function syncLotAppointmentGlobalPlusDocuments(
        Request $request,
        LotAppointment $lotAppointment,
        GlobalPlusAppointmentService $globalPlusAppointments,
    ): JsonResponse {
        abort_unless($this->canAccess($request), 403);
        $this->abortUnlessGlobalPlusBookingIsAvailable($lotAppointment);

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

        return response()->json([
            'message' => 'Documents synchronisés avec Global+.',
            'global_plus' => $this->serializeBookingGlobalPlus($lotAppointment),
        ]);
    }

    private function nativeBookingResponse(Request $request, array $appointment, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'appointment' => $appointment,
            'appointments' => app(DossierBooking::class)->pending($request->user())
                ->map(fn ($row) => $row['id'] === $appointment['id'] ? $appointment : $row),
            'coffrac_api_status' => null,
            'external_sources' => [],
        ]);
    }

    /**
     * @return Collection<int, User>
     */
    private function eligibleTechnicians(array $crmAppointment, MapboxDrivingRouteService $drivingRoutes): Collection
    {
        $manualLocation = DossierLocation::manualPlanningAvailable($crmAppointment);
        $candidateTechnicians = User::query()->internal()
            ->with(['departments:code,name'])
            ->where('role', 2)
            ->where('admin', false)
            ->whereNull('deleted_at')
            ->when(! $manualLocation, fn ($query) => $query->whereNotNull('latitude')->whereNotNull('longitude'))
            ->when($crmAppointment['is_mymar'] ?? false, fn ($query) => $query->whereIn('id', $crmAppointment['mymar_technician_ids']))
            ->when($crmAppointment['service']['id'] ?? null, function ($query) use ($crmAppointment): void {
                $query->whereHas('services', fn ($serviceQuery) => $serviceQuery->where('services.id', $crmAppointment['service']['id']));
            })
            ->orderBy('last_name')->orderBy('first_name')
            ->get()->filter(fn (User $technician): bool => $manualLocation || DossierLocation::point($technician->latitude, $technician->longitude) !== null);

        $techniciansByDistance = $candidateTechnicians
            ->map(function (User $technician) use ($crmAppointment, $manualLocation): User {
                $technician->setAttribute('flight_distance_km', $manualLocation ? null : $this->haversine(
                    (float) $technician->latitude,
                    (float) $technician->longitude,
                    (float) $crmAppointment['latitude'],
                    (float) $crmAppointment['longitude'],
                ));
                $technician->setAttribute(
                    'covers_requested_department',
                    $technician->coversDepartment($crmAppointment['department_code'] ?? null)
                );

                return $technician;
            })
            ->sortBy(fn (User $technician): float => (float) $technician->getAttribute('flight_distance_km'))
            ->values();
        $strictTechnicians = $techniciansByDistance
            ->filter(fn (User $technician): bool => (bool) $technician->getAttribute('covers_requested_department'))
            ->values();
        // Without coordinates there is no reliable proximity fallback; out-of-sector additions stay explicit.
        $routingPool = $manualLocation ? $strictTechnicians : $strictTechnicians->merge($techniciansByDistance->take(3))->unique('id')->values();

        return $this->withRouteAttributes($routingPool, $crmAppointment, $drivingRoutes)
            ->sort(function (User $leftTechnician, User $rightTechnician): int {
                $durationComparison = (int) $leftTechnician->getAttribute('driving_duration_minutes')
                    <=> (int) $rightTechnician->getAttribute('driving_duration_minutes');

                if ($durationComparison !== 0) {
                    return $durationComparison;
                }

                return (float) $leftTechnician->getAttribute('driving_distance_km')
                    <=> (float) $rightTechnician->getAttribute('driving_distance_km');
            })
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    private function searchTechniciansForAppointment(
        array $crmAppointment,
        string $query,
        MapboxDrivingRouteService $drivingRoutes
    ): Collection {
        $terms = collect(preg_split('/\s+/', trim($query)) ?: [])
            ->filter()
            ->values();

        if ($terms->isEmpty()) {
            return collect();
        }

        $serviceId = $crmAppointment['service']['id'] ?? null;

        $technicians = User::query()
            ->with(['departments:code,name'])
            ->when($crmAppointment['is_mymar'] ?? false, fn ($query) => $query->whereIn('id', $crmAppointment['mymar_technician_ids']))
            ->where('role', 2)
            ->where('admin', false)
            ->whereNull('deleted_at')
            ->when(! DossierLocation::manualPlanningAvailable($crmAppointment), fn ($query) => $query->whereNotNull('latitude')->whereNotNull('longitude'))
            ->when($serviceId, function ($query) use ($serviceId): void {
                $query->whereHas('services', fn ($serviceQuery) => $serviceQuery->where('services.id', $serviceId));
            })
            ->where(function ($query) use ($terms): void {
                foreach ($terms as $term) {
                    $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $term).'%';

                    $query->where(function ($termQuery) use ($like): void {
                        $termQuery
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhere('address', 'like', $like)
                            ->orWhere('department_code', 'like', $like);
                    });
                }
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(12)
            ->get();

        return $this->withRouteAttributes($technicians, $crmAppointment, $drivingRoutes)
            ->sort(function (User $leftTechnician, User $rightTechnician): int {
                $coverageComparison = (int) $rightTechnician->getAttribute('covers_requested_department')
                    <=> (int) $leftTechnician->getAttribute('covers_requested_department');

                if ($coverageComparison !== 0) {
                    return $coverageComparison;
                }

                $durationComparison = (int) $leftTechnician->getAttribute('driving_duration_minutes')
                    <=> (int) $rightTechnician->getAttribute('driving_duration_minutes');

                if ($durationComparison !== 0) {
                    return $durationComparison;
                }

                return (float) $leftTechnician->getAttribute('driving_distance_km')
                    <=> (float) $rightTechnician->getAttribute('driving_distance_km');
            })
            ->values();
    }

    /**
     * @param  array<int, mixed>  $technicianIds
     * @return Collection<int, User>
     */
    private function techniciansByIdsForAppointment(
        array $technicianIds,
        array $crmAppointment,
        MapboxDrivingRouteService $drivingRoutes
    ): Collection {
        $orderedIds = collect($technicianIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($orderedIds->isEmpty()) {
            return collect();
        }

        $positions = $orderedIds
            ->flip()
            ->map(fn ($position): int => (int) $position)
            ->all();
        $serviceId = $crmAppointment['service']['id'] ?? null;

        $technicians = User::query()
            ->with(['departments:code,name'])
            ->when($crmAppointment['is_mymar'] ?? false, fn ($query) => $query->whereIn('id', $crmAppointment['mymar_technician_ids']))
            ->whereIn('id', $orderedIds->all())
            ->where('role', 2)
            ->where('admin', false)
            ->whereNull('deleted_at')
            ->when(! DossierLocation::manualPlanningAvailable($crmAppointment), fn ($query) => $query->whereNotNull('latitude')->whereNotNull('longitude'))
            ->when($serviceId, function ($query) use ($serviceId): void {
                $query->whereHas('services', fn ($serviceQuery) => $serviceQuery->where('services.id', $serviceId));
            })
            ->get();

        return $this->withRouteAttributes($technicians, $crmAppointment, $drivingRoutes)
            ->sortBy(fn (User $technician): int => $positions[$technician->id] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * @param  Collection<int, User>  $technicians
     * @return Collection<int, User>
     */
    private function withRouteAttributes(Collection $technicians, array $crmAppointment, MapboxDrivingRouteService $drivingRoutes): Collection
    {
        return $technicians
            ->map(function (User $technician) use ($crmAppointment, $drivingRoutes): User {
                $route = DossierLocation::point($crmAppointment['latitude'] ?? null, $crmAppointment['longitude'] ?? null) === null
                    || DossierLocation::point($technician->latitude, $technician->longitude) === null
                    ? ['distance_km' => null, 'duration_minutes' => null, 'source' => 'unavailable'] : $drivingRoutes->estimate(
                        (float) $technician->latitude,
                        (float) $technician->longitude,
                        (float) $crmAppointment['latitude'],
                        (float) $crmAppointment['longitude'],
                    );

                $technician->setAttribute(
                    'covers_requested_department',
                    $technician->coversDepartment($crmAppointment['department_code'] ?? null)
                );
                $technician->setAttribute('driving_distance_km', $route['distance_km']);
                $technician->setAttribute('driving_duration_minutes', $route['duration_minutes']);
                $technician->setAttribute('route_source', $route['source']);

                return $technician;
            })
            ->values();
    }

    /**
     * @param  Collection<int, User>  $technicians
     * @return Collection<int, User>
     */
    private function ensureReplacementTechnician(
        Collection $technicians,
        array $crmAppointment,
        MapboxDrivingRouteService $drivingRoutes
    ): Collection {
        $replacementAppointmentId = $this->replacementAppointmentId($crmAppointment);

        if (! $replacementAppointmentId) {
            return $technicians;
        }

        $replacementAppointment = Appointment::query()
            ->with(['technician.departments:code,name'])
            ->whereKey($replacementAppointmentId)
            ->first();

        $technician = $replacementAppointment?->technician;

        if (! $technician || $technicians->contains('id', $technician->id)) {
            return $technicians;
        }

        if (! DossierLocation::manualPlanningAvailable($crmAppointment) && ($technician->latitude === null || $technician->longitude === null)) {
            return $technicians;
        }

        return $this->withRouteAttributes($technicians->push($technician), $crmAppointment, $drivingRoutes)
            ->sort(function (User $leftTechnician, User $rightTechnician): int {
                $durationComparison = (int) $leftTechnician->getAttribute('driving_duration_minutes')
                    <=> (int) $rightTechnician->getAttribute('driving_duration_minutes');

                if ($durationComparison !== 0) {
                    return $durationComparison;
                }

                return (float) $leftTechnician->getAttribute('driving_distance_km')
                    <=> (float) $rightTechnician->getAttribute('driving_distance_km');
            })
            ->values();
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @return Collection<int, Appointment>
     */
    private function appointmentsWithoutReplacement(Collection $appointments, ?int $replacementAppointmentId): Collection
    {
        if (! $replacementAppointmentId) {
            return $appointments;
        }

        return $appointments
            ->reject(fn (Appointment $appointment): bool => (int) $appointment->id === $replacementAppointmentId)
            ->values();
    }

    /**
     * @param  array<string, mixed>  $crmAppointment
     */
    private function replacementAppointmentId(array $crmAppointment): ?int
    {
        $replacementAppointmentId = $crmAppointment['replace_appointment_id'] ?? null;

        return filled($replacementAppointmentId) ? (int) $replacementAppointmentId : null;
    }

    /**
     * @param  Collection<int, User>  $technicians
     * @return Collection<int, array<string, mixed>>
     */
    private function serializeTechnicians(Collection $technicians): Collection
    {
        return $technicians->map(function (User $technician): array {
            $absences = $technician->relationLoaded('absences')
                ? $technician->absences
                : collect();

            return [
                'id' => $technician->id,
                'name' => $technician->full_name_with_departments,
                'phone' => $technician->phone,
                'address' => $technician->address,
                'department_code' => $technician->department_code,
                'latitude' => $technician->latitude,
                'longitude' => $technician->longitude,
                'driving_distance_km' => $technician->getAttribute('driving_distance_km') === null ? null : round((float) $technician->getAttribute('driving_distance_km'), 1),
                'driving_duration_minutes' => $technician->getAttribute('driving_duration_minutes') === null ? null : (int) $technician->getAttribute('driving_duration_minutes'),
                'route_source' => $technician->getAttribute('route_source'),
                'covers_requested_department' => (bool) $technician->getAttribute('covers_requested_department'),
                'absence_label' => $absences
                    ->map(fn (TechnicianAbsence $absence): string => 'Abs '.$this->absenceLabel($absence))
                    ->implode(' · '),
                'absences' => $absences
                    ->map(fn (TechnicianAbsence $absence): array => [
                        'id' => $absence->id,
                        'starts_at' => $absence->starts_at?->toIso8601String(),
                        'ends_at' => $absence->ends_at?->toIso8601String(),
                        'label' => 'Abs '.$this->absenceLabel($absence),
                        'reason' => $absence->reason,
                    ])
                    ->values(),
            ];
        })->values();
    }

    /**
     * @param  Collection<int, User>  $technicians
     */
    private function loadAbsencesForTechnicians(Collection $technicians, Carbon $start, Carbon $end): void
    {
        $technicianIds = $technicians
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($technicianIds->isEmpty()) {
            return;
        }

        $absences = TechnicianAbsence::query()
            ->whereIn('technician_id', $technicianIds->all())
            ->where('starts_at', '<=', $end)
            ->where('ends_at', '>=', $start)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->groupBy('technician_id');

        $technicians->each(function (User $technician) use ($absences): void {
            $technician->setRelation(
                'absences',
                $absences->get($technician->id, (new TechnicianAbsence)->newCollection())
            );
        });
    }

    /**
     * @param  Collection<int, int>  $technicianIds
     * @return Collection<int, Appointment>
     */
    private function appointmentsForTechnicians(Collection $technicianIds, Carbon $start, Carbon $end): Collection
    {
        if ($technicianIds->isEmpty()) {
            return collect();
        }

        return Appointment::query()
            ->when(config('crm.v2_enabled'), fn ($query) => $query->onPlanning())
            ->with([
                'service:id,type,name',
                'technician:id,first_name,last_name,department_code,role,latitude,longitude,address',
                'technician.departments:code',
            ])
            ->whereIn('technician_id', $technicianIds)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function appointmentRequestRules(): array
    {
        return [
            'mymar_rdv_id' => ['nullable', 'integer', 'min:1', 'prohibits:crm_appointment_id,manual_appointment,lot_appointment_id,replace_appointment_id,mymar_dossier_id', 'required_without_all:crm_appointment_id,manual_appointment,lot_appointment_id,replace_appointment_id,mymar_dossier_id'],
            'mymar_dossier_id' => ['nullable', 'integer', 'min:1', 'prohibits:crm_appointment_id,manual_appointment,lot_appointment_id,replace_appointment_id,mymar_rdv_id', 'required_without_all:crm_appointment_id,manual_appointment,lot_appointment_id,replace_appointment_id,mymar_rdv_id'],
            'mymar_duration_minutes' => ['nullable', 'integer', 'min:60', 'max:480', 'multiple_of:60'],
            'crm_appointment_id' => ['nullable', 'string', 'prohibits:manual_appointment,lot_appointment_id,replace_appointment_id,mymar_dossier_id,mymar_rdv_id', 'required_without_all:manual_appointment,lot_appointment_id,replace_appointment_id,mymar_dossier_id,mymar_rdv_id'],
            'crm_service_id' => [
                'nullable',
                'integer',
                Rule::exists('services', 'id'),
            ],
            'lot_appointment_id' => [
                'nullable',
                'integer',
                'prohibits:manual_appointment,crm_appointment_id,replace_appointment_id,mymar_dossier_id,mymar_rdv_id',
                'required_without_all:crm_appointment_id,manual_appointment,replace_appointment_id,mymar_dossier_id,mymar_rdv_id',
                Rule::exists('lot_appointments', 'id'),
            ],
            'lot_service_id' => [
                'nullable',
                'integer',
                Rule::exists('services', 'id'),
            ],
            'lot_service_alias_id' => [
                'nullable',
                'integer',
                Rule::exists('external_service_aliases', 'id')->where(fn ($query) => $query
                    ->where('source', CoffracAppointmentService::SOURCE)),
            ],
            'replace_appointment_id' => [
                'nullable',
                'integer',
                'prohibits:manual_appointment,crm_appointment_id,lot_appointment_id,mymar_dossier_id,mymar_rdv_id',
                'required_without_all:crm_appointment_id,manual_appointment,lot_appointment_id,mymar_dossier_id,mymar_rdv_id',
                Rule::exists('appointments', 'id')->whereNull('deleted_at'),
            ],
            'manual_appointment' => ['nullable', 'array', 'prohibits:crm_appointment_id,lot_appointment_id,replace_appointment_id,mymar_dossier_id,mymar_rdv_id', 'required_without_all:crm_appointment_id,lot_appointment_id,replace_appointment_id,mymar_dossier_id,mymar_rdv_id'],
            'manual_appointment.first_name' => ['required_with:manual_appointment', 'string', 'max:120'],
            'manual_appointment.last_name' => ['required_with:manual_appointment', 'string', 'max:120'],
            'manual_appointment.phone' => ['required_with:manual_appointment', 'string', 'max:255'],
            'manual_appointment.address' => ['required_with:manual_appointment', 'string', 'max:255'],
            'manual_appointment.department_code' => ['required_with:manual_appointment', 'string', 'max:3'],
            'manual_appointment.latitude' => ['required_with:manual_appointment', 'numeric', 'between:-90,90'],
            'manual_appointment.longitude' => ['required_with:manual_appointment', 'numeric', 'between:-180,180'],
            'manual_appointment.service_id' => [
                'required_with:manual_appointment',
                'integer',
                Rule::exists('services', 'id'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function problemReportRules(CoffracAppointmentService $coffracAppointments): array
    {
        if (config('crm.v2_enabled')) {
            return AppointmentProblemReport::rules($coffracAppointments->problemTypeValues());
        }

        return [
            'comment' => ['required', 'string', 'min:3', 'max:5000'],
            'problem_type' => ['required', 'string', Rule::in($coffracAppointments->problemTypeValues())],
            'recall_date' => ['nullable', 'required_if:problem_type,'.CoffracAppointmentService::PROBLEM_TYPE_CALLBACK, 'date'],
            'recall_time' => ['nullable', 'required_if:problem_type,'.CoffracAppointmentService::PROBLEM_TYPE_CALLBACK, 'date_format:H:i'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function resolveRequestedAppointment(
        array $payload,
        CoffracAppointmentService $coffracAppointments
    ): ?array {
        if (! empty($payload['mymar_rdv_id'])) {
            return app(MymarBookingPlanning::class)->replacement(auth()->user(), (int) $payload['mymar_rdv_id']);
        }
        if (! empty($payload['mymar_dossier_id'])) {
            return app(MymarBookingPlanning::class)->resolve((int) $payload['mymar_dossier_id']);
        }
        if (! empty($payload['crm_appointment_id'])) {
            $crmAppointmentId = (string) $payload['crm_appointment_id'];

            if (! config('crm.v2_enabled') && ! str_starts_with($crmAppointmentId, CoffracAppointmentService::SOURCE.'-')) {
                return null;
            }

            $appointment = config('crm.v2_enabled')
                ? app(DossierBooking::class)->find(auth()->user(), $crmAppointmentId)
                : $coffracAppointments->find($crmAppointmentId);

            if (! $appointment) {
                return null;
            }

            $service = $appointment['service'];

            if (! $service && isset($payload['crm_service_id'])) {
                $selectedService = Service::query()->find((int) $payload['crm_service_id']);
                $service = $selectedService ? [
                    'id' => $selectedService->id,
                    'type' => $selectedService->type,
                    'name' => $selectedService->name,
                    'average_duration_minutes' => $selectedService->average_duration_minutes,
                ] : null;
            }

            return [
                ...$appointment,
                'service' => $service,
                'is_manual' => false,
                'preferred_starts_at' => null,
            ];
        }

        if (! empty($payload['lot_appointment_id'])) {
            return $this->lotAppointmentFromId(
                (int) $payload['lot_appointment_id'],
                filled($payload['lot_service_id'] ?? null) ? (int) $payload['lot_service_id'] : null,
                filled($payload['lot_service_alias_id'] ?? null) ? (int) $payload['lot_service_alias_id'] : null,
            );
        }

        if (! empty($payload['replace_appointment_id'])) {
            return $this->replacementAppointmentFromId((int) $payload['replace_appointment_id']);
        }

        if (! isset($payload['manual_appointment']) || ! is_array($payload['manual_appointment'])) {
            return null;
        }

        return $this->manualAppointmentFromPayload($payload['manual_appointment']);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function lotDossier(Request $request, LotAppointment $lotAppointment): View|RedirectResponse
    {
        Gate::authorize('viewAny', Dossier::class);
        $lotAppointment->load(['lot', 'appointment.dossierOperation', 'crmOperation']);
        $operation = $lotAppointment->appointment?->dossierOperation ?? $lotAppointment->crmOperation;
        if ($operation) {
            return to_route('v2.dossiers.show', $operation->dossier_id);
        }

        return view('planner.lot-dossier-preview', [
            'row' => $lotAppointment,
            'canPrepare' => $request->user()->can('create', Dossier::class) && LotDossiers::canPrepare($lotAppointment, $lotAppointment->lot),
        ]);
    }

    public function prepareLotDossier(Request $request, LotAppointment $lotAppointment, LotDossiers $dossiers): RedirectResponse|JsonResponse
    {
        abort_unless(config('crm.v2_enabled'), 404);
        Gate::authorize('create', Dossier::class);
        $operation = $dossiers->prepare($lotAppointment);

        if ($request->expectsJson()) {
            return response()->json(['dossier_url' => route('v2.dossiers.show', $operation->dossier_id, absolute: false)]);
        }

        return to_route('v2.dossiers.show', $operation->dossier_id);
    }

    public function lotOverview(Lot $lot): View
    {
        Gate::authorize('viewAny', Dossier::class);
        $rows = $lot->appointments()->with(['appointment.dossierOperation', 'crmOperation'])->orderBy('row_number')->orderBy('id')->paginate(30);

        return view('planner.lot-overview', ['lot' => $lot, 'rows' => $rows]);
    }

    private function lotAppointmentRequests(Request $request, LotAutoCompletionCalculator $autoCompletion): LengthAwarePaginator
    {
        $filters = $request->validate(['lot_q' => ['nullable', 'string', 'max:120'], 'lot_page' => ['nullable', 'integer', 'min:1']]);
        $search = trim($filters['lot_q'] ?? '');
        $native = config('crm.v2_enabled');

        $lots = app(LotBookingQueue::class)->eligible(Lot::query())
            ->with([
                'service:id,type,name,average_duration_minutes',
                'service.externalAliases:id,service_id,source,external_name',
                'coffracServiceAlias:id,service_id,source,external_name',
                'appointments' => fn ($query) => $query
                    ->with([
                        'appointment:id,technician_id,service_id,starts_at,ends_at,dossier_operation_id,status',
                        ...($native ? ['appointment.dossierOperation:id,dossier_id,legacy_status', 'crmOperation:id,dossier_id,legacy_status',
                            'crmOperation.dossier:id,address,postal_code,city,inspection_geocode,deleted_at'] : []),
                        'appointment.service:id,type,name',
                        'appointment.technician:id,first_name,last_name,department_code,role',
                        'appointment.technician.departments:code',
                        'service:id,type,name,average_duration_minutes',
                    ])
                    ->where('excluded_from_lot_stats', false)
                    ->orderByRaw('CASE WHEN `row_number` IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('row_number')
                    ->orderBy('customer_name'),
            ])
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->latest()->latest('id')
            ->paginate(25, ['*'], 'lot_page')->withQueryString();

        return $lots->through(
            function (Lot $lot) use ($autoCompletion, $native): array {
                if ($native) {
                    foreach ($lot->appointments as $row) {
                        if ($row->appointment_id === null && ($dossier = $row->crmOperation?->dossier) && ! $dossier->trashed()) {
                            LotImportLocation::applyDossierAddress($row, $dossier);
                        }
                    }
                }
                $statsAppointments = $lot->appointments->reject(fn (LotAppointment $appointment): bool => $this->isExcludedFromLotStats($appointment));
                $physicalProcessedAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isPhysicalProcessedLotAppointment($appointment));
                $problem = fn (LotAppointment $appointment): bool => $native && (LotDossierStatus::forRow($appointment)['key'] ?? null) === 'problem';
                $blocked = fn (LotAppointment $appointment): bool => $native
                    && in_array(LotDossierStatus::forRow($appointment)['key'] ?? null, ['problem', 'cancelled'], true);
                $placeableAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isPlaceableLotAppointment($appointment) && ! $blocked($appointment));
                $contactProcessedAppointments = $statsAppointments->filter(fn (LotAppointment $appointment): bool => $this->isContactProcessedLotAppointment($appointment));
                $status = Lot::normalizedStatus($lot->status);
                $statusMeta = $this->lotStatusMeta($status);
                $autoCompletionData = $autoCompletion->calculate($lot, $statsAppointments);
                $physicalDefaultTarget = $lot->supportsPhysicalProcessing()
                    ? (int) data_get($autoCompletionData, 'physical.target_count', $lot->appointments->count())
                    : 0;
                $contactDefaultTarget = $lot->supportsContactProcessing()
                    ? (int) data_get($autoCompletionData, 'contact.target_count', $lot->appointments->count())
                    : 0;
                $physicalTarget = (int) ($lot->physical_appointment_target_count ?? $physicalDefaultTarget);
                $contactTarget = (int) ($lot->contact_appointment_target_count ?? $contactDefaultTarget);
                $physicalOpen = $lot->supportsPhysicalProcessing() && (! $native || $physicalProcessedAppointments->count() < $physicalTarget);
                $contactOpen = $lot->supportsContactProcessing() && (! $native || $contactProcessedAppointments->count() < $contactTarget);
                $visibleAppointments = $lot->appointments->filter(fn (LotAppointment $row): bool => $problem($row)
                    || $this->isPlacedLotAppointment($row) || $this->isContactProcessedLotAppointment($row)
                    || in_array($row->status, [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW], true));

                return [
                    'id' => $lot->id,
                    'title' => $lot->name,
                    'type_label' => $lot->typeLabel(),
                    'service_id' => $lot->service_id,
                    'service_label' => $lot->service
                        ? $lot->service->display_type.' - '.$lot->service->name
                        : null,
                    'coffrac_service_alias_id' => $lot->coffrac_service_alias_id,
                    'coffrac_service_alias_label' => $lot->coffracServiceAlias?->external_name,
                    'status_label' => Lot::statusLabelFor($status),
                    'status_color' => $statusMeta['color'],
                    'status_background' => $statusMeta['background'],
                    'imported_at' => $lot->imported_at,
                    'auto_completion' => $autoCompletionData,
                    'appointment_targets' => [
                        'physical' => [
                            'enabled' => $lot->supportsPhysicalProcessing(),
                            'completed_count' => $physicalProcessedAppointments->count(),
                            'target_count' => max(0, $physicalTarget),
                            'default_target_count' => max(0, $physicalDefaultTarget),
                            'remaining_count' => max(0, $physicalTarget - $physicalProcessedAppointments->count()),
                            'percentage' => $physicalTarget > 0
                                ? (int) min(100, round(($physicalProcessedAppointments->count() / $physicalTarget) * 100))
                                : 0,
                            'is_manual' => $lot->physical_appointment_target_count !== null,
                        ],
                        'contact' => [
                            'enabled' => $lot->supportsContactProcessing(),
                            'completed_count' => $contactProcessedAppointments->count(),
                            'target_count' => max(0, $contactTarget),
                            'default_target_count' => max(0, $contactDefaultTarget),
                            'remaining_count' => max(0, $contactTarget - $contactProcessedAppointments->count()),
                            'percentage' => $contactTarget > 0
                                ? (int) min(100, round(($contactProcessedAppointments->count() / $contactTarget) * 100))
                                : 0,
                            'is_manual' => $lot->contact_appointment_target_count !== null,
                        ],
                    ],
                    'appointments_count' => $lot->appointments->count(),
                    'placeable_count' => $placeableAppointments->count(),
                    'problem_count' => $statsAppointments->filter($problem)->count(),
                    'target_remaining_count' => $autoCompletionData['remaining_count'] ?? $placeableAppointments->count(),
                    'target_count' => $autoCompletionData['target_count'] ?? $lot->appointments->count(),
                    'completed_target_count' => $autoCompletionData['completed_count'] ?? ($physicalProcessedAppointments->count() + $contactProcessedAppointments->count()),
                    'placed_count' => $physicalProcessedAppointments->count(),
                    'contact_processed_count' => $contactProcessedAppointments->count(),
                    'supports_physical' => $lot->supportsPhysicalProcessing(),
                    'supports_contact' => $lot->supportsContactProcessing(),
                    'physical_open' => $physicalOpen,
                    'is_hybrid' => $lot->isHybrid(),
                    'departments' => $lot->appointments->pluck('department_code')->filter()->unique()->sort()->values(),
                    'appointments' => $visibleAppointments->values()->map(fn (LotAppointment $appointment): array => [
                        'id' => $appointment->id,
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
                        'customer_phone' => $appointment->customer_phone,
                        'address' => $appointment->address,
                        'postal_code' => $appointment->postal_code ?: ($appointment->raw_payload['postal_code'] ?? null),
                        'city' => $appointment->city ?: ($appointment->raw_payload['city'] ?? null),
                        'department_code' => $appointment->department_code,
                        'row_number' => $appointment->row_number,
                        'external_reference' => $appointment->external_reference,
                        'service_id' => $appointment->service_id ?: $lot->service_id,
                        'service_label' => $appointment->service
                            ? $appointment->service->display_type.' - '.$appointment->service->name
                            : ($lot->service ? $lot->service->display_type.' - '.$lot->service->name : null),
                        'status' => $appointment->status,
                        'status_label' => $appointment->statusLabel(),
                        'dossier_status' => $native ? LotDossierStatus::forRow($appointment) : null,
                        'appointment_status' => $appointment->appointment?->status,
                        'processing_mode' => $appointment->processing_mode,
                        'appointment_id' => $appointment->appointment_id,
                        'is_placed' => $this->isPlacedLotAppointment($appointment),
                        'is_contact_processed' => $this->isContactProcessedLotAppointment($appointment),
                        'excluded_from_lot_stats' => $this->isExcludedFromLotStats($appointment),
                        'contact_satisfaction' => $appointment->contact_satisfaction,
                        'contact_comment' => $appointment->contact_comment,
                        'contact_processed_at' => $appointment->contact_processed_at,
                        'placed_at' => $appointment->appointment?->starts_at,
                        'placed_technician_name' => $appointment->appointment?->technician?->full_name_with_departments,
                        'placed_service_label' => $appointment->appointment?->service
                            ? $appointment->appointment->service->display_type.' - '.$appointment->appointment->service->name
                            : null,
                        'tracking_url' => $this->trackingUrlForLotAppointment($appointment, 'planner.tracking'),
                        'can_contact' => ! $blocked($appointment) && $this->isPlaceableLotAppointment($appointment) && $contactOpen,
                        'contact_url' => route('planner.book.lots.appointments.contact', $appointment),
                        'can_search' => ! $blocked($appointment) && $this->isPlaceableLotAppointment($appointment)
                            && $physicalOpen
                            && ($appointment->service_id !== null || $lot->service_id !== null)
                            && filled($appointment->address)
                            && filled($appointment->department_code)
                            && LotImportLocation::canPlan($appointment),
                    ])->values(),
                ];
            });
    }

    /**
     * @return array{color:string,background:string}
     */
    private function lotStatusMeta(string $status): array
    {
        return match (Lot::normalizedStatus($status)) {
            Lot::STATUS_TO_INVOICE => ['color' => '#b45309', 'background' => '#fef3c7'],
            Lot::STATUS_ARCHIVED => ['color' => '#15803d', 'background' => '#dcfce7'],
            default => ['color' => '#1d4ed8', 'background' => '#dbeafe'],
        };
    }

    /**
     * @return Collection<int, ExternalServiceAlias>
     */
    private function coffracAliasesForService(?Service $service): Collection
    {
        if (config('crm.v2_enabled')) {
            return collect();
        }

        if (! $service) {
            return collect();
        }

        if ($service->relationLoaded('externalAliases')) {
            return $service->externalAliases
                ->where('source', CoffracAppointmentService::SOURCE)
                ->sortBy([
                    ['external_name', 'asc'],
                    ['id', 'asc'],
                ])
                ->values();
        }

        return $service->externalAliases()
            ->where('source', CoffracAppointmentService::SOURCE)
            ->orderBy('external_name')
            ->orderBy('id')
            ->get(['id', 'service_id', 'source', 'external_name']);
    }

    /**
     * @return array<int, array{id:int,label:string}>
     */
    private function coffracAliasesPayload(?Service $service): array
    {
        return $this->coffracAliasesForService($service)
            ->map(fn (ExternalServiceAlias $alias): array => [
                'id' => $alias->id,
                'label' => $alias->external_name,
            ])
            ->values()
            ->all();
    }

    private function resolveLotCoffracServiceAlias(
        ?Service $service,
        LotAppointment $lotAppointment,
        ?int $requestedAliasId,
    ): ?ExternalServiceAlias {
        $aliases = $this->coffracAliasesForService($service);

        if ($aliases->isEmpty()) {
            return null;
        }

        if ($requestedAliasId !== null) {
            $requestedAlias = $aliases->first(fn (ExternalServiceAlias $alias): bool => (int) $alias->id === $requestedAliasId);

            if (! $requestedAlias) {
                throw ValidationException::withMessages([
                    'lot_service_alias_id' => 'Cet alias Cofrac ne correspond pas à la prestation du lot.',
                ]);
            }

            return $requestedAlias;
        }

        $lotAlias = $lotAppointment->lot?->coffracServiceAlias;

        if ($lotAlias && $aliases->contains(fn (ExternalServiceAlias $alias): bool => (int) $alias->id === (int) $lotAlias->id)) {
            return $lotAlias;
        }

        return $aliases->first();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lotAppointmentFromId(int $id, ?int $serviceId = null, ?int $serviceAliasId = null): ?array
    {
        $lotAppointment = LotAppointment::query()
            ->with([
                'lot:id,name,type,status,delegataire,service_id,coffrac_service_alias_id',
                'lot.service:id,type,name,average_duration_minutes',
                'lot.service.externalAliases:id,service_id,source,external_name',
                'lot.coffracServiceAlias:id,service_id,source,external_name',
                'service:id,type,name,average_duration_minutes',
                'service.externalAliases:id,service_id,source,external_name',
                ...(config('crm.v2_enabled') ? ['crmOperation.dossier'] : []),
            ])
            ->whereNull('appointment_id')
            ->whereKey($id)
            ->first();

        if (config('crm.v2_enabled') && ($dossier = $lotAppointment?->crmOperation?->dossier)) {
            if ($dossier->trashed()) {
                return null;
            }
            LotImportLocation::applyDossierAddress($lotAppointment, $dossier);
        }

        if (! $lotAppointment
            || ! $lotAppointment->lot?->supportsPhysicalProcessing()
            || $this->isExcludedFromLotStats($lotAppointment)
            || $this->isContactProcessedLotAppointment($lotAppointment)
            || ! filled($lotAppointment->address)
            || ! filled($lotAppointment->department_code)) {
            return null;
        }

        if (! LotImportLocation::canPlan($lotAppointment)) {
            return null;
        }
        if (config('crm.v2_enabled') && ! app(LotBookingQueue::class)->canProcess($lotAppointment, 'physical')) {
            return null;
        }

        [$firstName, $lastName] = $this->splitCustomerName($lotAppointment);
        $service = $lotAppointment->service
            ?: $lotAppointment->lot?->service
            ?: ($serviceId ? Service::query()->find($serviceId) : null);
        $coffracAlias = $this->resolveLotCoffracServiceAlias($service, $lotAppointment, $serviceAliasId);
        $coffracAliases = $this->coffracAliasesPayload($service);
        $location = LotImportLocation::planningMetadata($lotAppointment);

        return [
            'id' => 'lot-'.$lotAppointment->id,
            'lot_appointment_id' => $lotAppointment->id,
            'source' => $lotAppointment->lot ? 'Lot - '.$lotAppointment->lot->name : 'Lot',
            'first_name' => $firstName,
            'last_name' => $lastName,
            'customer_name' => $this->appointmentRequestDisplayName([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $lotAppointment->company_name,
                'site_name' => $lotAppointment->site_name,
                'is_lot' => true,
            ]),
            'company_name' => $lotAppointment->company_name,
            'site_name' => $lotAppointment->site_name,
            'installer_name' => $lotAppointment->installer_name,
            'installer_siren' => $lotAppointment->installer_siren,
            'internal_reference' => $lotAppointment->internalReference(),
            'customer_email' => $lotAppointment->customer_email,
            'beneficiary_address' => $lotAppointment->beneficiary_address,
            'beneficiary_postal_code' => $lotAppointment->beneficiary_postal_code,
            'beneficiary_city' => $lotAppointment->beneficiary_city,
            'phone' => $lotAppointment->customer_phone ?? '',
            'address' => $lotAppointment->address,
            'postal_code' => $lotAppointment->postal_code,
            'city' => $lotAppointment->city,
            'department_code' => strtoupper((string) $lotAppointment->department_code),
            'latitude' => $lotAppointment->latitude === null ? null : (float) $lotAppointment->latitude,
            'longitude' => $lotAppointment->longitude === null ? null : (float) $lotAppointment->longitude,
            ...$location,
            'preferred_starts_at' => null,
            'is_manual' => false,
            'is_lot' => true,
            'coffrac_service_alias_id' => $coffracAlias?->id,
            'coffrac_service_alias_label' => $coffracAlias?->external_name,
            'coffrac_service_aliases' => $coffracAliases,
            'external_payload' => [
                'source_type' => 'lot',
                'lot_id' => $lotAppointment->lot_id,
                'lot_name' => $lotAppointment->lot?->name,
                'lot_type' => $lotAppointment->lot?->type,
                'lot_delegataire' => $lotAppointment->lot?->delegataire,
                'lot_coffrac_service_alias_id' => $coffracAlias?->id,
                'lot_coffrac_service_alias_name' => $coffracAlias?->external_name,
                'lot_global_plus' => (bool) $lotAppointment->added_to_global_plus,
                'lot_appointment_id' => $lotAppointment->id,
                'row_number' => $lotAppointment->row_number,
                'company_name' => $lotAppointment->company_name,
                'site_name' => $lotAppointment->site_name,
                'installer_name' => $lotAppointment->installer_name,
                'installer_siren' => $lotAppointment->installer_siren,
                'internal_reference' => $lotAppointment->internalReference(),
                'customer_email' => $lotAppointment->customer_email,
                'beneficiary_address' => $lotAppointment->beneficiary_address,
                'beneficiary_postal_code' => $lotAppointment->beneficiary_postal_code,
                'beneficiary_city' => $lotAppointment->beneficiary_city,
                'raw_payload' => $lotAppointment->raw_payload,
                'postal_code' => $lotAppointment->postal_code,
                'city' => $lotAppointment->city,
                'location_precision' => $location['location_precision'],
            ],
            'service' => $service ? [
                'id' => $service->id,
                'type' => $service->type,
                'name' => $service->name,
                'average_duration_minutes' => $service->average_duration_minutes,
                'coffrac_aliases' => $coffracAliases,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function replacementAppointmentFromId(int $id): ?array
    {
        $appointment = Appointment::query()
            ->with(['service:id,type,name,average_duration_minutes'])
            ->whereKey($id)
            ->first();

        if (! $appointment) {
            return null;
        }

        if (config('crm.v2_enabled')) {
            $appointment->loadMissing('dossierOperation.dossier');
            if ($dossier = $appointment->dossierOperation?->dossier) {
                Gate::authorize('update', $dossier);
                $location = app(DossierMapPreview::class)->coordinates(auth()->user(), $dossier, forPlanning: true);
                $point = $location['coordinates'];
                $appointment->external_payload = [...($appointment->external_payload ?? []), 'location_precision' => $location['precision'] ?? 'address'];
                $appointment->address = DossierLocation::address($dossier);
                $appointment->latitude = $point['latitude'] ?? null;
                $appointment->longitude = $point['longitude'] ?? null;
                if (blank($appointment->address)) {
                    $appointment->address = trim($dossier->address.' '.$dossier->postal_code.' '.$dossier->city);
                }
            }
        }
        if (blank($appointment->address)) {
            throw ValidationException::withMessages(['replace_appointment_id' => 'Adresse absente du RDV. Complétez les coordonnées du dossier avant de le replacer.']);
        }
        if (($appointment->latitude === null || $appointment->longitude === null)
            && (! config('crm.v2_enabled') || ! $appointment->dossierOperation?->dossier)) {
            $point = app(PlanningAddressGeocoder::class)->geocode($appointment->address);
            $appointment->latitude = $point['latitude'] ?? null;
            $appointment->longitude = $point['longitude'] ?? null;
            $appointment->external_payload = [...($appointment->external_payload ?? []), 'location_precision' => $point['precision'] ?? 'address'];
        }

        $externalPayload = is_array($appointment->external_payload) ? $appointment->external_payload : [];
        $companyName = data_get($externalPayload, 'company_name') ?: data_get($externalPayload, 'client.company_name');
        $siteName = data_get($externalPayload, 'site_name') ?: data_get($externalPayload, 'client.site_name');
        $installerName = data_get($externalPayload, 'installer_name') ?: data_get($externalPayload, 'client.installer_name');
        $departmentCode = $this->departmentCodeFromAddress($appointment->address);

        return [
            'id' => 'replace-'.$appointment->id,
            'replace_appointment_id' => $appointment->id,
            'source' => 'RDV à replacer',
            'first_name' => $appointment->customer_first_name,
            'last_name' => $appointment->customer_last_name,
            'customer_name' => trim($appointment->customer_first_name.' '.$appointment->customer_last_name),
            'company_name' => $companyName,
            'site_name' => $siteName,
            'installer_name' => $installerName,
            'phone' => $appointment->customer_phone,
            'address' => $appointment->address,
            'postal_code' => $externalPayload['postal_code'] ?? null,
            'city' => $externalPayload['city'] ?? null,
            'department_code' => $departmentCode,
            'latitude' => $appointment->latitude === null ? null : (float) $appointment->latitude,
            'longitude' => $appointment->longitude === null ? null : (float) $appointment->longitude,
            'preferred_starts_at' => null,
            'is_manual' => false,
            'is_lot' => false,
            'is_replacement' => true,
            'dossier_summary' => config('crm.v2_enabled') && $appointment->dossierOperation?->dossier
                ? app(DossierBooking::class)->summary($appointment->dossierOperation) : null,
            'comment' => $appointment->comment,
            'external_source' => $appointment->external_source,
            'external_reference' => $appointment->external_reference,
            'external_payload' => $externalPayload,
            'location_precision' => $externalPayload['location_precision'] ?? 'address',
            'location_warning' => ($externalPayload['location_precision'] ?? null) === 'city'
                ? 'Position approximative : commune / code postal. Adresse exacte à confirmer avant la visite.' : null,
            'documents' => app(AppointmentDocumentSerializer::class)->forAppointment($appointment),
            'comments' => $this->externalComments($appointment),
            'service' => $appointment->service ? [
                'id' => $appointment->service->id,
                'type' => $appointment->service->type,
                'name' => $appointment->service->name,
                'average_duration_minutes' => $appointment->service->average_duration_minutes,
            ] : null,
        ];
    }

    private function departmentCodeFromAddress(?string $address): string
    {
        preg_match('/\b(\d{2})\d{3}\b/u', (string) $address, $matches);

        return strtoupper($matches[1] ?? '');
    }

    /**
     * @return array{0:string,1:string}
     */
    private function splitCustomerName(LotAppointment $lotAppointment): array
    {
        $firstName = trim((string) $lotAppointment->customer_first_name);
        $lastName = trim((string) $lotAppointment->customer_last_name);

        if ($firstName !== '' || $lastName !== '') {
            return [$firstName, $lastName];
        }

        $companyName = trim((string) $lotAppointment->company_name);
        $siteName = trim((string) $lotAppointment->site_name);

        if ($companyName !== '') {
            return [$companyName, $siteName];
        }

        if ($siteName !== '') {
            return [$siteName, ''];
        }

        $parts = preg_split('/\s+/', trim($lotAppointment->customer_name), 2) ?: [];

        return [
            $parts[0] ?? 'Client',
            $parts[1] ?? 'Lot',
        ];
    }

    /**
     * @param  array<string, mixed>  $appointment
     */
    private function appointmentRequestDisplayName(array $appointment): string
    {
        $companyName = trim((string) ($appointment['company_name'] ?? ''));

        if (($appointment['is_lot'] ?? false) && $companyName !== '') {
            return $companyName;
        }

        $individualName = trim(implode(' ', array_filter([
            trim((string) ($appointment['first_name'] ?? '')),
            trim((string) ($appointment['last_name'] ?? '')),
        ])));

        if ($individualName !== '') {
            return $individualName;
        }

        if ($companyName !== '') {
            return $companyName;
        }

        $siteName = trim((string) ($appointment['site_name'] ?? ''));

        return $siteName !== '' ? $siteName : 'Client à qualifier';
    }

    private function refreshLotStatus(?Lot $lot): void
    {
        app(LotStatusService::class)->refresh($lot);
    }

    /**
     * @return array<string, mixed>
     */
    private function globalPlusDemandRules(LotAppointment $lotAppointment): array
    {
        return [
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
            'title' => ['nullable', 'string', 'max:50'],
            'sub_title' => ['nullable', 'string', 'max:255'],
            'send_documents' => ['nullable', 'boolean'],
        ];
    }

    private function abortUnlessGlobalPlusBookingIsAvailable(LotAppointment $lotAppointment): void
    {
        $lotAppointment->loadMissing('appointment');

        abort_unless(
            filled($lotAppointment->appointment_id)
            && $lotAppointment->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL,
            422,
            'Le dossier doit être placé physiquement avant l’envoi Global+.'
        );
    }

    private function canCreateGlobalPlusDemand(LotAppointment $lotAppointment): bool
    {
        return filled($lotAppointment->appointment_id)
            && ! GlobalPlusAppointmentService::isProcessing($lotAppointment)
            && ! in_array($lotAppointment->global_plus_status, [GlobalPlusAppointmentService::STATUS_CREATION_UNCERTAIN, GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY], true)
            && $lotAppointment->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL
            && (! filled($lotAppointment->global_plus_demand_id) || $lotAppointment->global_plus_status === GlobalPlusAppointmentService::STATUS_APPOINTMENT_FAILED);
    }

    private function globalPlusStatusLabel(LotAppointment $lotAppointment): string
    {
        if ($lotAppointment->global_plus_status === GlobalPlusAppointmentService::STATUS_ADDED_MANUALLY) {
            return 'Ajouté à la main';
        }
        if (GlobalPlusAppointmentService::isProcessing($lotAppointment)) {
            return $lotAppointment->global_plus_status === GlobalPlusAppointmentService::STATUS_CREATION_PENDING
                ? 'Création Global+ en attente / en cours' : 'Dossier créé, affectation en cours';
        }
        if ($lotAppointment->global_plus_status === GlobalPlusAppointmentService::STATUS_CREATION_UNCERTAIN) {
            return 'Création à vérifier avec Global+';
        }
        if (filled($lotAppointment->global_plus_demand_id)) {
            return match ($lotAppointment->global_plus_status) {
                GlobalPlusAppointmentService::STATUS_DOCUMENTS_SYNCED => 'Créé, documents synchronisés',
                GlobalPlusAppointmentService::STATUS_DOCUMENTS_FAILED => 'Créé, erreur documents',
                GlobalPlusAppointmentService::STATUS_APPOINTMENT_FAILED => 'Créé, technicien non confirmé',
                GlobalPlusAppointmentService::STATUS_APPOINTMENT_SENT => 'Affectation envoyée, non vérifiée',
                default => 'Créé dans Global+',
            };
        }

        if ($lotAppointment->global_plus_status === GlobalPlusAppointmentService::STATUS_FAILED) {
            return 'Erreur Global+';
        }

        if ($lotAppointment->added_to_global_plus) {
            return 'Marqué localement';
        }

        return 'Non créé';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeBookingGlobalPlus(?LotAppointment $lotAppointment): ?array
    {
        if (! $lotAppointment) {
            return null;
        }

        $lotAppointment->loadMissing([
            'lot.service',
            'lot.coffracServiceAlias',
            'service',
            'appointment.technician',
            'appointment.service',
        ]);

        if (
            $lotAppointment->processing_mode !== LotAppointment::PROCESSING_MODE_PHYSICAL
            || ! filled($lotAppointment->appointment_id)
        ) {
            return null;
        }

        $service = $lotAppointment->service
            ?: $lotAppointment->lot?->service
            ?: $lotAppointment->appointment?->service;

        $customerName = $this->appointmentRequestDisplayName([
            'first_name' => $lotAppointment->customer_first_name,
            'last_name' => $lotAppointment->customer_last_name,
            'company_name' => $lotAppointment->company_name,
            'site_name' => $lotAppointment->site_name,
            'is_lot' => true,
        ]);

        return [
            'id' => $lotAppointment->id,
            'lot_id' => $lotAppointment->lot_id,
            'lot_name' => $lotAppointment->lot?->name,
            'row_number' => $lotAppointment->row_number,
            'customer_name' => $customerName,
            'company_name' => $lotAppointment->company_name,
            'site_name' => $lotAppointment->site_name,
            'installer_name' => $lotAppointment->installer_name,
            'installer_siren' => $lotAppointment->installer_siren,
            'internal_reference' => $lotAppointment->internalReference(),
            'customer_email' => $lotAppointment->customer_email,
            'beneficiary_address' => $lotAppointment->beneficiary_address,
            'beneficiary_postal_code' => $lotAppointment->beneficiary_postal_code,
            'beneficiary_city' => $lotAppointment->beneficiary_city,
            'service_label' => $service ? $service->display_type.' - '.$service->name : null,
            'appointment_id' => $lotAppointment->appointment_id,
            'global_plus_references_url' => route('planner.book.lots.appointments.global-plus.references', $lotAppointment),
            'global_plus_store_url' => route('planner.book.lots.appointments.global-plus.store', $lotAppointment),
            'global_plus_documents_sync_url' => route('planner.book.lots.appointments.global-plus.documents.sync', $lotAppointment),
            'added_to_global_plus' => (bool) $lotAppointment->added_to_global_plus,
            'global_plus_demand_id' => $lotAppointment->global_plus_demand_id,
            'global_plus_intervention_id' => $lotAppointment->global_plus_intervention_id,
            'global_plus_status' => $lotAppointment->global_plus_status,
            'global_plus_processing' => GlobalPlusAppointmentService::isProcessing($lotAppointment),
            'global_plus_status_url' => route('planner.book.lots.appointments.global-plus.status', $lotAppointment),
            'global_plus_status_label' => $this->globalPlusStatusLabel($lotAppointment),
            'global_plus_error_message' => $lotAppointment->global_plus_error_message,
            'can_create_global_plus' => $this->canCreateGlobalPlusDemand($lotAppointment),
            'can_sync_global_plus_documents' => filled($lotAppointment->global_plus_demand_id),
            'documents_count' => $lotAppointment->documents()->count(),
        ];
    }

    private function forgetRouteMetricsForAppointmentChange(
        ?int $previousTechnicianId,
        int $newTechnicianId,
        ?string $previousDate,
        ?string $newDate
    ): void {
        $technicianIds = collect([$previousTechnicianId, $newTechnicianId])
            ->filter()
            ->map(fn (int $id): int => $id)
            ->unique()
            ->values();

        $serviceDates = collect([$previousDate, $newDate])
            ->filter()
            ->unique()
            ->values();

        if ($technicianIds->isEmpty() || $serviceDates->isEmpty()) {
            return;
        }

        TechnicianDailyRouteMetric::query()
            ->whereIn('technician_id', $technicianIds->all())
            ->whereIn('service_date', $serviceDates->all())
            ->delete();
    }

    private function technicianSupportsService(int $technicianId, int $serviceId): bool
    {
        return User::query()
            ->whereKey($technicianId)
            ->where('role', 2)
            ->where('admin', false)
            ->whereHas('services', fn ($query) => $query->where('services.id', $serviceId))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $manualAppointment
     * @return array<string, mixed>|null
     */
    private function manualAppointmentFromPayload(array $manualAppointment): ?array
    {
        $service = Service::query()->find($manualAppointment['service_id'] ?? null);

        if (! $service) {
            return null;
        }

        $normalizedPayload = [
            'first_name' => trim((string) $manualAppointment['first_name']),
            'last_name' => trim((string) $manualAppointment['last_name']),
            'phone' => trim((string) $manualAppointment['phone']),
            'address' => trim((string) $manualAppointment['address']),
            'department_code' => strtoupper(trim((string) $manualAppointment['department_code'])),
            'latitude' => (float) $manualAppointment['latitude'],
            'longitude' => (float) $manualAppointment['longitude'],
            'service_id' => (int) $service->id,
        ];

        return [
            'id' => 'manual-'.hash('sha1', json_encode($normalizedPayload, JSON_THROW_ON_ERROR)),
            'source' => 'RDV manuel',
            'first_name' => $normalizedPayload['first_name'],
            'last_name' => $normalizedPayload['last_name'],
            'phone' => $normalizedPayload['phone'],
            'address' => $normalizedPayload['address'],
            'department_code' => $normalizedPayload['department_code'],
            'latitude' => $normalizedPayload['latitude'],
            'longitude' => $normalizedPayload['longitude'],
            'preferred_starts_at' => null,
            'is_manual' => true,
            'service' => [
                'id' => $service->id,
                'type' => $service->type,
                'name' => $service->name,
                'average_duration_minutes' => $service->average_duration_minutes,
            ],
        ];
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @return Collection<int, array<string, mixed>>
     */
    private function calendarEvents(Collection $appointments, ?int $replacementAppointmentId = null): Collection
    {
        $appointmentsByTechnicianAndDay = $appointments
            ->groupBy(fn (Appointment $appointment): string => $appointment->technician_id.'|'.$appointment->starts_at?->toDateString());
        $documentsByAppointment = app(AppointmentDocumentSerializer::class)->forAppointments($appointments);
        $commentsByAppointment = config('crm.v2_enabled')
            ? app(AppointmentComments::class)->forAppointments($appointments) : [];

        return $appointments->map(function (Appointment $appointment) use ($appointmentsByTechnicianAndDay, $documentsByAppointment, $commentsByAppointment, $replacementAppointmentId): array {
            $serviceLabel = $appointment->service
                ? $appointment->service->display_type.' - '.$appointment->service->name
                : 'Prestation';
            $isReplacementTarget = $replacementAppointmentId !== null && (int) $appointment->id === $replacementAppointmentId;
            $sameDayAppointments = $appointmentsByTechnicianAndDay
                ->get($appointment->technician_id.'|'.$appointment->starts_at?->toDateString(), collect())
                ->sortBy('starts_at')
                ->values();
            $previousAppointment = $sameDayAppointments
                ->filter(fn (Appointment $candidate): bool => $candidate->starts_at?->lt($appointment->starts_at))
                ->last();
            $originLat = $previousAppointment ? $previousAppointment->latitude : $appointment->technician?->latitude;
            $originLng = $previousAppointment ? $previousAppointment->longitude : $appointment->technician?->longitude;
            $externalPayload = is_array($appointment->external_payload) ? $appointment->external_payload : [];

            return [
                'id' => $appointment->id,
                'title' => $appointment->technician?->full_name_with_departments.' | '.$serviceLabel,
                'start' => AppointmentDateTime::formatStored($appointment->starts_at),
                'end' => AppointmentDateTime::formatStored($appointment->ends_at),
                'backgroundColor' => $appointment->status === Appointment::STATUS_PROBLEM ? '#fff7ed' : '#9ccfe3',
                'borderColor' => $isReplacementTarget ? '#faff00' : ($appointment->status === Appointment::STATUS_PROBLEM ? '#f97316' : '#31424c'),
                'textColor' => $appointment->status === Appointment::STATUS_PROBLEM ? '#9a3412' : '#31424c',
                'classNames' => $isReplacementTarget ? ['appointment-replacement-target'] : [],
                'extendedProps' => [
                    'technician_id' => $appointment->technician_id,
                    'technician_name' => $appointment->technician?->full_name_with_departments,
                    'technician_full_name' => $appointment->technician?->full_name,
                    'technician_address' => $appointment->technician?->address,
                    'technician_latitude' => $appointment->technician?->latitude ? (float) $appointment->technician->latitude : null,
                    'technician_longitude' => $appointment->technician?->longitude ? (float) $appointment->technician->longitude : null,
                    'service_label' => $serviceLabel,
                    'service_id' => $appointment->service_id,
                    'is_replacement_target' => $isReplacementTarget,
                    'external_source' => $appointment->external_source,
                    'external_reference' => $appointment->external_reference,
                    'customer_name' => trim($appointment->customer_first_name.' '.$appointment->customer_last_name),
                    'customer_phone' => $appointment->customer_phone,
                    'address' => $appointment->address,
                    'latitude' => $appointment->latitude,
                    'longitude' => $appointment->longitude,
                    'duration_minutes' => (int) $appointment->duration_minutes,
                    'comment' => $appointment->comment,
                    'status' => $appointment->status,
                    'problem_reported_at' => $appointment->problem_reported_at?->toIso8601String(),
                    'problem_type' => data_get($externalPayload, 'problem_type') ?: data_get($externalPayload, 'techcalendar_problem.problem_type'),
                    'problem_comment' => data_get($externalPayload, 'problem_comment') ?: data_get($externalPayload, 'techcalendar_problem.comment'),
                    'recall_date' => data_get($externalPayload, 'recall_date') ?: data_get($externalPayload, 'techcalendar_problem.recall_date'),
                    'recall_time' => data_get($externalPayload, 'recall_time') ?: data_get($externalPayload, 'techcalendar_problem.recall_time'),
                    'recall_at' => data_get($externalPayload, 'recall_at') ?: data_get($externalPayload, 'date_rappel'),
                    'origin_label' => $previousAppointment ? 'rdv précédent' : 'domicile',
                    'origin_latitude' => $originLat,
                    'origin_longitude' => $originLng,
                    'origin_name' => $previousAppointment
                        ? trim($previousAppointment->customer_first_name.' '.$previousAppointment->customer_last_name)
                        : 'Domicile',
                    'comments' => $commentsByAppointment[$appointment->id] ?? $this->externalComments($appointment),
                    'documents' => $documentsByAppointment[$appointment->id] ?? [],
                ],
            ];
        })->values();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function externalComments(Appointment $appointment): array
    {
        if (config('crm.v2_enabled')) {
            return app(AppointmentComments::class)->forAppointments(collect([$appointment]))[$appointment->id] ?? [];
        }

        $comments = data_get($appointment->external_payload, 'comments', []);

        return is_array($comments) ? array_values($comments) : [];
    }

    /**
     * @param  Collection<int, User>  $technicians
     * @param  Collection<int, Appointment>  $appointments
     * @param  array<string, mixed>  $crmAppointment
     * @return array<int, array<string, mixed>>
     */
    private function buildSlotSuggestions(
        Collection $technicians,
        Collection $appointments,
        array $crmAppointment,
        MapboxDrivingRouteService $drivingRoutes,
        ?Carbon $windowStart = null,
        ?Carbon $windowEnd = null,
    ): array {
        if (DossierLocation::point($crmAppointment['latitude'] ?? null, $crmAppointment['longitude'] ?? null) === null) {
            return [];
        }
        $technicians = $technicians->filter(fn ($technician) => DossierLocation::point($technician->latitude, $technician->longitude) !== null);
        $durationMinutes = (int) ($crmAppointment['service']['average_duration_minutes'] ?? 60);
        $durationMinutes = max(30, $durationMinutes);
        $preferredStartsAt = $this->preferredStartsAt($crmAppointment);

        if ($preferredStartsAt) {
            if ($windowStart && $windowEnd && ! $preferredStartsAt->betweenIncluded($windowStart, $windowEnd)) {
                return [];
            }

            return $this->buildPreferredSlotSuggestions(
                $technicians,
                $appointments,
                $crmAppointment,
                $durationMinutes,
                $preferredStartsAt,
                $drivingRoutes
            );
        }

        $startDate = $windowStart?->copy()->startOfDay() ?? now(AppointmentDateTime::TIMEZONE)->startOfDay();
        $endDate = $windowEnd?->copy() ?? $startDate->copy()->addWeeks(2);
        $today = now(AppointmentDateTime::TIMEZONE)->startOfDay();

        if ($startDate->lt($today)) {
            $startDate = $today;
        }

        $days = collect();

        for ($date = $startDate->copy(); $date->lt($endDate); $date->addDay()) {
            if ($this->isSuggestionDay($date)) {
                $days->push($date->copy());
            }
        }

        $appointmentsByTechnician = $appointments
            ->filter(fn (Appointment $appointment): bool => $appointment->starts_at?->betweenIncluded($startDate, $endDate))
            ->groupBy('technician_id');

        return $technicians
            ->flatMap(function (User $technician) use ($days, $appointmentsByTechnician, $crmAppointment, $durationMinutes, $drivingRoutes): array {
                $dailySuggestions = [];

                foreach ($days as $date) {
                    $dayAppointments = $appointmentsByTechnician
                        ->get($technician->id, collect())
                        ->filter(fn (Appointment $appointment): bool => $appointment->starts_at?->isSameDay($date))
                        ->sortBy('starts_at')
                        ->values();
                    $suggestions = $this->suggestSlotsForDay(
                        $technician,
                        $dayAppointments,
                        $crmAppointment,
                        $durationMinutes,
                        $date,
                        $drivingRoutes
                    );

                    array_push($dailySuggestions, ...$suggestions);
                }

                return $dailySuggestions;
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $crmAppointment
     */
    private function preferredStartsAt(array $crmAppointment): ?Carbon
    {
        if (empty($crmAppointment['preferred_starts_at'])) {
            return null;
        }

        return AppointmentDateTime::parse($crmAppointment['preferred_starts_at']);
    }

    /**
     * @param  Collection<int, User>  $technicians
     * @param  Collection<int, Appointment>  $appointments
     * @param  array<string, mixed>  $crmAppointment
     * @return array<int, array<string, mixed>>
     */
    private function buildPreferredSlotSuggestions(
        Collection $technicians,
        Collection $appointments,
        array $crmAppointment,
        int $durationMinutes,
        Carbon $preferredStartsAt,
        MapboxDrivingRouteService $drivingRoutes
    ): array {
        if (! $this->isSuggestionDay($preferredStartsAt) || $preferredStartsAt->lt(now())) {
            return [];
        }

        $appointmentsByTechnician = $appointments
            ->filter(fn (Appointment $appointment): bool => (bool) $appointment->starts_at?->isSameDay($preferredStartsAt))
            ->groupBy('technician_id');

        return $technicians
            ->map(fn (User $technician): ?array => $this->suggestPreferredSlotForDay(
                $technician,
                $appointmentsByTechnician
                    ->get($technician->id, collect())
                    ->sortBy('starts_at')
                    ->values(),
                $crmAppointment,
                $durationMinutes,
                $preferredStartsAt,
                $drivingRoutes
            ))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array<string, mixed>  $crmAppointment
     * @return array<int, array<string, mixed>>
     */
    private function suggestSlotsForDay(
        User $technician,
        Collection $dayAppointments,
        array $crmAppointment,
        int $durationMinutes,
        Carbon $date,
        MapboxDrivingRouteService $drivingRoutes
    ): array {
        if ($dayAppointments->contains(fn (Appointment $row): bool => $row->latitude === null || $row->longitude === null)) {
            return []; // Cannot promise travel feasibility for an unknown location.
        }
        $dayStart = AppointmentDateTime::parse($date->format('Y-m-d').' '.($technician->day_start_time ?: '08:00'));
        $dayEnd = AppointmentDateTime::parse($date->format('Y-m-d').' '.($technician->day_end_time ?: '17:00'));

        if ($this->technicianHasLoadedAbsenceOverlap($technician, $dayStart, $dayEnd)) {
            return [];
        }

        if ($date->isSameDay(now()) && $dayStart->lt(now())) {
            $dayStart = now(AppointmentDateTime::TIMEZONE)->addMinutes(15);
        }

        if ($dayStart->gte($dayEnd)) {
            return [];
        }

        $destination = [
            'lat' => (float) $crmAppointment['latitude'],
            'lng' => (float) $crmAppointment['longitude'],
            'label' => $this->appointmentRequestDisplayName($crmAppointment),
        ];
        $home = [
            'lat' => (float) $technician->latitude,
            'lng' => (float) $technician->longitude,
            'label' => 'Domicile',
        ];

        if ($dayAppointments->isEmpty()) {
            $suggestion = $this->buildEarliestSuggestionInGap(
                technician: $technician,
                dayAppointments: $dayAppointments,
                crmAppointment: $crmAppointment,
                date: $date,
                originAvailableAt: $dayStart,
                origin: $home,
                previousAppointment: null,
                nextAppointment: null,
                dayStart: $dayStart,
                dayEnd: $dayEnd,
                destination: $destination,
                durationMinutes: $durationMinutes,
                drivingRoutes: $drivingRoutes,
                originLabel: 'domicile',
            );

            return $suggestion ? [$suggestion] : [];
        }

        $suggestions = [];

        foreach ($dayAppointments as $index => $nextAppointment) {
            $previousAppointment = $index > 0 ? $dayAppointments->get($index - 1) : null;
            $origin = $previousAppointment ? $this->appointmentRoutePoint($previousAppointment) : $home;
            $suggestion = $this->buildLatestSuggestionInGap(
                technician: $technician,
                dayAppointments: $dayAppointments,
                crmAppointment: $crmAppointment,
                date: $date,
                originAvailableAt: $previousAppointment?->ends_at ?: $dayStart,
                origin: $origin,
                previousAppointment: $previousAppointment,
                nextAppointment: $nextAppointment,
                dayStart: $dayStart,
                dayEnd: $dayEnd,
                destination: $destination,
                durationMinutes: $durationMinutes,
                drivingRoutes: $drivingRoutes,
                originLabel: $previousAppointment ? 'rdv précédent' : 'domicile',
            );

            if ($suggestion) {
                $suggestions[] = $suggestion;
            }
        }

        foreach ($dayAppointments as $index => $previousAppointment) {
            $nextAppointment = $dayAppointments->get($index + 1);
            $suggestion = $this->buildEarliestSuggestionInGap(
                technician: $technician,
                dayAppointments: $dayAppointments,
                crmAppointment: $crmAppointment,
                date: $date,
                originAvailableAt: $previousAppointment->ends_at,
                origin: $this->appointmentRoutePoint($previousAppointment),
                previousAppointment: $previousAppointment,
                nextAppointment: $nextAppointment,
                dayStart: $dayStart,
                dayEnd: $dayEnd,
                destination: $destination,
                durationMinutes: $durationMinutes,
                drivingRoutes: $drivingRoutes,
                originLabel: 'rdv précédent',
            );

            if ($suggestion) {
                $suggestions[] = $suggestion;
            }
        }

        return collect($suggestions)
            ->unique(fn (array $suggestion): string => $suggestion['id'])
            ->sortBy('start')
            ->values()
            ->all();
    }

    /**
     * @return array{lat: float, lng: float, label: string}
     */
    private function appointmentRoutePoint(Appointment $appointment): array
    {
        return [
            'lat' => (float) $appointment->latitude,
            'lng' => (float) $appointment->longitude,
            'label' => trim($appointment->customer_first_name.' '.$appointment->customer_last_name),
        ];
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array<string, mixed>  $crmAppointment
     * @param  array{lat: float, lng: float, label: string}  $origin
     * @param  array{lat: float, lng: float, label: string}  $destination
     * @return array<string, mixed>|null
     */
    private function buildEarliestSuggestionInGap(
        User $technician,
        Collection $dayAppointments,
        array $crmAppointment,
        Carbon $date,
        Carbon $originAvailableAt,
        array $origin,
        ?Appointment $previousAppointment,
        ?Appointment $nextAppointment,
        Carbon $dayStart,
        Carbon $dayEnd,
        array $destination,
        int $durationMinutes,
        MapboxDrivingRouteService $drivingRoutes,
        string $originLabel,
    ): ?array {
        $travelTo = $drivingRoutes->estimate($origin['lat'], $origin['lng'], $destination['lat'], $destination['lng']);
        $travelAfter = $this->travelAfterSuggestion($technician, $destination, $nextAppointment, $drivingRoutes);
        $earliestStart = $this->roundUpToNextHalfHour(
            $originAvailableAt->copy()
                ->addMinutes((int) $travelTo['duration_minutes'])
                ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES)
        );
        $latestEnd = $this->latestSuggestionEnd($dayEnd, $nextAppointment, $travelAfter);
        $latestStart = $this->roundDownToPreviousHalfHour($latestEnd->copy()->subMinutes($durationMinutes));

        for ($startsAt = $earliestStart->copy(); $startsAt->lte($latestStart); $startsAt->addMinutes(30)) {
            $suggestion = $this->buildSuggestionAt(
                technician: $technician,
                dayAppointments: $dayAppointments,
                crmAppointment: $crmAppointment,
                date: $date,
                startsAt: $startsAt,
                originAvailableAt: $originAvailableAt,
                origin: $origin,
                previousAppointment: $previousAppointment,
                nextAppointment: $nextAppointment,
                dayStart: $dayStart,
                dayEnd: $dayEnd,
                destination: $destination,
                durationMinutes: $durationMinutes,
                drivingRoutes: $drivingRoutes,
                originLabel: $originLabel,
                travelTo: $travelTo,
                travelAfter: $travelAfter,
            );

            if ($suggestion) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array<string, mixed>  $crmAppointment
     * @param  array{lat: float, lng: float, label: string}  $origin
     * @param  array{lat: float, lng: float, label: string}  $destination
     * @return array<string, mixed>|null
     */
    private function buildLatestSuggestionInGap(
        User $technician,
        Collection $dayAppointments,
        array $crmAppointment,
        Carbon $date,
        Carbon $originAvailableAt,
        array $origin,
        ?Appointment $previousAppointment,
        ?Appointment $nextAppointment,
        Carbon $dayStart,
        Carbon $dayEnd,
        array $destination,
        int $durationMinutes,
        MapboxDrivingRouteService $drivingRoutes,
        string $originLabel,
    ): ?array {
        $travelTo = $drivingRoutes->estimate($origin['lat'], $origin['lng'], $destination['lat'], $destination['lng']);
        $travelAfter = $this->travelAfterSuggestion($technician, $destination, $nextAppointment, $drivingRoutes);
        $earliestStart = $this->roundUpToNextHalfHour(
            $originAvailableAt->copy()
                ->addMinutes((int) $travelTo['duration_minutes'])
                ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES)
        );
        $latestEnd = $this->latestSuggestionEnd($dayEnd, $nextAppointment, $travelAfter);
        $latestStart = $this->roundDownToPreviousHalfHour($latestEnd->copy()->subMinutes($durationMinutes));

        for ($startsAt = $latestStart->copy(); $startsAt->gte($earliestStart); $startsAt->subMinutes(30)) {
            $suggestion = $this->buildSuggestionAt(
                technician: $technician,
                dayAppointments: $dayAppointments,
                crmAppointment: $crmAppointment,
                date: $date,
                startsAt: $startsAt,
                originAvailableAt: $originAvailableAt,
                origin: $origin,
                previousAppointment: $previousAppointment,
                nextAppointment: $nextAppointment,
                dayStart: $dayStart,
                dayEnd: $dayEnd,
                destination: $destination,
                durationMinutes: $durationMinutes,
                drivingRoutes: $drivingRoutes,
                originLabel: $originLabel,
                travelTo: $travelTo,
                travelAfter: $travelAfter,
            );

            if ($suggestion) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $travelAfter
     */
    private function latestSuggestionEnd(Carbon $dayEnd, ?Appointment $nextAppointment, array $travelAfter): Carbon
    {
        $boundary = $nextAppointment?->starts_at ?: $dayEnd;

        return $boundary->copy()
            ->subMinutes((int) $travelAfter['duration_minutes'])
            ->subMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES);
    }

    /**
     * @param  array{lat: float, lng: float, label: string}  $destination
     * @return array<string, mixed>
     */
    private function travelAfterSuggestion(
        User $technician,
        array $destination,
        ?Appointment $nextAppointment,
        MapboxDrivingRouteService $drivingRoutes
    ): array {
        if ($nextAppointment) {
            return $drivingRoutes->estimate(
                $destination['lat'],
                $destination['lng'],
                (float) $nextAppointment->latitude,
                (float) $nextAppointment->longitude
            );
        }

        return $drivingRoutes->estimate(
            $destination['lat'],
            $destination['lng'],
            (float) $technician->latitude,
            (float) $technician->longitude
        );
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array<string, mixed>  $crmAppointment
     * @param  array{lat: float, lng: float, label: string}  $origin
     * @param  array{lat: float, lng: float, label: string}  $destination
     * @param  array<string, mixed>  $travelTo
     * @param  array<string, mixed>  $travelAfter
     * @return array<string, mixed>|null
     */
    private function buildSuggestionAt(
        User $technician,
        Collection $dayAppointments,
        array $crmAppointment,
        Carbon $date,
        Carbon $startsAt,
        Carbon $originAvailableAt,
        array $origin,
        ?Appointment $previousAppointment,
        ?Appointment $nextAppointment,
        Carbon $dayStart,
        Carbon $dayEnd,
        array $destination,
        int $durationMinutes,
        MapboxDrivingRouteService $drivingRoutes,
        string $originLabel,
        array $travelTo,
        array $travelAfter,
    ): ?array {
        $startsAt = $startsAt->copy();
        $endsAt = $startsAt->copy()->addMinutes($durationMinutes);
        $earliestStart = $originAvailableAt->copy()
            ->addMinutes((int) $travelTo['duration_minutes'])
            ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES);
        $latestEnd = $this->latestSuggestionEnd($dayEnd, $nextAppointment, $travelAfter);

        if ($startsAt->lt($dayStart) || $startsAt->lt($earliestStart) || $endsAt->gt($latestEnd)) {
            return null;
        }

        if ($this->technicianHasLoadedAbsenceOverlap($technician, $startsAt, $endsAt)) {
            return null;
        }

        if (! $this->technicianKeepsLunchBreak(
            $technician,
            $dayAppointments,
            $dayStart,
            $dayEnd,
            $startsAt,
            $endsAt,
            $destination,
            $drivingRoutes
        )) {
            return null;
        }

        return $this->suggestionPayload(
            technician: $technician,
            crmAppointment: $crmAppointment,
            date: $date,
            startsAt: $startsAt,
            durationMinutes: $durationMinutes,
            origin: $origin,
            originLabel: $originLabel,
            travelTo: $travelTo,
            travelAfter: $travelAfter,
            previousAppointment: $previousAppointment,
            nextAppointment: $nextAppointment,
            drivingRoutes: $drivingRoutes,
        );
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array<string, mixed>  $crmAppointment
     * @return array<string, mixed>|null
     */
    private function suggestPreferredSlotForDay(
        User $technician,
        Collection $dayAppointments,
        array $crmAppointment,
        int $durationMinutes,
        Carbon $preferredStartsAt,
        MapboxDrivingRouteService $drivingRoutes
    ): ?array {
        if ($dayAppointments->contains(fn (Appointment $row): bool => $row->latitude === null || $row->longitude === null)) {
            return null;
        }
        $dayStart = AppointmentDateTime::parse($preferredStartsAt->format('Y-m-d').' '.($technician->day_start_time ?: '08:00'));
        $dayEnd = AppointmentDateTime::parse($preferredStartsAt->format('Y-m-d').' '.($technician->day_end_time ?: '17:00'));
        $startsAt = $this->roundUpToNextHalfHour($preferredStartsAt);
        $endsAt = $startsAt->copy()->addMinutes($durationMinutes);

        if ($this->technicianHasLoadedAbsenceOverlap($technician, $startsAt, $endsAt)) {
            return null;
        }

        if ($startsAt->lt($dayStart) || $endsAt->gt($dayEnd)) {
            return null;
        }

        $previousAppointment = $dayAppointments
            ->filter(fn (Appointment $appointment): bool => (bool) $appointment->starts_at?->lt($startsAt))
            ->last();

        if ($previousAppointment && $previousAppointment->ends_at?->gt($startsAt)) {
            return null;
        }

        $nextAppointment = $dayAppointments
            ->first(fn (Appointment $appointment): bool => (bool) $appointment->starts_at?->gte($startsAt));

        if ($nextAppointment && $nextAppointment->starts_at?->lt($endsAt)) {
            return null;
        }

        $origin = $previousAppointment ? [
            'lat' => (float) $previousAppointment->latitude,
            'lng' => (float) $previousAppointment->longitude,
            'label' => trim($previousAppointment->customer_first_name.' '.$previousAppointment->customer_last_name),
        ] : [
            'lat' => (float) $technician->latitude,
            'lng' => (float) $technician->longitude,
            'label' => 'Domicile',
        ];
        $originAvailableAt = $previousAppointment?->ends_at ?: $dayStart;
        $originLabel = $previousAppointment ? 'rdv précédent' : 'domicile';
        $destination = [
            'lat' => (float) $crmAppointment['latitude'],
            'lng' => (float) $crmAppointment['longitude'],
        ];
        $travelTo = $drivingRoutes->estimate($origin['lat'], $origin['lng'], $destination['lat'], $destination['lng']);

        if ($originAvailableAt->copy()
            ->addMinutes((int) $travelTo['duration_minutes'])
            ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES)
            ->gt($startsAt)
        ) {
            return null;
        }

        if ($nextAppointment) {
            $travelAfter = $drivingRoutes->estimate(
                $destination['lat'],
                $destination['lng'],
                (float) $nextAppointment->latitude,
                (float) $nextAppointment->longitude
            );

            if ($endsAt->copy()
                ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES)
                ->addMinutes((int) $travelAfter['duration_minutes'])
                ->gt($nextAppointment->starts_at)
            ) {
                return null;
            }
        } else {
            $travelAfter = $drivingRoutes->estimate(
                $destination['lat'],
                $destination['lng'],
                (float) $technician->latitude,
                (float) $technician->longitude
            );

            if ($endsAt->copy()
                ->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES)
                ->addMinutes((int) $travelAfter['duration_minutes'])
                ->gt($dayEnd)
            ) {
                return null;
            }
        }

        if (! $this->technicianKeepsLunchBreak(
            $technician,
            $dayAppointments,
            $dayStart,
            $dayEnd,
            $startsAt,
            $endsAt,
            [
                'lat' => (float) $crmAppointment['latitude'],
                'lng' => (float) $crmAppointment['longitude'],
                'label' => $this->appointmentRequestDisplayName($crmAppointment),
            ],
            $drivingRoutes
        )) {
            return null;
        }

        return $this->suggestionPayload(
            technician: $technician,
            crmAppointment: $crmAppointment,
            date: $preferredStartsAt,
            startsAt: $startsAt,
            durationMinutes: $durationMinutes,
            origin: $origin,
            originLabel: $originLabel,
            travelTo: $travelTo,
            travelAfter: $travelAfter,
            previousAppointment: $previousAppointment,
            nextAppointment: $nextAppointment,
            isPreferred: true,
            drivingRoutes: $drivingRoutes,
        );
    }

    private function roundUpToNextHalfHour(Carbon $date): Carbon
    {
        $intervalSeconds = 30 * 60;
        $timestamp = $date->getTimestamp();
        $roundedTimestamp = intdiv($timestamp + $intervalSeconds - 1, $intervalSeconds) * $intervalSeconds;

        return Carbon::createFromTimestamp($roundedTimestamp, $date->getTimezone());
    }

    private function roundDownToPreviousHalfHour(Carbon $date): Carbon
    {
        $intervalSeconds = 30 * 60;
        $timestamp = $date->getTimestamp();
        $roundedTimestamp = intdiv($timestamp, $intervalSeconds) * $intervalSeconds;

        return Carbon::createFromTimestamp($roundedTimestamp, $date->getTimezone());
    }

    /**
     * @param  Collection<int, Appointment>  $dayAppointments
     * @param  array{lat: float, lng: float, label: string}  $proposalDestination
     */
    private function technicianKeepsLunchBreak(
        User $technician,
        Collection $dayAppointments,
        Carbon $dayStart,
        Carbon $dayEnd,
        Carbon $proposalStartsAt,
        Carbon $proposalEndsAt,
        array $proposalDestination,
        MapboxDrivingRouteService $drivingRoutes
    ): bool {
        $breakDurationMinutes = max(0, (int) ($technician->break_duration_minutes ?? 0));

        if ($breakDurationMinutes === 0) {
            return true;
        }

        $breakWindowStart = AppointmentDateTime::parse($dayStart->format('Y-m-d').' '.self::BREAK_WINDOW_START);
        $breakWindowEnd = AppointmentDateTime::parse($dayStart->format('Y-m-d').' '.self::BREAK_WINDOW_END);

        if ($breakWindowEnd->lte($dayStart) || $breakWindowStart->gte($dayEnd)) {
            return true;
        }

        $visits = $dayAppointments
            ->map(fn (Appointment $appointment): array => [
                'starts_at' => $appointment->starts_at,
                'ends_at' => $appointment->ends_at,
                'lat' => (float) $appointment->latitude,
                'lng' => (float) $appointment->longitude,
            ])
            ->push([
                'starts_at' => $proposalStartsAt->copy(),
                'ends_at' => $proposalEndsAt->copy(),
                'lat' => $proposalDestination['lat'],
                'lng' => $proposalDestination['lng'],
            ])
            ->filter(fn (array $visit): bool => $visit['starts_at'] instanceof Carbon && $visit['ends_at'] instanceof Carbon)
            ->sortBy('starts_at')
            ->values();

        $home = [
            'lat' => (float) $technician->latitude,
            'lng' => (float) $technician->longitude,
        ];
        $previousPoint = $home;
        $availableFrom = $dayStart->copy();

        foreach ($visits as $visit) {
            $routeToVisit = $drivingRoutes->estimate(
                $previousPoint['lat'],
                $previousPoint['lng'],
                (float) $visit['lat'],
                (float) $visit['lng']
            );
            $availableUntil = $visit['starts_at']->copy()
                ->subMinutes((int) $routeToVisit['duration_minutes'])
                ->subMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES);

            if ($this->breakFitsInInterval($availableFrom, $availableUntil, $breakWindowStart, $breakWindowEnd, $breakDurationMinutes)) {
                return true;
            }

            $availableFrom = $visit['ends_at']->copy()->addMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES);
            $previousPoint = [
                'lat' => (float) $visit['lat'],
                'lng' => (float) $visit['lng'],
            ];
        }

        $routeHome = $drivingRoutes->estimate(
            $previousPoint['lat'],
            $previousPoint['lng'],
            $home['lat'],
            $home['lng']
        );
        $availableUntil = $dayEnd->copy()
            ->subMinutes((int) $routeHome['duration_minutes'])
            ->subMinutes(self::APPOINTMENT_TRANSITION_MARGIN_MINUTES);

        return $this->breakFitsInInterval($availableFrom, $availableUntil, $breakWindowStart, $breakWindowEnd, $breakDurationMinutes);
    }

    private function breakFitsInInterval(
        Carbon $availableFrom,
        Carbon $availableUntil,
        Carbon $breakWindowStart,
        Carbon $breakWindowEnd,
        int $breakDurationMinutes
    ): bool {
        $startsAt = $availableFrom->greaterThan($breakWindowStart) ? $availableFrom : $breakWindowStart;
        $endsAt = $availableUntil->lessThan($breakWindowEnd) ? $availableUntil : $breakWindowEnd;

        return $startsAt->lt($endsAt) && $endsAt->diffInMinutes($startsAt, true) >= $breakDurationMinutes;
    }

    private function isSuggestionDay(Carbon $date): bool
    {
        return ! $date->isSaturday() && ! $date->isSunday();
    }

    private function absenceOverlapForTechnician(int $technicianId, Carbon $startsAt, Carbon $endsAt): ?TechnicianAbsence
    {
        return TechnicianAbsence::query()
            ->where('technician_id', $technicianId)
            ->where('starts_at', '<=', $endsAt)
            ->where('ends_at', '>=', $startsAt)
            ->orderBy('starts_at')
            ->first();
    }

    private function technicianHasLoadedAbsenceOverlap(User $technician, Carbon $startsAt, Carbon $endsAt): bool
    {
        if (! $technician->relationLoaded('absences')) {
            return $this->absenceOverlapForTechnician((int) $technician->id, $startsAt, $endsAt) !== null;
        }

        return $technician->absences->contains(
            fn (TechnicianAbsence $absence): bool => $absence->starts_at?->lte($endsAt)
                && $absence->ends_at?->gte($startsAt)
        );
    }

    private function absenceLabel(TechnicianAbsence $absence): string
    {
        $startsOn = $absence->starts_at?->format('d/m/Y') ?? '-';
        $endsOn = $absence->ends_at?->format('d/m/Y') ?? '-';

        return "du {$startsOn} au {$endsOn}";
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
            && in_array($appointment->status, [
                LotAppointment::STATUS_PENDING,
                LotAppointment::STATUS_NEEDS_REVIEW,
            ], true);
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
     * @param  array{lat: float, lng: float, label: string}  $origin
     * @param  array<string, mixed>  $crmAppointment
     * @param  array<string, mixed>  $travelTo
     * @param  array<string, mixed>  $travelAfter
     * @return array<string, mixed>
     */
    private function suggestionPayload(
        User $technician,
        array $crmAppointment,
        Carbon $date,
        Carbon $startsAt,
        int $durationMinutes,
        array $origin,
        string $originLabel,
        array $travelTo,
        array $travelAfter,
        ?Appointment $previousAppointment,
        ?Appointment $nextAppointment,
        bool $isPreferred = false,
        ?MapboxDrivingRouteService $drivingRoutes = null,
    ): array {
        $kind = $isPreferred ? 'preferred' : 'suggestion';
        $endsAt = (clone $startsAt)->addMinutes($durationMinutes);
        $homeTravelTo = $travelTo;
        $returnHomeTravel = $travelAfter;

        if ($drivingRoutes && $technician->latitude !== null && $technician->longitude !== null) {
            $homeTravelTo = $drivingRoutes->estimate(
                (float) $technician->latitude,
                (float) $technician->longitude,
                (float) $crmAppointment['latitude'],
                (float) $crmAppointment['longitude'],
            );
            $returnHomeTravel = $drivingRoutes->estimate(
                (float) $crmAppointment['latitude'],
                (float) $crmAppointment['longitude'],
                (float) $technician->latitude,
                (float) $technician->longitude,
            );
        }

        return [
            'id' => sprintf('%s-%d-%s-%s', $kind, $technician->id, $date->format('Ymd'), $startsAt->format('Hi')),
            'title' => ($isPreferred ? 'Dispo client' : 'Proposition').' | '.$technician->full_name_with_departments,
            'start' => $startsAt->toIso8601String(),
            'end' => $endsAt->toIso8601String(),
            'extendedProps' => [
                'technician_id' => $technician->id,
                'technician_name' => $technician->full_name_with_departments,
                'technician_full_name' => $technician->full_name,
                'technician_address' => $technician->address,
                'technician_latitude' => $technician->latitude ? (float) $technician->latitude : null,
                'technician_longitude' => $technician->longitude ? (float) $technician->longitude : null,
                'is_suggestion' => true,
                'origin_label' => $originLabel,
                'origin_latitude' => $origin['lat'],
                'origin_longitude' => $origin['lng'],
                'origin_name' => $origin['label'],
                'latitude' => (float) $crmAppointment['latitude'],
                'longitude' => (float) $crmAppointment['longitude'],
                'address' => $crmAppointment['address'],
                'customer_name' => $this->appointmentRequestDisplayName($crmAppointment),
                'company_name' => $crmAppointment['company_name'] ?? null,
                'site_name' => $crmAppointment['site_name'] ?? null,
                'installer_name' => $crmAppointment['installer_name'] ?? null,
                'customer_phone' => $crmAppointment['phone'],
                'service_label' => $crmAppointment['service']
                    ? $crmAppointment['service']['name']
                    : ($crmAppointment['service_display_name'] ?? $crmAppointment['service_name'] ?? 'Prestation non renseignée'),
                'documents' => app(AppointmentDocumentSerializer::class)->normalize($crmAppointment['documents'] ?? []),
                'comments' => $crmAppointment['comments'] ?? [],
                'problem_type' => $crmAppointment['problem_type'] ?? null,
                'problem_comment' => $crmAppointment['problem_comment'] ?? null,
                'recall_date' => $crmAppointment['recall_date'] ?? null,
                'recall_time' => $crmAppointment['recall_time'] ?? null,
                'recall_at' => $crmAppointment['recall_at'] ?? null,
                'crm_appointment_id' => $crmAppointment['id'],
                'lot_appointment_id' => $crmAppointment['lot_appointment_id'] ?? null,
                'replace_appointment_id' => $crmAppointment['replace_appointment_id'] ?? null,
                'can_validate' => $crmAppointment['service'] !== null,
                'travel_to_distance_km' => round((float) $travelTo['distance_km'], 1),
                'travel_to_minutes' => (int) $travelTo['duration_minutes'],
                'travel_after_distance_km' => round((float) $travelAfter['distance_km'], 1),
                'travel_after_minutes' => (int) $travelAfter['duration_minutes'],
                'home_to_distance_km' => round((float) $homeTravelTo['distance_km'], 1),
                'home_to_minutes' => (int) $homeTravelTo['duration_minutes'],
                'return_home_distance_km' => round((float) $returnHomeTravel['distance_km'], 1),
                'return_home_minutes' => (int) $returnHomeTravel['duration_minutes'],
                'has_previous_appointment' => str_contains(mb_strtolower($originLabel), 'rdv'),
                'has_next_appointment' => $nextAppointment !== null,
                'duration_minutes' => $durationMinutes,
                'previous_appointment_id' => $previousAppointment?->id,
                'next_appointment_id' => $nextAppointment?->id,
                'preferred_locked' => $isPreferred,
            ],
        ];
    }

    /**
     * @param  array{state?: string, label?: string, detail?: string, count?: int}  $coffracStatus
     * @return array<int, array<string, mixed>>
     */
    private function externalAppointmentSources(array $coffracStatus): array
    {
        $reservedStatus = [
            'state' => 'not_configured',
            'label' => 'Connecteur à connecter',
            'detail' => 'Emplacement préparé pour une future application externe.',
            'count' => 0,
        ];

        return collect(app(ExternalAppointmentSourceRegistry::class)->all())
            ->map(function (array $source) use ($coffracStatus, $reservedStatus): array {
                $source['status'] = $source['key'] === CoffracAppointmentService::SOURCE
                    ? $coffracStatus
                    : [
                        ...$reservedStatus,
                        'label' => $source['label'].' à connecter',
                    ];

                return $source;
            })
            ->values()
            ->all();
    }

    private function canAccess(Request $request): bool
    {
        $user = $request->user();

        return (bool) $user && ($user->admin || in_array($user->role, [0, 1], true));
    }

    private function haversine(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $earthRadiusKm = 6371;
        $latDelta = deg2rad($toLat - $fromLat);
        $lngDelta = deg2rad($toLng - $fromLng);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($lngDelta / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
