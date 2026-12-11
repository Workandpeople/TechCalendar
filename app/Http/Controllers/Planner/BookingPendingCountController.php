<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Services\BookingPendingCounts;
use App\Services\PlanningCounterPerformance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BookingPendingCountController extends Controller
{
    public function __invoke(Request $request, BookingPendingCounts $counts): JsonResponse
    {
        Gate::authorize('viewAny', Dossier::class);

        return response()->json(PlanningCounterPerformance::track('counter', fn () => $counts->snapshot(refreshMar: true,
            refreshIndicators: $request->header('X-Planning-Count-Mode') !== 'poll')))
            ->header('Cache-Control', 'private, no-store');
    }
}
