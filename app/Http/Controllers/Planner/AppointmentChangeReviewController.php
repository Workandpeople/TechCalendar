<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Services\Crm\AppointmentChangeReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class AppointmentChangeReviewController extends Controller
{
    public function index(Request $request, AppointmentChangeReviews $reviews): Response|JsonResponse
    {
        $filters = $request->validate(['status' => ['sometimes', Rule::in(['pending', 'done', 'all', 'excluded'])], 'q' => ['nullable', 'string', 'max:120'],
            'service_id' => ['nullable', 'integer', 'min:1', 'exists:services,id']]);
        $appointments = $reviews->search($request->user(), $filters);

        $data = ['appointments' => $appointments, 'filters' => $filters,
            'statusCounts' => $reviews->statusCounts($request->user(), $filters),
            'serviceOptions' => $reviews->serviceOptions($request->user(), $filters),
            'presentations' => $appointments->getCollection()->mapWithKeys(fn ($appointment) => [$appointment->id => $reviews->presentation($appointment)]),
            'bulk' => $reviews->bulkPreview($request->user(), $filters)];
        if ($request->expectsJson()) {
            return response()->json(['results' => view('planner.appointment-changes-results', $data)->render(),
                'services' => $data['serviceOptions'], 'statusCounts' => $data['statusCounts']])->header('Cache-Control', 'private, no-store');
        }

        return response()->view('planner.appointment-changes', $data)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $appointment, AppointmentChangeReviews $reviews): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'state' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmed' => ['required', 'accepted']]);
        $reviews->acknowledge($request->user(), $appointment, (int) $data['version'], $data['state']);

        return back()->with('status', 'Report manuel sur Global+ confirmé. Aucun envoi automatique effectué.');
    }

    public function updateBulk(Request $request, AppointmentChangeReviews $reviews): RedirectResponse
    {
        $data = $request->validate(['snapshot' => ['required', 'string', 'max:262144'], 'confirmed' => ['required', 'accepted']]);
        $count = $reviews->acknowledgeBulk($request->user(), $data['snapshot']);

        return back()->with('status', $count.' report(s) sur Global+ confirmé(s). Aucun envoi automatique effectué.');
    }
}
