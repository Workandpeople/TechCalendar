<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Services\Crm\LinkedLotBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class LinkedLotBookingController extends Controller
{
    public function __invoke(Request $request, LinkedLotBooking $bookings): JsonResponse
    {
        abort_unless(config('crm.v2_enabled'), 404);
        Gate::authorize('viewAny', Dossier::class);
        $data = $request->validate(['token' => ['required', 'string', 'max:2048']]);
        $appointment = $bookings->confirm($request->user(), $data['token']);

        return response()->json(['appointment_id' => $appointment->id, 'message' => 'Le dossier voisin est aussi planifié sur ce créneau.'])
            ->header('Cache-Control', 'private, no-store');
    }
}
