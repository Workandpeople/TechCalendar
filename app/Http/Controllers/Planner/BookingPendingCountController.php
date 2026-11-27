<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Services\BookingPendingCounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class BookingPendingCountController extends Controller
{
    public function __invoke(BookingPendingCounts $counts): JsonResponse
    {
        Gate::authorize('viewAny', Dossier::class);

        return response()->json($counts->snapshot(refreshMar: true))->header('Cache-Control', 'private, no-store');
    }
}
