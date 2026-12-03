<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Models\LotAppointment;
use App\Services\Crm\DossierStatusCatalog;
use App\Services\Crm\LotFollowUp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class LotFollowUpController extends Controller
{
    public function preview(Request $request, LotAppointment $lotAppointment, LotFollowUp $followUp): JsonResponse
    {
        abort_unless(config('crm.v2_enabled'), 404);

        return response()->json($followUp->preview($request->user(), $lotAppointment))->header('Cache-Control', 'private, no-store');
    }

    public function planningNotes(Request $request, LotAppointment $lotAppointment, LotFollowUp $followUp): JsonResponse
    {
        return response()->json($followUp->context($request->user(), $lotAppointment, notesOnly: true))->header('Cache-Control', 'no-store');
    }

    public function storePlanningNote(Request $request, LotAppointment $lotAppointment, LotFollowUp $followUp): JsonResponse
    {
        Gate::authorize('viewAny', Dossier::class);
        $data = $request->validate(['row_version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'comment' => ['required', 'string', 'min:3', 'max:2000'], 'status' => ['prohibited'],
            'recall_date' => ['prohibited'], 'recall_time' => ['prohibited']]);

        return response()->json($followUp->save($request->user(), $lotAppointment, $data, notesOnly: true));
    }

    public function show(Request $request, LotAppointment $lotAppointment, LotFollowUp $followUp): JsonResponse
    {
        return response()->json($followUp->context($request->user(), $lotAppointment))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, LotAppointment $lotAppointment, LotFollowUp $followUp): JsonResponse
    {
        $followUp->authorize($request->user());
        $data = $request->validate([
            'row_version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'], 'version' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(array_keys(DossierStatusCatalog::manualStates()))],
            'comment' => ['nullable', 'required_without:status', 'required_with:recall_date', 'string', 'min:3', 'max:2000'],
            'recall_date' => ['nullable', 'date_format:Y-m-d', 'required_with:recall_time'],
            'recall_time' => ['nullable', 'required_with:recall_date', 'date_format:H:i'],
        ]);

        return response()->json($followUp->save($request->user(), $lotAppointment, $data));
    }
}
