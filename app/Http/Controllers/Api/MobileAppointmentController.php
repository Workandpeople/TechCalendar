<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tech\StoreOnSiteReportRequest;
use App\Models\Appointment;
use App\Services\Mobile\MobileAppointmentWorkspace;
use App\Services\Tech\TechnicianDocuments;
use App\Services\Tech\TechnicianOnSiteReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MobileAppointmentController extends Controller
{
    public function reportContext(Request $request, Appointment $appointment, MobileAppointmentWorkspace $workspace): JsonResponse
    {
        abort_unless(config('crm.v2_enabled'), 404);
        $details = $workspace->details($request->user(), $appointment);

        return response()->json(Arr::only($details, ['can_report', 'snapshot', 'report_context', 'context_signature'])
            + ['request_id' => (string) Str::uuid()]);
    }

    public function show(Request $request, Appointment $appointment, MobileAppointmentWorkspace $workspace): JsonResponse
    {
        abort_unless(config('crm.v2_enabled'), 404);
        $request->validate(['documents_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'archive_page' => ['nullable', 'integer', 'min:1', 'max:10000'], 'lot_documents_page' => ['nullable', 'integer', 'min:1', 'max:10000']]);

        return response()->json($workspace->details($request->user(), $appointment));
    }

    public function download(Request $request, Appointment $appointment, string $kind, int $document, TechnicianDocuments $documents): Response
    {
        abort_unless(config('crm.v2_enabled'), 404);

        return $documents->download($request->user(), $appointment, $kind, $document, $request->boolean('preview'));
    }

    public function report(StoreOnSiteReportRequest $request, Appointment $appointment, TechnicianOnSiteReports $reports): JsonResponse
    {
        $result = $reports->submit($request->user(), $appointment, $request->validated(), $request->file('photo'));

        return response()->json(['message' => 'Photo et signalement enregistres. Le dossier reste dans son statut actuel, en attente de la decision administrative.',
            'evidence_only' => (bool) ($result['evidence_only'] ?? false)]);
    }
}
