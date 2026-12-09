<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\LotAppointmentRequest;
use App\Services\Crm\PortalLotAppointmentRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class PortalLotAppointmentRequestController extends Controller
{
    public function store(Request $request, int $lot, PortalLotAppointmentRequests $requests): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(LotAppointmentRequest::KINDS))],
            'reason' => ['required', 'string', 'max:1000'],
            'row_id' => ['exclude_unless:kind,cancellation', 'required', 'integer', 'min:1'],
            'appointment_id' => ['exclude_unless:kind,cancellation', 'required', 'integer', 'min:1'],
            'starts_at' => ['exclude_unless:kind,cancellation', 'required', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $entry = $requests->submit($request->user(), $lot, $data);

        return redirect()->to(route('client.lots.show', $lot).'#lot-appointment-requests')
            ->with('status', $entry->wasRecentlyCreated ? 'Demande transmise au planning. Aucun rendez-vous n’a été modifié.'
                : 'Une demande identique est déjà en attente côté planning.');
    }

    public function index(Request $request, PortalLotAppointmentRequests $requests): View
    {
        $query = $requests->inbox($request->user());
        $reviewed = $request->boolean('reviewed');
        $rows = $query->with(['lot:id,name,delegataire_id', 'delegataire:id,name', 'appointment:id,starts_at,status,technician_id'])
            ->when($reviewed, fn ($rows) => $rows->whereNotNull('reviewed_at'), fn ($rows) => $rows->whereNull('reviewed_at'))
            ->latest('id')->paginate(25)->withQueryString();

        return view('planner.lot-appointment-requests', ['rows' => $rows, 'reviewed' => $reviewed]);
    }

    public function review(Request $request, LotAppointmentRequest $lotRequest, PortalLotAppointmentRequests $requests): RedirectResponse
    {
        $requests->markReviewed($request->user(), $lotRequest);

        return redirect()->route('planner.lot-appointment-requests')->with('status', 'Demande marquée comme traitée. Aucun RDV modifié par cette action.');
    }
}
